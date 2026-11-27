<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * "My orders" for a logged-in customer, identified by the signed customer
 * token instead of order number + email/phone.
 */
class CustomerOrders
{
    private const MAX_PAGE_SIZE = 10;

    private CustomerAccessToken $customerToken;
    private OrderLookup $orderLookup;
    private OrderCollectionFactory $orderCollectionFactory;
    private StoreManagerInterface $storeManager;

    public function __construct(
        CustomerAccessToken $customerToken,
        OrderLookup $orderLookup,
        OrderCollectionFactory $orderCollectionFactory,
        StoreManagerInterface $storeManager
    ) {
        $this->customerToken = $customerToken;
        $this->orderLookup = $orderLookup;
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->storeManager = $storeManager;
    }

    /**
     * @return array<string, mixed>
     */
    public function history(string $token, int $page, int $pageSize): array
    {
        $claims = $this->customerToken->verify($token);
        if ($claims === null) {
            return $this->tokenError();
        }
        $page = max(1, $page);
        $pageSize = min(self::MAX_PAGE_SIZE, max(1, $pageSize));

        $collection = $this->orderCollectionFactory->create()
            ->addFieldToFilter('customer_id', $claims['customer_id'])
            ->setOrder('created_at', 'DESC')
            ->setPageSize($pageSize)
            ->setCurPage($page);
        $storeIds = $this->websiteStoreIds($claims['website_id']);
        if ($storeIds) {
            $collection->addFieldToFilter('store_id', ['in' => $storeIds]);
        }
        $total = (int)$collection->getSize();

        $orders = [];
        // getSize() ignores paging; past the last page Magento returns the last page again.
        if (($page - 1) * $pageSize < $total) {
            /** @var Order $order */
            foreach ($collection as $order) {
                $orders[] = $this->summary($order);
            }
        }

        return [
            'success'     => true,
            'total_count' => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'orders'      => $orders,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(string $token, string $orderNumber): array
    {
        $claims = $this->customerToken->verify($token);
        if ($claims === null) {
            return $this->tokenError();
        }
        if (trim($orderNumber) === '') {
            return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Vui lòng cho biết mã đơn hàng cần xem.');
        }
        foreach ($this->orderLookup->findByNumber($orderNumber) as $order) {
            if ((int)$order->getCustomerId() === $claims['customer_id']) {
                return $this->orderLookup->accessResponse($order);
            }
        }
        // Same answer whether the order is missing or belongs to someone else.
        return $this->orderLookup->error(
            OrderLookup::ERR_NOT_FOUND_ITEM,
            'Không tìm thấy đơn hàng này trong tài khoản của bạn.'
        );
    }

    private function summary(Order $order): array
    {
        $info = $this->orderLookup->describe($order);
        $items = (array)($info['items'] ?? []);
        $first = $items[0] ?? [];
        return [
            'order_number'       => $info['order_number'],
            'created_at'         => $info['created_at'],
            'status_label'       => $info['status_label'],
            'current_step'       => $info['current_step'],
            'is_canceled'        => $info['is_canceled'],
            'total'              => $info['grand_total'],
            'currency'           => $info['currency'],
            'item_count'         => count($items),
            'first_item'         => [
                'name'      => $first['name'] ?? null,
                'size'      => $first['size'] ?? null,
                'color'     => $first['color'] ?? null,
                'image_url' => $first['image_url'] ?? null,
            ],
            'estimated_delivery' => $info['estimated_delivery'],
            'open_exchanges'     => count(array_filter(
                (array)$info['exchanges'],
                static fn ($e) => !in_array($e['status'] ?? '', ['completed', 'rejected'], true)
            )),
        ];
    }

    /** @return int[] */
    private function websiteStoreIds(int $websiteId): array
    {
        if ($websiteId <= 0) {
            return [];
        }
        try {
            return array_map('intval', $this->storeManager->getWebsite($websiteId)->getStoreIds());
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function tokenError(): array
    {
        return $this->orderLookup->error(
            OrderLookup::ERR_TOKEN_INVALID,
            'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại trên website, hoặc tra cứu đơn bằng mã đơn và email/số điện thoại.'
        );
    }
}
