<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Exchange;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

/**
 * Public view of an exchange request, including its four-step timeline
 * (Đã tạo yêu cầu → Đang kiểm tra → Đổi size thành công).
 * Size exchanges happen before packing, so there is no pickup step; requests
 * left in the legacy "awaiting_pickup" status keep the old four-step timeline.
 */
class RequestFormatter
{
    private const FLOW = [
        Request::STATUS_CREATED,
        Request::STATUS_REVIEWING,
        Request::STATUS_COMPLETED,
    ];

    private const LEGACY_FLOW = [
        Request::STATUS_CREATED,
        Request::STATUS_REVIEWING,
        Request::STATUS_AWAITING,
        Request::STATUS_COMPLETED,
    ];

    private TimezoneInterface $timezone;

    public function __construct(TimezoneInterface $timezone)
    {
        $this->timezone = $timezone;
    }

    /**
     * @return array<string, mixed>
     */
    public function format(Request $request): array
    {
        $status = (string)$request->getData('status');
        $rejected = $status === Request::STATUS_REJECTED;
        $flow = ($status === Request::STATUS_AWAITING || $request->getData('awaiting_at'))
            ? self::LEGACY_FLOW
            : self::FLOW;
        $reached = array_search($status, $flow, true);

        $timeline = [];
        foreach ($flow as $i => $step) {
            $at = $request->getData(Request::STATUS_TIME_COLUMNS[$step]);
            if ($rejected) {
                $state = $at ? 'done' : 'canceled';
            } elseif ($reached !== false && $i < $reached) {
                $state = 'done';
            } elseif ($reached !== false && $i === $reached) {
                $state = $step === Request::STATUS_COMPLETED ? 'done' : 'current';
            } else {
                $state = 'pending';
            }
            $timeline[] = [
                'key'    => $step,
                'label'  => Request::STATUS_LABELS[$step],
                'date'   => $at ? $this->local((string)$at) : null,
                'status' => $state,
            ];
        }

        $method = (string)$request->getData('method');
        return [
            'request_number' => (string)$request->getData('request_number'),
            'order_number'   => (string)$request->getData('order_increment_id'),
            'status'         => $status,
            'status_label'   => Request::STATUS_LABELS[$status] ?? $status,
            'product_name'   => (string)$request->getData('product_name'),
            'color'          => $request->getData('color'),
            'size_from'      => $request->getData('size_from'),
            'size_to'        => $request->getData('size_to'),
            'sku_to'         => $request->getData('sku_to'),
            'method'         => $method,
            'method_label'   => Request::METHOD_LABELS[$method] ?? $method,
            'created_at'     => $this->local((string)$request->getData('created_at'), 'd/m/Y H:i'),
            'timeline'       => $timeline,
        ];
    }

    private function local(string $utc, string $format = 'd/m'): ?string
    {
        try {
            return $this->timezone->date(new \DateTime($utc, new \DateTimeZone('UTC')))->format($format);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
