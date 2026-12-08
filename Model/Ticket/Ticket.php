<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Ticket;

use DatumBridge\Chatbot\Model\ResourceModel\Ticket as TicketResource;
use Magento\Framework\Model\AbstractModel;

/**
 * A complaint / support request about one order.
 */
class Ticket extends AbstractModel
{
    public const STATUS_RECEIVED   = 'received';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_AWAITING   = 'awaiting_customer';
    public const STATUS_RESOLVED   = 'resolved';

    public const STATUS_LABELS = [
        self::STATUS_RECEIVED   => 'Đã tiếp nhận',
        self::STATUS_PROCESSING => 'Đang xử lý',
        self::STATUS_AWAITING   => 'Chờ phản hồi khách',
        self::STATUS_RESOLVED   => 'Đã giải quyết',
    ];

    public const STATUS_TIME_COLUMNS = [
        self::STATUS_RECEIVED   => 'created_at',
        self::STATUS_PROCESSING => 'processing_at',
        self::STATUS_AWAITING   => 'awaiting_at',
        self::STATUS_RESOLVED   => 'resolved_at',
    ];

    public const CATEGORY_RETURN   = 'return';
    public const CATEGORY_EXCHANGE = 'exchange';
    public const CATEGORY_CANCEL   = 'cancel';

    /** Category => [label, needs an order item]. */
    public const CATEGORIES = [
        'defective'     => ['Sản phẩm lỗi/hư hỏng', true],
        'missing_item'  => ['Thiếu hàng', true],
        'late_delivery' => ['Giao hàng chậm', false],
        'wrong_item'    => ['Sai sản phẩm', true],
        'refund'        => ['Hoàn tiền', false],
        'other'         => ['Khác', false],
        // Requests staff process by hand; the assistant only opens the ticket.
        self::CATEGORY_RETURN   => ['Hoàn trả hàng', true],
        self::CATEGORY_EXCHANGE => ['Đổi hàng sau khi nhận', true],
        self::CATEGORY_CANCEL   => ['Yêu cầu hủy đơn', false],
    ];

    /** Return / exchange tickets: one product line and a quantity, only after delivery. */
    public const ITEM_REQUEST_CATEGORIES = [self::CATEGORY_RETURN, self::CATEGORY_EXCHANGE];

    /** Sample reasons the shopper picks from for a return or an exchange after delivery. */
    public const RETURN_REASONS = [
        'wrong_size'       => 'Không vừa size',
        'not_as_described' => 'Không giống mô tả/hình ảnh',
        'defective'        => 'Sản phẩm lỗi/hư hỏng',
        'wrong_item'       => 'Giao sai sản phẩm/màu',
        'quality'          => 'Chất lượng không như mong đợi',
        'changed_mind'     => 'Không còn nhu cầu',
        'other'            => 'Lý do khác',
    ];

    /** Case type written to the order case log for a ticket of this category. */
    public static function caseType(string $category): string
    {
        switch ($category) {
            case self::CATEGORY_RETURN:
                return 'return';
            case self::CATEGORY_EXCHANGE:
                return 'exchange';
            case self::CATEGORY_CANCEL:
                return 'cancel';
            default:
                return 'complaint';
        }
    }

    public static function reasonLabel(?string $reason): ?string
    {
        return $reason === null || $reason === '' ? null : (self::RETURN_REASONS[$reason] ?? $reason);
    }

    /** A return ticket is not complete until the shopper sent at least one photo. */
    public function needsPhotos(): bool
    {
        return $this->getData('category') === self::CATEGORY_RETURN && (int)$this->getData('image_count') < 1;
    }

    public const MAX_IMAGES = 5;

    protected $_eventPrefix = 'datumbridge_support_ticket';

    protected function _construct()
    {
        $this->_init(TicketResource::class);
    }

    public static function categoryLabel(string $category): string
    {
        return self::CATEGORIES[$category][0] ?? $category;
    }
}
