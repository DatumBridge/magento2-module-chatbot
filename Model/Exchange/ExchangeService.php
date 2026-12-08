<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Exchange;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Model\CaseLog\CaseLogger;
use DatumBridge\Chatbot\Model\OrderLookup;
use DatumBridge\Chatbot\Model\RateLimiter;
use DatumBridge\Chatbot\Model\ResourceModel\ExchangeRequest as ExchangeRequestResource;
use DatumBridge\Chatbot\Model\ResourceModel\ExchangeRequest\CollectionFactory as ExchangeCollectionFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;

/**
 * Size exchange for a verified order: which sizes the shopper can switch to,
 * whether the brand policy allows it, and creating the request.
 *
 * Only the size changes (same product, same colour). Policy:
 *  1. the order is still in an editable status (default: pending) and the
 *     warehouse has not started packing it, so the new size is simply packed
 *     instead of the old one,
 *  2. full-price items only (configurable),
 *  3. one exchange per order line.
 * Every request is written to the order case log (CaseLogger).
 */
class ExchangeService
{
    private const CREATE_LIMIT = 10;
    private const CREATE_WINDOW = 86400;

    private OrderLookup $orderLookup;
    private ChatbotHelper $helper;
    private ProductRepositoryInterface $productRepository;
    private StockRegistryInterface $stockRegistry;
    private ExchangeCollectionFactory $exchangeCollectionFactory;
    private RequestFactory $requestFactory;
    private ExchangeRequestResource $requestResource;
    private RequestFormatter $formatter;
    private OrderStatusHistoryRepositoryInterface $historyRepository;
    private TimezoneInterface $timezone;
    private RateLimiter $rateLimiter;
    private CaseLogger $caseLogger;

    public function __construct(
        OrderLookup $orderLookup,
        ChatbotHelper $helper,
        ProductRepositoryInterface $productRepository,
        StockRegistryInterface $stockRegistry,
        ExchangeCollectionFactory $exchangeCollectionFactory,
        RequestFactory $requestFactory,
        ExchangeRequestResource $requestResource,
        RequestFormatter $formatter,
        OrderStatusHistoryRepositoryInterface $historyRepository,
        TimezoneInterface $timezone,
        RateLimiter $rateLimiter,
        CaseLogger $caseLogger
    ) {
        $this->orderLookup = $orderLookup;
        $this->helper = $helper;
        $this->productRepository = $productRepository;
        $this->stockRegistry = $stockRegistry;
        $this->exchangeCollectionFactory = $exchangeCollectionFactory;
        $this->requestFactory = $requestFactory;
        $this->requestResource = $requestResource;
        $this->formatter = $formatter;
        $this->historyRepository = $historyRepository;
        $this->timezone = $timezone;
        $this->rateLimiter = $rateLimiter;
        $this->caseLogger = $caseLogger;
    }

