<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Model\Exchange\RequestFormatter;
use DatumBridge\Chatbot\Model\ResourceModel\ExchangeRequest\CollectionFactory as ExchangeCollectionFactory;
use DatumBridge\Chatbot\Model\ResourceModel\Ticket\CollectionFactory as TicketCollectionFactory;
use DatumBridge\Chatbot\Model\Ticket\TicketFormatter;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Image as ImageHelper;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;

/**
 * Guest order lookup for the AI customer-service assistant.
 *
 * A shopper proves ownership with the order number plus the email or phone
 * used on the order. Not-found and mismatch return the same answer so the
 * endpoint cannot be used to discover which order numbers exist.
 */
class OrderLookup
{
    public const ERR_INVALID_INPUT = 'invalid_input';
    public const ERR_NOT_VERIFIED  = 'not_found_or_mismatch';
    public const ERR_RATE_LIMITED  = 'rate_limited';
    public const ERR_TOKEN_INVALID = 'token_invalid';
    public const ERR_NOT_ALLOWED   = 'not_allowed';
    public const ERR_NOT_FOUND_ITEM = 'not_found';

    // Wrong guesses allowed per order number and per email/phone before a lockout.
    private const FAIL_LIMIT = 5;
    private const FAIL_WINDOW = 1800;
    // Coarse ceiling per caller IP (normally the MCP server).
    private const IP_LIMIT = 600;
    private const IP_WINDOW = 600;

    private const STEP_CONFIRMED = 'confirmed';
    private const STEP_PACKING   = 'packing';
    private const STEP_SHIPPING  = 'shipping';
    private const STEP_DELIVERED = 'delivered';

    private const STATUS_LABELS = [
        'pending'         => 'Chờ xác nhận',
        'pending_payment' => 'Chờ thanh toán',
        'payment_review'  => 'Đang kiểm tra thanh toán',
        'processing'      => 'Đã xác nhận',
        'holded'          => 'Tạm giữ',
        'complete'        => 'Đã giao cho đơn vị vận chuyển',
        'closed'          => 'Đã hoàn tiền',
        'canceled'        => 'Đã hủy',
        'fraud'           => 'Đang kiểm tra',
    ];

    private OrderCollectionFactory $orderCollectionFactory;
    private ChatbotHelper $helper;
    private OrderAccessToken $accessToken;
    private RateLimiter $rateLimiter;
    private TimezoneInterface $timezone;
    private ProductRepositoryInterface $productRepository;
    private ImageHelper $imageHelper;
    private OrderRepositoryInterface $orderRepository;
    private ExchangeCollectionFactory $exchangeCollectionFactory;
    private RequestFormatter $requestFormatter;
    private TicketCollectionFactory $ticketCollectionFactory;
    private TicketFormatter $ticketFormatter;

    public function __construct(
        OrderCollectionFactory $orderCollectionFactory,
        ChatbotHelper $helper,
        OrderAccessToken $accessToken,
        RateLimiter $rateLimiter,
        TimezoneInterface $timezone,
        ProductRepositoryInterface $productRepository,
        ImageHelper $imageHelper,
        OrderRepositoryInterface $orderRepository,
        ExchangeCollectionFactory $exchangeCollectionFactory,
        RequestFormatter $requestFormatter,
        TicketCollectionFactory $ticketCollectionFactory,
        TicketFormatter $ticketFormatter
    ) {
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->helper = $helper;
        $this->accessToken = $accessToken;
        $this->rateLimiter = $rateLimiter;
        $this->timezone = $timezone;
        $this->productRepository = $productRepository;
        $this->imageHelper = $imageHelper;
        $this->orderRepository = $orderRepository;
        $this->exchangeCollectionFactory = $exchangeCollectionFactory;
        $this->requestFormatter = $requestFormatter;
        $this->ticketCollectionFactory = $ticketCollectionFactory;
        $this->ticketFormatter = $ticketFormatter;
    }

