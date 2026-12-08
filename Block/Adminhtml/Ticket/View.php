<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Block\Adminhtml\Ticket;

use DatumBridge\Chatbot\Model\ResourceModel\TicketImage\CollectionFactory as ImageCollectionFactory;
use DatumBridge\Chatbot\Model\Ticket\Ticket;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

/**
 * Renders the ticket detail page. The controller hands over the loaded ticket.
 */
class View extends Template
{
    private ImageCollectionFactory $imageCollectionFactory;
    private TimezoneInterface $timezone;

    public function __construct(
        Context $context,
        ImageCollectionFactory $imageCollectionFactory,
        TimezoneInterface $timezone,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->imageCollectionFactory = $imageCollectionFactory;
        $this->timezone = $timezone;
    }

    public function getTicket(): Ticket
    {
        return $this->getData('ticket');
    }

    public function canEdit(): bool
    {
        return $this->_authorization->isAllowed('DatumBridge_Chatbot::ticket_update');
    }

    /** @return array<int, array{url: string, name: string, size: int}> */
    public function getImages(): array
    {
        $images = [];
        $collection = $this->imageCollectionFactory->create()
            ->addFieldToFilter('ticket_id', (int)$this->getTicket()->getId())
            ->setOrder('entity_id', 'ASC');
        foreach ($collection as $image) {
            $images[] = [
                'url'  => $this->getUrl('datumbridge/ticket/image', ['id' => $image->getId()]),
                'name' => (string)$image->getData('original_name'),
                'size' => (int)$image->getData('size'),
            ];
        }
        return $images;
    }

    public function getOrderUrl(): ?string
    {
        $orderId = (int)$this->getTicket()->getData('order_id');
        return $orderId ? $this->getUrl('sales/order/view', ['order_id' => $orderId]) : null;
    }

    public function getSaveUrl(): string
    {
        return $this->getUrl('datumbridge/ticket/save', ['id' => $this->getTicket()->getId()]);
    }

    public function getBackUrl(): string
    {
        return $this->getUrl('datumbridge/ticket/index');
    }

    public function getStatusLabel(): string
    {
        $status = (string)$this->getTicket()->getData('status');
        return Ticket::STATUS_LABELS[$status] ?? $status;
    }

    public function getReasonLabel(): ?string
    {
        return Ticket::reasonLabel($this->getTicket()->getData('reason'));
    }

    public function getCategoryLabel(): string
    {
        return Ticket::categoryLabel((string)$this->getTicket()->getData('category'));
    }

    /** Statuses offered in the form: "received" only while the ticket is still in it. */
    public function getStatusOptions(): array
    {
        $current = (string)$this->getTicket()->getData('status');
        $options = Ticket::STATUS_LABELS;
        if ($current !== Ticket::STATUS_RECEIVED) {
            unset($options[Ticket::STATUS_RECEIVED]);
        }
        return $options;
    }

    public function getCategoryOptions(): array
    {
        return array_map(static fn (array $def) => $def[0], Ticket::CATEGORIES);
    }

    /** Status timeline, in order, with the time each step was reached (or null). */
    public function getTimeline(): array
    {
        $timeline = [];
        foreach (Ticket::STATUS_TIME_COLUMNS as $status => $column) {
            $timeline[] = [
                'label' => Ticket::STATUS_LABELS[$status],
                'time'  => $this->formatTicketTime($this->getTicket()->getData($column)),
            ];
        }
        return $timeline;
    }

    public function formatTicketTime($value): ?string
    {
        if (empty($value)) {
            return null;
        }
        return $this->timezone->formatDateTime($value, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::SHORT);
    }
}
