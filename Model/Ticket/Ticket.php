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

    /** Category => [label, needs an order item]. */
    public const CATEGORIES = [
        'defective'     => ['Sản phẩm lỗi/hư hỏng', true],
        'missing_item'  => ['Thiếu hàng', true],
        'late_delivery' => ['Giao hàng chậm', false],
        'wrong_item'    => ['Sai sản phẩm', true],
        'refund'        => ['Hoàn tiền', false],
        'other'         => ['Khác', false],
    ];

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
