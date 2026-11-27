<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model;

use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Sales\Api\OrderAddressRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;

/**
 * Lets a verified shopper change the delivery address (only before packing)
 * and leave a delivery note. Every change is written to the order history so
 * staff can see what the assistant did.
 */
class DeliveryUpdater
{
    // Address changes allowed per order per day, so a leaked token cannot be used to flip-flop the address.
    private const ADDRESS_CHANGE_LIMIT = 3;
    private const ADDRESS_CHANGE_WINDOW = 86400;
    private const NOTE_MAX = 500;

    private OrderLookup $orderLookup;
    private OrderAddressRepositoryInterface $addressRepository;
    private OrderStatusHistoryRepositoryInterface $historyRepository;
    private RateLimiter $rateLimiter;
    private EventManager $eventManager;

    public function __construct(
        OrderLookup $orderLookup,
        OrderAddressRepositoryInterface $addressRepository,
        OrderStatusHistoryRepositoryInterface $historyRepository,
        RateLimiter $rateLimiter,
        EventManager $eventManager
    ) {
        $this->orderLookup = $orderLookup;
        $this->addressRepository = $addressRepository;
        $this->historyRepository = $historyRepository;
        $this->rateLimiter = $rateLimiter;
        $this->eventManager = $eventManager;
    }

    /**
     * @param array{street?: string, district?: string, province?: string} $address empty to only add a note
     * @return array<string, mixed>
     */
    public function update(string $token, array $address, string $note): array
    {
        $order = $this->orderLookup->loadByToken($token);
        if ($order === null) {
            return $this->orderLookup->tokenError();
        }

        $street = $this->clean($address['street'] ?? '', 255);
        $district = $this->clean($address['district'] ?? '', 255);
        $province = $this->clean($address['province'] ?? '', 255);
        $note = $this->clean($note, self::NOTE_MAX);
        $changeAddress = $street !== '' || $district !== '' || $province !== '';

        if (!$changeAddress && $note === '') {
            return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Vui lòng cho biết địa chỉ mới hoặc ghi chú giao hàng.');
        }

        $changes = [];
        if ($changeAddress) {
            if (mb_strlen($street) < 5 || $district === '' || $province === '') {
                return $this->orderLookup->error(
                    OrderLookup::ERR_INVALID_INPUT,
                    'Địa chỉ mới cần đủ số nhà/đường, quận/huyện và tỉnh/thành phố.'
                );
            }
            $info = $this->orderLookup->describe($order);
            if (empty($info['can_change_address'])) {
                return $this->orderLookup->error(
                    OrderLookup::ERR_NOT_ALLOWED,
                    (string)($info['change_address_reason'] ?: 'Đơn hàng hiện không thể đổi địa chỉ giao hàng.')
                );
            }
            $orderKey = 'order-' . $order->getId();
            if ($this->rateLimiter->isBlocked('address_change', $orderKey, self::ADDRESS_CHANGE_LIMIT)) {
                return $this->orderLookup->error(
                    OrderLookup::ERR_RATE_LIMITED,
                    'Đơn hàng đã đổi địa chỉ nhiều lần trong hôm nay. Vui lòng liên hệ CSKH để được hỗ trợ.'
                );
            }

            $shipping = $order->getShippingAddress();
            if (!$shipping) {
                return $this->orderLookup->error(OrderLookup::ERR_NOT_ALLOWED, 'Đơn hàng không có địa chỉ giao hàng.');
            }
            $old = $this->format($shipping->getStreet(), $shipping->getCity(), $shipping->getRegion());
            $shipping->setStreet([$street])->setCity($district)->setRegion($province);
            $this->addressRepository->save($shipping);
            // Same event the admin "Edit address" page fires: refreshes the order grid.
            $this->eventManager->dispatch('admin_sales_order_address_update', ['order_id' => $order->getId()]);
            $this->rateLimiter->hit('address_change', $orderKey, self::ADDRESS_CHANGE_WINDOW);

            $new = $this->format([$street], $district, $province);
            $this->addHistory($order, sprintf('[AI CSKH] Khách đổi địa chỉ giao hàng: "%s" → "%s"', $old, $new), false);
            $changes[] = 'address';
        }

        if ($note !== '') {
            $this->addHistory($order, '[AI CSKH] Ghi chú giao hàng của khách: ' . $note, true);
            $changes[] = 'note';
        }

        return [
            'success'  => true,
            'changes'  => $changes,
            'message'  => $changeAddress ? 'Đã cập nhật địa chỉ giao hàng.' : 'Đã ghi nhận ghi chú giao hàng.',
            'order'    => $this->orderLookup->describe($order),
        ];
    }

    private function addHistory(Order $order, string $comment, bool $visibleOnFront): void
    {
        $history = $order->addCommentToStatusHistory($comment, false, $visibleOnFront);
        $history->setIsCustomerNotified(false);
        $this->historyRepository->save($history);
    }

    private function format($street, $city, $region): string
    {
        $lines = array_filter(array_map('trim', (array)$street));
        return implode(', ', array_filter([implode(', ', $lines), (string)$city, (string)$region]));
    }

    private function clean($value, int $max): string
    {
        $value = trim(strip_tags((string)$value));
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';
        return mb_substr($value, 0, $max);
    }
}