    /**
     * Order the shopper verified in an earlier lookup, or null when the token is
     * forged, expired or the order is gone.
     */
    public function loadByToken(string $token): ?Order
    {
        $claims = $this->accessToken->verify($token);
        if ($claims === null) {
            return null;
        }
        try {
            $order = $this->orderRepository->get($claims['order_id']);
        } catch (\Throwable $e) {
            return null;
        }
        return $order instanceof Order ? $order : null;
    }

    public function tokenError(): array
    {
        return $this->error(
            self::ERR_TOKEN_INVALID,
            'Phiên xác thực đơn hàng đã hết hạn. Vui lòng tra cứu lại đơn bằng mã đơn và email/số điện thoại.'
        );
    }

    /**
     * @return array<string, mixed> JSON-ready response body
     */
    public function lookup(string $orderNumber, string $verification, string $clientIp): array
    {
        $orderNumber = $this->normalizeOrderNumber($orderNumber);
        $verification = trim($verification);
        if ($orderNumber === '' || $verification === '') {
            return $this->error(self::ERR_INVALID_INPUT, 'Vui lòng cung cấp mã đơn hàng và email hoặc số điện thoại đặt hàng.');
        }

        $verifierKey = $this->isEmail($verification) ? mb_strtolower($verification) : $this->normalizePhone($verification);
        if ($verifierKey === '' || (!$this->isEmail($verification) && strlen($verifierKey) < 9)) {
            return $this->error(self::ERR_INVALID_INPUT, 'Email hoặc số điện thoại chưa hợp lệ. Vui lòng kiểm tra lại.');
        }

        if ($this->rateLimiter->hit('ip', $clientIp, self::IP_WINDOW) > self::IP_LIMIT
            || $this->rateLimiter->isBlocked('order', $orderNumber, self::FAIL_LIMIT)
            || $this->rateLimiter->isBlocked('verifier', $verifierKey, self::FAIL_LIMIT)
        ) {
            return $this->error(self::ERR_RATE_LIMITED, 'Bạn đã thử quá nhiều lần. Vui lòng thử lại sau 30 phút hoặc liên hệ CSKH.');
        }

        $order = $this->findVerifiedOrder($orderNumber, $verification);
        if ($order === null) {
            $this->rateLimiter->hit('order', $orderNumber, self::FAIL_WINDOW);
            $this->rateLimiter->hit('verifier', $verifierKey, self::FAIL_WINDOW);
            $this->helper->log('Order lookup not verified', ['order' => $orderNumber]);
            return $this->error(
                self::ERR_NOT_VERIFIED,
                'Không tìm thấy đơn hàng khớp với thông tin đã cung cấp. Vui lòng kiểm tra lại mã đơn và email/số điện thoại đặt hàng.'
            );
        }

        $this->rateLimiter->reset('order', $orderNumber);
        return $this->accessResponse($order);
    }

    /**
     * Success body for an order the caller is allowed to see: public view plus
     * the order_access_token that follow-up actions need.
     *
     * @return array<string, mixed>
     */
    public function accessResponse(Order $order): array
    {
        $storeId = (int)$order->getStoreId();
        $token = $this->accessToken->issue((int)$order->getId(), $storeId, $this->helper->getOrderTokenTtl($storeId));
        return [
            'success'            => true,
            'verified'           => true,
            'order'              => $this->describe($order),
            'order_access_token' => $token['token'],
            'token_expires_at'   => gmdate('c', $token['expires_at']),
        ];
    }

    /**
     * Orders whose number matches what the shopper typed ("#123", "000000123"...).
     *
     * @return Order[]
     */
    public function findByNumber(string $orderNumber): array
    {
        $orderNumber = $this->normalizeOrderNumber($orderNumber);
        if ($orderNumber === '') {
            return [];
        }
        $candidates = [$orderNumber];
        // Magento pads increment IDs (000000123); shoppers often type "123".
        if (ctype_digit($orderNumber) && strlen($orderNumber) < 9) {
            $candidates[] = str_pad($orderNumber, 9, '0', STR_PAD_LEFT);
        }
        $collection = $this->orderCollectionFactory->create()
            ->addFieldToFilter('increment_id', ['in' => array_unique($candidates)])
            ->setPageSize(10);
        return array_values($collection->getItems());
    }

