<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Exchange;

use DatumBridge\Chatbot\Model\ResourceModel\ExchangeRequest as ExchangeRequestResource;
use Magento\Framework\Model\AbstractModel;

/**
 * One size-exchange request for one order line.
 */
class Request extends AbstractModel
{
    public const STATUS_CREATED   = 'created';
    public const STATUS_REVIEWING = 'reviewing';
    /** Legacy: exchanges now happen before packing; returns after delivery go through support tickets. */
    public const STATUS_AWAITING  = 'awaiting_pickup';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_REJECTED  = 'rejected';

    /** The only method offered now: the warehouse packs the new size instead. */
    public const METHOD_BEFORE_PACKING = 'before_packing';
    /** Legacy methods, kept so older requests still show a label. */
    public const METHOD_AT_DELIVERY = 'at_delivery';
    public const METHOD_RETURN_SHIP = 'return_ship';

    public const STATUS_LABELS = [
        self::STATUS_CREATED   => 'Đã tạo yêu cầu',
        self::STATUS_REVIEWING => 'Đang kiểm tra',
        self::STATUS_AWAITING  => 'Chờ nhận hàng',
        self::STATUS_COMPLETED => 'Đổi size thành công',
        self::STATUS_REJECTED  => 'Từ chối',
    ];

    public const METHOD_LABELS = [
        self::METHOD_BEFORE_PACKING => 'Đổi size trước khi đóng gói',
        self::METHOD_AT_DELIVERY => 'Đổi ngay khi nhận hàng',
        self::METHOD_RETURN_SHIP => 'Gửi trả và đổi size',
    ];

    /** Column holding the time each status was reached. */
    public const STATUS_TIME_COLUMNS = [
        self::STATUS_CREATED   => 'created_at',
        self::STATUS_REVIEWING => 'reviewing_at',
        self::STATUS_AWAITING  => 'awaiting_at',
        self::STATUS_COMPLETED => 'completed_at',
        self::STATUS_REJECTED  => 'rejected_at',
    ];

    protected $_eventPrefix = 'datumbridge_exchange_request';

    protected function _construct()
    {
        $this->_init(ExchangeRequestResource::class);
    }
}