    /**
     * Exchange options for one order line (or every line when $itemRef is empty
     * and the order has several).
     *
     * @return array<string, mixed>
     */
    public function options(string $token, string $itemRef): array
    {
        $order = $this->orderLookup->loadByToken($token);
        if ($order === null) {
            return $this->orderLookup->tokenError();
        }
        $info = $this->orderLookup->describe($order);
        if (!empty($info['is_canceled'])) {
            return $this->orderLookup->error(OrderLookup::ERR_NOT_ALLOWED, 'Đơn hàng đã hủy nên không thể đổi size.');
        }

        $items = $this->resolveItems($order, $itemRef);
        if (!$items) {
            return $this->orderLookup->error(OrderLookup::ERR_NOT_FOUND_ITEM, 'Không tìm thấy sản phẩm này trong đơn hàng.');
        }

        $result = [];
        foreach ($items as $item) {
            $result[] = $this->itemOptions($order, $item, $info);
        }
        return [
            'success'      => true,
            'order_number' => (string)$order->getIncrementId(),
            'items'        => $result,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(string $token, string $itemRef, string $newSize, string $method, string $note): array
    {
        $order = $this->orderLookup->loadByToken($token);
        if ($order === null) {
            return $this->orderLookup->tokenError();
        }
        $newSize = trim($newSize);
        if ($newSize === '') {
            return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Vui lòng chọn size mới.');
        }
        // Only one method exists now. Older callers (MCP tool, chatbox card) still
        // send at_delivery / return_ship: accept them and record before_packing.
        $method = Request::METHOD_BEFORE_PACKING;

        $info = $this->orderLookup->describe($order);
        if (!empty($info['is_canceled'])) {
            return $this->orderLookup->error(OrderLookup::ERR_NOT_ALLOWED, 'Đơn hàng đã hủy nên không thể đổi size.');
        }
        $items = $this->resolveItems($order, $itemRef);
        if (count($items) !== 1) {
            return $this->orderLookup->error(
                OrderLookup::ERR_INVALID_INPUT,
                $items ? 'Đơn có nhiều sản phẩm, vui lòng cho biết sản phẩm cần đổi size.' : 'Không tìm thấy sản phẩm này trong đơn hàng.'
            );
        }
        $item = $items[0];
        $opts = $this->itemOptions($order, $item, $info);

        if (!$opts['eligible']) {
            $failed = array_values(array_filter($opts['conditions'], static fn ($c) => $c['status'] === 'fail'));
            return $this->orderLookup->error(
                OrderLookup::ERR_NOT_ALLOWED,
                $failed ? 'Sản phẩm chưa đủ điều kiện đổi size: ' . $failed[0]['detail'] : 'Sản phẩm này không hỗ trợ đổi size.'
            ) + ['conditions' => $opts['conditions']];
        }

        $methodOpt = null;
        foreach ($opts['methods'] as $m) {
            if ($m['value'] === $method) {
                $methodOpt = $m;
            }
        }
        if (!$methodOpt || !$methodOpt['available']) {
            return $this->orderLookup->error(
                OrderLookup::ERR_NOT_ALLOWED,
                ($methodOpt['note'] ?? '') ?: 'Hình thức đổi này hiện không áp dụng cho đơn hàng.'
            );
        }

        $target = null;
        foreach ($opts['sizes'] as $size) {
            if (mb_strtolower($size['label']) === mb_strtolower($newSize)) {
                $target = $size;
            }
        }
        if ($target === null) {
            return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, sprintf('Sản phẩm không có size "%s".', $newSize));
        }
        if ($target['current']) {
            return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Đây là size bạn đang có. Vui lòng chọn size khác.');
        }
        if (!$target['in_stock']) {
            return $this->orderLookup->error(OrderLookup::ERR_NOT_ALLOWED, sprintf('Size %s hiện đã hết hàng.', $target['label']));
        }

        $orderKey = 'order-' . $order->getId();
        if ($this->rateLimiter->isBlocked('exchange_create', $orderKey, self::CREATE_LIMIT)) {
            return $this->orderLookup->error(OrderLookup::ERR_RATE_LIMITED, 'Đơn hàng đã tạo quá nhiều yêu cầu. Vui lòng liên hệ CSKH.');
        }
        $this->rateLimiter->hit('exchange_create', $orderKey, self::CREATE_WINDOW);

        /** @var Request $request */
        $request = $this->requestFactory->create();
        $request->addData([
            'order_id'           => (int)$order->getId(),
            'order_increment_id' => (string)$order->getIncrementId(),
            'store_id'           => (int)$order->getStoreId(),
            'order_item_id'      => (int)$item->getId(),
            'product_name'       => (string)$item->getName(),
            'color'              => $opts['color'],
            'sku_from'           => $opts['sku'],
            'size_from'          => $opts['current_size'],
            'sku_to'             => $target['sku'],
            'size_to'            => $target['label'],
            'method'             => $method,
            'status'             => Request::STATUS_CREATED,
            'note'               => mb_substr(trim(strip_tags($note)), 0, 500) ?: null,
        ]);
        $this->requestResource->save($request);
        $request->setData('request_number', 'EX' . str_pad((string)$request->getId(), 6, '0', STR_PAD_LEFT));
        $this->requestResource->save($request);
        $this->requestResource->load($request, $request->getId());

        $this->caseLogger->logCustomer($order, CaseLogger::TYPE_EXCHANGE, CaseLogger::ACTION_CREATED, [
            'source'        => CaseLogger::SOURCE_EXCHANGE_REQUEST,
            'case_id'       => (int)$request->getId(),
            'case_number'   => (string)$request->getData('request_number'),
            'order_item_id' => (int)$item->getId(),
            'to_status'     => Request::STATUS_CREATED,
            'message'       => sprintf(
                '[AI CSKH] Yêu cầu đổi size #%s: %s%s, size %s → %s (%s).%s',
                $request->getData('request_number'),
                $item->getName(),
                $opts['color'] ? ' màu ' . $opts['color'] : '',
                $opts['current_size'],
                $target['label'],
                Request::METHOD_LABELS[$method],
                $request->getData('note') ? ' Ghi chú: ' . $request->getData('note') : ''
            ),
            'payload'       => [
                'product_name' => (string)$item->getName(),
                'color'        => $opts['color'],
                'sku_from'     => $opts['sku'],
                'size_from'    => $opts['current_size'],
                'sku_to'       => $target['sku'],
                'size_to'      => $target['label'],
                'method'       => $method,
                'note'         => $request->getData('note'),
            ],
        ]);

        return [
            'success' => true,
            'message' => sprintf('Đã tạo yêu cầu đổi size #%s.', $request->getData('request_number')),
            'request' => $this->formatter->format($request),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $token): array
    {
        $order = $this->orderLookup->loadByToken($token);
        if ($order === null) {
            return $this->orderLookup->tokenError();
        }
        $info = $this->orderLookup->describe($order);
        return [
            'success'      => true,
            'order_number' => (string)$order->getIncrementId(),
            'requests'     => $info['exchanges'],
        ];
    }

    /**
     * @return OrderItem[]
     */
    private function resolveItems(Order $order, string $itemRef): array
    {
        $items = array_values($order->getAllVisibleItems());
        $ref = mb_strtolower(trim($itemRef));
        if ($ref === '') {
            return $items;
        }
        $matches = [];
        foreach ($items as $item) {
            $skus = [mb_strtolower((string)$item->getSku())];
            foreach ((array)$item->getChildrenItems() as $child) {
                $skus[] = mb_strtolower((string)$child->getSku());
            }
            if ($item->getProduct()) {
                $skus[] = mb_strtolower((string)$item->getProduct()->getSku());
            }
            if ((string)$item->getId() === $ref || in_array($ref, $skus, true)
                || mb_strpos(mb_strtolower((string)$item->getName()), $ref) !== false
            ) {
                $matches[] = $item;
            }
        }
        return $matches;
    }

    /**
     * @return array<string, mixed>
     */
    private function itemOptions(Order $order, OrderItem $item, array $orderInfo): array
    {
        $storeId = (int)$order->getStoreId();
        $variant = $this->variants($item, $storeId);
        $children = (array)$item->getChildrenItems();
        $child = $children ? reset($children) : null;
        $sku = (string)($child ? $child->getSku() : $item->getSku());

        $conditions = [];

        // 1. Order still pending and not packed
        $conditions[] = !empty($orderInfo['is_editable'])
            ? $this->condition('order_status', 'Đơn hàng đang chờ xử lý, chưa đóng gói', 'pass', 'Đơn hàng chưa được đóng gói nên có thể đổi size.')
            : $this->condition('order_status', 'Đơn hàng đang chờ xử lý, chưa đóng gói', 'fail', (string)($orderInfo['edit_block_reason'] ?: 'Đơn hàng không còn ở trạng thái cho phép đổi size.'));

        // 2. Full price
        $discounted = (float)$item->getDiscountAmount() > 0.001
            || ((float)$item->getOriginalPrice() > 0 && (float)$item->getPrice() < (float)$item->getOriginalPrice() - 0.01);
        $conditions[] = (!$discounted || $this->helper->isExchangeAllowedForDiscounted($storeId))
            ? $this->condition('full_price', 'Áp dụng cho sản phẩm nguyên giá', 'pass', $discounted ? 'Cửa hàng hỗ trợ cả sản phẩm giảm giá.' : 'Sản phẩm được mua nguyên giá.')
            : $this->condition('full_price', 'Áp dụng cho sản phẩm nguyên giá', 'fail', 'Sản phẩm được mua với giá khuyến mãi.');

        // 3. Once per line
        $existing = $this->exchangeCollectionFactory->create()
            ->addFieldToFilter('order_item_id', (int)$item->getId())
            ->addFieldToFilter('status', ['neq' => Request::STATUS_REJECTED])
            ->getFirstItem();
        $conditions[] = $existing->getId()
            ? $this->condition('once', 'Hỗ trợ đổi size một lần', 'fail', 'Sản phẩm đã có yêu cầu đổi #' . $existing->getData('request_number') . '.')
            : $this->condition('once', 'Hỗ trợ đổi size một lần', 'pass', 'Sản phẩm chưa đổi size lần nào.');

        $hasSizes = count($variant['sizes']) > 1;
        $eligible = $hasSizes && !array_filter($conditions, static fn ($c) => $c['status'] === 'fail');

        return [
            'item_id'      => (int)$item->getId(),
            'name'         => (string)$item->getName(),
            'sku'          => $sku,
            'color'        => $variant['color'],
            'current_size' => $variant['current_size'],
            'price'        => (float)$item->getPriceInclTax() ?: (float)$item->getPrice(),
            'image_url'    => $this->itemImage($orderInfo, (int)$item->getId()),
            'sizes'        => $variant['sizes'],
            'methods'      => [
                [
                    'value'     => Request::METHOD_BEFORE_PACKING,
                    'label'     => Request::METHOD_LABELS[Request::METHOD_BEFORE_PACKING],
                    'hint'      => 'Kho đóng gói size mới thay cho size cũ',
                    'available' => !empty($orderInfo['is_editable']),
                    'note'      => empty($orderInfo['is_editable']) ? (string)$orderInfo['edit_block_reason'] : null,
                ],
            ],
            'conditions'   => $conditions,
            'eligible'     => $eligible,
            'reason'       => $hasSizes ? null : 'Sản phẩm này không có size khác để đổi.',
        ];
    }

    /**
     * Sizes of the same configurable product in the same colour, in option order.
     *
     * @return array{color: ?string, current_size: ?string, sizes: array}
     */
    private function variants(OrderItem $item, int $storeId): array
    {
        $out = ['color' => null, 'current_size' => null, 'sizes' => []];
        foreach ((array)($item->getProductOptions()['attributes_info'] ?? []) as $opt) {
            $label = (string)($opt['label'] ?? '');
            if ($out['current_size'] === null && preg_match('/size|kích|cỡ/iu', $label)) {
                $out['current_size'] = (string)$opt['value'];
            } elseif ($out['color'] === null && preg_match('/colou?r|màu/iu', $label)) {
                $out['color'] = (string)$opt['value'];
            }
        }

        if ($item->getProductType() !== Configurable::TYPE_CODE) {
            return $out;
        }
        try {
            $product = $this->productRepository->getById((int)$item->getProductId(), false, $storeId);
        } catch (\Throwable $e) {
            return $out;
        }
        /** @var Configurable $type */
        $type = $product->getTypeInstance();
        $attributes = $type->getConfigurableAttributes($product);

        $selected = (array)($item->getProductOptions()['info_buyRequest']['super_attribute'] ?? []);
        $sizeAttr = null;
        $fixed = [];
        foreach ($attributes as $attribute) {
            $eav = $attribute->getProductAttribute();
            if (!$eav) {
                continue;
            }
            $code = (string)$eav->getAttributeCode();
            $label = (string)$attribute->getLabel() ?: (string)$eav->getStoreLabel();
            if ($sizeAttr === null && preg_match('/size|kich|kích|cỡ/iu', $code . ' ' . $label)) {
                $sizeAttr = $attribute;
            } elseif (isset($selected[$eav->getId()])) {
                $fixed[$code] = (string)$selected[$eav->getId()];
            }
        }
        if ($sizeAttr === null) {
            return $out;
        }
        $sizeCode = (string)$sizeAttr->getProductAttribute()->getAttributeCode();
        $currentValue = (string)($selected[$sizeAttr->getProductAttribute()->getId()] ?? '');

        $byValue = [];
        foreach ($type->getUsedProducts($product) as $child) {
            foreach ($fixed as $code => $value) {
                if ((string)$child->getData($code) !== $value) {
                    continue 2;
                }
            }
            $byValue[(string)$child->getData($sizeCode)] = $child;
        }

        foreach ((array)$sizeAttr->getOptions() as $option) {
            $value = (string)($option['value_index'] ?? '');
            if (!isset($byValue[$value])) {
                continue;
            }
            $child = $byValue[$value];
            $label = (string)($option['store_label'] ?? $option['label'] ?? $option['default_label'] ?? $value);
            $out['sizes'][] = [
                'label'    => strtoupper($label),
                'sku'      => (string)$child->getSku(),
                'in_stock' => $this->inStock((int)$child->getId(), $storeId),
                'current'  => $value === $currentValue || mb_strtolower($label) === mb_strtolower((string)$out['current_size']),
            ];
        }
        if ($out['current_size'] !== null) {
            $out['current_size'] = strtoupper($out['current_size']);
        }
        return $out;
    }

    private function inStock(int $productId, int $storeId): bool
    {
        try {
            $stock = $this->stockRegistry->getStockItem($productId);
            if (!$stock->getIsInStock()) {
                return false;
            }
            return !$stock->getManageStock() || (float)$stock->getQty() >= 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function itemImage(array $orderInfo, int $itemId): ?string
    {
        foreach ((array)($orderInfo['items'] ?? []) as $row) {
            if ((int)($row['item_id'] ?? 0) === $itemId) {
                return $row['image_url'] ?? null;
            }
        }
        return null;
    }

    private function condition(string $key, string $label, string $status, string $detail): array
    {
        return ['key' => $key, 'label' => $label, 'status' => $status, 'detail' => $detail];
    }
}