    /**
     * Public view of an order the caller already proved access to.
     *
     * @return array<string, mixed>
     */
    public function describe(Order $order): array
    {
        $storeId = (int)$order->getStoreId();
        $status = (string)$order->getStatus();
        $progress = $this->progress($order);

        return [
            'order_number'       => (string)$order->getIncrementId(),
            'status'             => $status,
            'status_label'       => $progress['status_label'],
            'state'              => (string)$order->getState(),
            'created_at'         => $this->localDate($order->getCreatedAt(), 'Y-m-d H:i'),
            'currency'           => (string)$order->getOrderCurrencyCode(),
            'grand_total'        => (float)$order->getGrandTotal(),
            'subtotal'           => (float)$order->getSubtotal(),
            'shipping_amount'    => (float)$order->getShippingAmount(),
            'discount_amount'    => (float)$order->getDiscountAmount(),
            'payment_method'     => $this->paymentTitle($order),
            'items'              => $this->items($order),
            'shipping'           => $this->shipping($order),
            'tracking'           => $this->tracking($order),
            'timeline'           => $progress['timeline'],
            'current_step'       => $progress['current_step'],
            'estimated_delivery' => $progress['estimated_delivery'],
            'can_change_address' => $progress['can_change_address'],
            'change_address_reason' => $progress['change_address_reason'],
            'is_editable'        => $progress['is_editable'],
            'is_paid'            => $progress['is_paid'],
            'can_cancel'         => $progress['can_cancel'],
            'cancel_block_reason' => $progress['cancel_block_reason'],
            'edit_block_reason'  => $progress['edit_block_reason'],
            'is_canceled'        => $progress['is_canceled'],
            'is_shipped'         => $progress['is_shipped'],
            'is_delivered'       => $progress['is_delivered'],
            'received_on'        => $progress['received_on'],
            'exchanges'          => $this->exchanges((int)$order->getId()),
            'tickets'            => $this->tickets((int)$order->getId()),
            'store_id'           => $storeId,
        ];
    }

    private function findVerifiedOrder(string $orderNumber, string $verification): ?Order
    {
        foreach ($this->findByNumber($orderNumber) as $order) {
            if ($this->ownsOrder($order, $verification)) {
                return $order;
            }
        }
        return null;
    }

