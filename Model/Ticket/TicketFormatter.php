<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Ticket;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

/**
 * Public view of a ticket with its four-step timeline
 * (Đã tiếp nhận → Đang xử lý → Chờ phản hồi khách → Đã giải quyết).
 */
class TicketFormatter
{
    private const FLOW = [
        Ticket::STATUS_RECEIVED,
        Ticket::STATUS_PROCESSING,
        Ticket::STATUS_AWAITING,
        Ticket::STATUS_RESOLVED,
    ];

    private TimezoneInterface $timezone;

    public function __construct(TimezoneInterface $timezone)
    {
        $this->timezone = $timezone;
    }

    /**
     * @return array<string, mixed>
     */
    public function format(Ticket $ticket): array
    {
        $status = (string)$ticket->getData('status');
        $reached = array_search($status, self::FLOW, true);

        $timeline = [];
        foreach (self::FLOW as $i => $step) {
            $at = $ticket->getData(Ticket::STATUS_TIME_COLUMNS[$step]);
            if ($reached !== false && $i < $reached) {
                $state = 'done';
            } elseif ($reached !== false && $i === $reached) {
                $state = $step === Ticket::STATUS_RESOLVED ? 'done' : 'current';
            } else {
                $state = 'pending';
            }
            // "Chờ phản hồi khách" is optional: skip its date when staff went straight to resolved.
            $timeline[] = [
                'key'    => $step,
                'label'  => Ticket::STATUS_LABELS[$step],
                'date'   => $at ? $this->local((string)$at) : null,
                'status' => $state,
            ];
        }

        $category = (string)$ticket->getData('category');
        return [
            'ticket_number'  => (string)$ticket->getData('ticket_number'),
            'order_number'   => (string)$ticket->getData('order_increment_id'),
            'category'       => $category,
            'category_label' => Ticket::categoryLabel($category),
            'status'         => $status,
            'status_label'   => Ticket::STATUS_LABELS[$status] ?? $status,
            'product_name'   => $ticket->getData('product_name'),
            'sku'            => $ticket->getData('sku'),
            'qty'            => $ticket->getData('qty') !== null ? (float)$ticket->getData('qty') : null,
            'reason'         => $ticket->getData('reason'),
            'reason_label'   => Ticket::reasonLabel($ticket->getData('reason')),
            'size_to'        => $ticket->getData('size_to'),
            'needs_photos'   => $ticket->needsPhotos(),
            'description'    => $ticket->getData('description'),
            'image_count'    => (int)$ticket->getData('image_count'),
            'created_at'     => $this->local((string)$ticket->getData('created_at'), 'd/m/Y H:i'),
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