    private function ownsOrder(Order $order, string $verification): bool
    {
        $emails = [$order->getCustomerEmail()];
        $phones = [];
        foreach ([$order->getBillingAddress(), $order->getShippingAddress()] as $address) {
            if ($address) {
                $emails[] = $address->getEmail();
                $phones[] = $address->getTelephone();
            }
        }

        if ($this->isEmail($verification)) {
            $needle = mb_strtolower(trim($verification));
            foreach ($emails as $email) {
                if ($email && hash_equals(mb_strtolower(trim((string)$email)), $needle)) {
                    return true;
                }
            }
            return false;
        }

        $needle = $this->normalizePhone($verification);
        foreach ($phones as $phone) {
            $candidate = $this->normalizePhone((string)$phone);
            if ($candidate !== '' && hash_equals($candidate, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{timeline: array, current_step: string, estimated_delivery: ?string,
     *               can_change_address: bool, change_address_reason: ?string, is_canceled: bool, status_label: string}
     */
    private function progress(Order $order): array
    {
        $storeId = (int)$order->getStoreId();
        $status = (string)$order->getStatus();
        $state = (string)$order->getState();

        $shipments = $order->getShipmentsCollection();
        $firstShipAt = null;
        if ($shipments) {
            foreach ($shipments as $shipment) {
                $at = (string)$shipment->getCreatedAt();
                if ($firstShipAt === null || $at < $firstShipAt) {
                    $firstShipAt = $at;
                }
            }
        }
        $isShipped = $firstShipAt !== null;

        $packingStatuses = $this->helper->getPackingStatuses($storeId);
        $packedAt = $this->firstStatusAt($order, $packingStatuses);
        $isPacked = $isShipped || in_array($status, $packingStatuses, true) || $packedAt !== null;
        if ($isPacked && $packedAt === null) {
            $packedAt = $firstShipAt;
        }

        $etaBase = $isShipped ? $firstShipAt : (string)$order->getCreatedAt();
        $etaDays = $isShipped ? $this->helper->getEtaDaysAfterShip($storeId) : $this->helper->getEtaDaysAfterOrder($storeId);
        $eta = $this->addDays($etaBase, $etaDays);

        $deliveredStatuses = $this->helper->getDeliveredStatuses($storeId);
        $deliveredAt = $this->firstStatusAt($order, $deliveredStatuses);
        $isDelivered = in_array($status, $deliveredStatuses, true)
            || ($state === Order::STATE_COMPLETE && $eta !== null && $eta < $this->today());

        $isCanceled = in_array($state, [Order::STATE_CANCELED, Order::STATE_CLOSED], true);

        $steps = [
            [self::STEP_CONFIRMED, 'Đã xác nhận', true, (string)$order->getCreatedAt()],
            [self::STEP_PACKING, 'Đang đóng gói', $isPacked, $packedAt],
            [self::STEP_SHIPPING, 'Đang giao', $isShipped, $firstShipAt],
            [self::STEP_DELIVERED, $isDelivered ? 'Đã giao' : 'Dự kiến đến', $isDelivered, $deliveredAt],
        ];

        $current = self::STEP_CONFIRMED;
        foreach ($steps as $step) {
            if ($step[2]) {
                $current = $step[0];
            }
        }

        $timeline = [];
        foreach ($steps as $step) {
            [$key, $label, $done, $at] = $step;
            $date = $at ? $this->localDate($at, 'd/m') : null;
            if ($key === self::STEP_DELIVERED && !$done) {
                $date = $eta ? $this->formatYmd($eta, 'd/m') : null;
            }
            $timeline[] = [
                'key'    => $key,
                'label'  => $label,
                'date'   => $date,
                'status' => $isCanceled ? ($done ? 'done' : 'canceled') : ($key === $current ? 'current' : ($done ? 'done' : 'pending')),
            ];
        }

        [$isEditable, $editReason] = $this->editPolicy($order, $isPacked, $isCanceled);
        [$canChange, $reason] = $order->getIsVirtual()
            ? [false, 'Đơn hàng không cần giao hàng.']
            : [$isEditable, $editReason];

        $statusLabel = self::STATUS_LABELS[$status] ?? (string)$order->getStatusLabel();
        if (!$isCanceled) {
            $statusLabel = $isDelivered ? 'Đã giao' : ($isShipped ? 'Đang giao' : ($isPacked ? 'Đang đóng gói' : $statusLabel));
        }

        return [
            'timeline'              => $timeline,
            'current_step'          => $isCanceled ? 'canceled' : $current,
            'estimated_delivery'    => ($isCanceled || $isDelivered || !$eta) ? null : $this->formatYmd($eta, 'd/m/Y'),
            'can_change_address'    => $canChange,
            'change_address_reason' => $reason,
            'is_editable'           => $isEditable,
            'is_paid'               => $this->isPaid($order),
            // Cancel requests are accepted until the parcel leaves the warehouse.
            'can_cancel'            => !$isCanceled && !$isShipped,
            'cancel_block_reason'   => $isCanceled ? 'Đơn hàng đã hủy/đóng.' : ($isShipped ? 'Đơn hàng đã được giao cho đơn vị vận chuyển nên không thể hủy.' : null),
            'edit_block_reason'     => $editReason,
            'is_canceled'           => $isCanceled,
            'status_label'          => $statusLabel,
            'is_shipped'            => $isShipped,
            'is_delivered'          => $isDelivered,
            // Day the shopper got the parcel (Y-m-d): the delivered status date, else the estimate.
            'received_on'           => $isDelivered ? ($deliveredAt ? $this->localDate($deliveredAt, 'Y-m-d') : $eta) : null,
        ];
    }

    /**
     * Whether the shopper may still change the order (exchange a size, change
     * the delivery address or note): only while the order is in one of the
     * "editable" statuses (default: pending), is not paid yet, and the
     * warehouse has not started packing it. A paid order can only be canceled.
     *
     * @return array{0: bool, 1: ?string}
     */
    private function editPolicy(Order $order, bool $isPacked, bool $isCanceled): array
    {
        if ($isCanceled) {
            return [false, 'Đơn hàng đã hủy/đóng.'];
        }
        if ($isPacked) {
            return [false, 'Đơn hàng đã được đóng gói nên không thể thay đổi.'];
        }
        if ($this->isPaid($order)) {
            return [false, 'Đơn hàng đã thanh toán nên không thể đổi size hay đổi thông tin giao hàng, chỉ có thể yêu cầu hủy đơn.'];
        }
        if (!in_array((string)$order->getStatus(), $this->helper->getEditableStatuses((int)$order->getStoreId()), true)) {
            return [false, 'Chỉ đơn hàng đang chờ xử lý (chưa đóng gói) mới được thay đổi.'];
        }
        return [true, null];
    }

    /** Paid online (captured) or invoiced: such an order can only be canceled, not changed. */
    private function isPaid(Order $order): bool
    {
        return (float)$order->getTotalPaid() > 0.0001 || $order->hasInvoices();
    }

    private function exchanges(int $orderId): array
    {
        $list = [];
        $collection = $this->exchangeCollectionFactory->create()
            ->addFieldToFilter('order_id', $orderId)
            ->setOrder('entity_id', 'DESC');
        foreach ($collection as $request) {
            $list[] = $this->requestFormatter->format($request);
        }
        return $list;
    }

    private function tickets(int $orderId): array
    {
        $list = [];
        $collection = $this->ticketCollectionFactory->create()
            ->addFieldToFilter('order_id', $orderId)
            ->setOrder('entity_id', 'DESC');
        foreach ($collection as $ticket) {
            $list[] = $this->ticketFormatter->format($ticket);
        }
        return $list;
    }

    private function firstStatusAt(Order $order, array $statuses): ?string
    {
        if (!$statuses) {
            return null;
        }
        $first = null;
        foreach ($order->getStatusHistoryCollection() as $history) {
            if (in_array((string)$history->getStatus(), $statuses, true)) {
                $at = (string)$history->getCreatedAt();
                if ($first === null || $at < $first) {
                    $first = $at;
                }
            }
        }
        return $first;
    }

    private function items(Order $order): array
    {
        $items = [];
        /** @var OrderItem $item */
        foreach ($order->getAllVisibleItems() as $item) {
            $options = [];
            $size = null;
            $color = null;
            foreach ((array)($item->getProductOptions()['attributes_info'] ?? []) as $opt) {
                $label = (string)($opt['label'] ?? '');
                $value = (string)($opt['value'] ?? '');
                $options[] = ['label' => $label, 'value' => $value];
                if ($size === null && preg_match('/size|kích|cỡ/iu', $label)) {
                    $size = $value;
                } elseif ($color === null && preg_match('/colou?r|màu/iu', $label)) {
                    $color = $value;
                }
            }

            $children = $item->getChildrenItems();
            $child = $children ? reset($children) : null;

            $items[] = [
                'item_id'   => (int)$item->getId(),
                'name'      => (string)$item->getName(),
                'sku'       => (string)($child ? $child->getSku() : $item->getSku()),
                'parent_sku'=> $child ? (string)$item->getProduct()?->getSku() : null,
                'qty'       => (float)$item->getQtyOrdered(),
                'price'     => (float)$item->getPriceInclTax() ?: (float)$item->getPrice(),
                'row_total' => (float)$item->getRowTotalInclTax() ?: (float)$item->getRowTotal(),
                'size'      => $size,
                'color'     => $color,
                'options'   => $options,
                'image_url' => $this->imageUrl($child ? (int)$child->getProductId() : 0, (int)$item->getProductId(), (int)$order->getStoreId()),
            ];
        }
        return $items;
    }

    private function imageUrl(int $childProductId, int $productId, int $storeId): ?string
    {
        foreach (array_filter([$childProductId, $productId]) as $id) {
            try {
                $product = $this->productRepository->getById($id, false, $storeId);
                $file = $product->getThumbnail() ?: $product->getSmallImage() ?: $product->getImage();
                if ($file && $file !== 'no_selection') {
                    return $this->imageHelper->init($product, 'product_thumbnail_image')->setImageFile($file)->getUrl();
                }
            } catch (\Throwable $e) {
                continue;
            }
        }
        return null;
    }

    private function shipping(Order $order): ?array
    {
        $address = $order->getShippingAddress() ?: $order->getBillingAddress();
        if (!$address) {
            return null;
        }
        $street = implode(', ', array_filter(array_map('trim', (array)$address->getStreet())));
        $parts = array_filter([$street, (string)$address->getCity(), (string)$address->getRegion()]);

        return [
            'method'         => (string)$order->getShippingDescription(),
            'recipient_name' => $this->maskName(trim($address->getFirstname() . ' ' . $address->getLastname())),
            'phone'          => $this->maskPhone((string)$address->getTelephone()),
            'street'         => $street,
            'city'           => (string)$address->getCity(),
            'region'         => (string)$address->getRegion(),
            'full_address'   => implode(', ', $parts),
        ];
    }

    private function tracking(Order $order): array
    {
        $tracks = [];
        foreach ($order->getTracksCollection() as $track) {
            $tracks[] = [
                'carrier' => (string)($track->getTitle() ?: $track->getCarrierCode()),
                'number'  => (string)$track->getTrackNumber(),
            ];
        }
        return $tracks;
    }

    private function paymentTitle(Order $order): ?string
    {
        try {
            return $order->getPayment() ? (string)$order->getPayment()->getMethodInstance()->getTitle() : null;
        } catch (\Throwable $e) {
            return $order->getPayment() ? (string)$order->getPayment()->getMethod() : null;
        }
    }

    private function normalizeOrderNumber(string $raw): string
    {
        return strtoupper(preg_replace('/[\s#]+/', '', $raw) ?? '');
    }

    private function isEmail(string $value): bool
    {
        return (bool)filter_var(trim($value), FILTER_VALIDATE_EMAIL);
    }

    /** 0901234567, +84 901 234 567 and 84901234567 all become 0901234567. */
    private function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strpos($digits, '84') === 0 && strlen($digits) >= 11) {
            $digits = '0' . substr($digits, 2);
        }
        return $digits;
    }

    private function maskName(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        if (count($parts) <= 1) {
            return $name === '' ? '' : mb_substr($name, 0, 1) . '***';
        }
        for ($i = 1; $i < count($parts) - 1; $i++) {
            $parts[$i] = '***';
        }
        return implode(' ', $parts);
    }

    private function maskPhone(string $phone): string
    {
        $phone = trim($phone);
        $len = strlen($phone);
        if ($len < 7) {
            return $phone;
        }
        return substr($phone, 0, 3) . str_repeat('*', $len - 6) . substr($phone, -3);
    }

    private function localDate(?string $utc, string $format): ?string
    {
        if (!$utc) {
            return null;
        }
        try {
            return $this->timezone->date(new \DateTime($utc, new \DateTimeZone('UTC')))->format($format);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Local calendar date (Y-m-d) that is $days after the given UTC timestamp. */
    private function addDays(?string $utc, int $days): ?string
    {
        $local = $this->localDate($utc, 'Y-m-d');
        if ($local === null) {
            return null;
        }
        return (new \DateTimeImmutable($local))->modify('+' . $days . ' days')->format('Y-m-d');
    }

    private function today(): string
    {
        return $this->timezone->date()->format('Y-m-d');
    }

    private function formatYmd(string $ymd, string $format): string
    {
        return (new \DateTimeImmutable($ymd))->format($format);
    }

    public function error(string $code, string $message): array
    {
        return [
            'success'    => false,
            'verified'   => false,
            'error_code' => $code,
            'message'    => $message,
        ];
    }
}
