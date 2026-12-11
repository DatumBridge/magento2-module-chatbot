<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Adminhtml\Ticket;

use DatumBridge\Chatbot\Model\CaseLog\CaseLogger;
use DatumBridge\Chatbot\Model\ResourceModel\Ticket as TicketResource;
use DatumBridge\Chatbot\Model\Ticket\Ticket;
use DatumBridge\Chatbot\Model\Ticket\TicketFactory;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;

/**
 * Saves the edit form of the ticket detail page: status, category and the
 * internal staff note. The shopper's description and photos stay as sent.
 * Status and category changes are logged on the order, like MassStatus.
 */
class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'DatumBridge_Chatbot::ticket_update';

    private const NOTE_MAX = 5000;

    private TicketFactory $ticketFactory;
    private TicketResource $ticketResource;
    private CaseLogger $caseLogger;

    public function __construct(
        Context $context,
        TicketFactory $ticketFactory,
        TicketResource $ticketResource,
        CaseLogger $caseLogger
    ) {
        parent::__construct($context);
        $this->ticketFactory = $ticketFactory;
        $this->ticketResource = $ticketResource;
        $this->caseLogger = $caseLogger;
    }

    public function execute()
    {
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $id = (int)$this->getRequest()->getParam('id');

        $ticket = $this->ticketFactory->create();
        $this->ticketResource->load($ticket, $id);
        if (!$ticket->getId()) {
            $this->messageManager->addErrorMessage(__('This ticket no longer exists.'));
            return $redirect->setPath('*/*/index');
        }
        $redirect->setPath('*/*/view', ['id' => $ticket->getId()]);

        $status = (string)$this->getRequest()->getParam('status');
        $category = (string)$this->getRequest()->getParam('category');
        $note = trim((string)$this->getRequest()->getParam('admin_note'));

        $oldStatus = (string)$ticket->getData('status');
        $oldCategory = (string)$ticket->getData('category');

        // "Received" is only the initial state; staff move tickets forward from it.
        if (!isset(Ticket::STATUS_LABELS[$status])
            || ($status === Ticket::STATUS_RECEIVED && $oldStatus !== Ticket::STATUS_RECEIVED)
        ) {
            $this->messageManager->addErrorMessage(__('Unknown ticket status.'));
            return $redirect;
        }
        if (!isset(Ticket::CATEGORIES[$category])) {
            $this->messageManager->addErrorMessage(__('Unknown ticket category.'));
            return $redirect;
        }
        if (mb_strlen($note) > self::NOTE_MAX) {
            $this->messageManager->addErrorMessage(__('The internal note is limited to %1 characters.', self::NOTE_MAX));
            return $redirect;
        }

        $changes = [];
        if ($status !== $oldStatus) {
            $ticket->setData('status', $status);
            $ticket->setData(Ticket::STATUS_TIME_COLUMNS[$status], gmdate('Y-m-d H:i:s'));
            $changes[] = sprintf('trạng thái: %s', Ticket::STATUS_LABELS[$status]);
        }
        if ($category !== $oldCategory) {
            $ticket->setData('category', $category);
            $changes[] = sprintf('loại: %s', Ticket::categoryLabel($category));
        }
        $noteChanged = $note !== (string)$ticket->getData('admin_note');
        $ticket->setData('admin_note', $note === '' ? null : $note);

        if (!$changes && !$noteChanged) {
            $this->messageManager->addNoticeMessage(__('Nothing to save.'));
            return $redirect;
        }

        try {
            $this->ticketResource->save($ticket);
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(__('Could not save the ticket: %1', $e->getMessage()));
            return $redirect;
        }
        if ($changes) {
            $this->logOnOrder($ticket, $oldStatus, $status, implode(', ', $changes));
        }

        $this->messageManager->addSuccessMessage(__('Ticket #%1 saved.', $ticket->getData('ticket_number')));
        return $redirect;
    }

    private function logOnOrder(Ticket $ticket, string $fromStatus, string $toStatus, string $summary): void
    {
        $category = (string)$ticket->getData('category');
        $this->caseLogger->logAdmin((int)$ticket->getData('order_id'), Ticket::caseType($category), CaseLogger::ACTION_STATUS_CHANGED, [
            'source'        => CaseLogger::SOURCE_TICKET,
            'case_id'       => (int)$ticket->getId(),
            'case_number'   => (string)$ticket->getData('ticket_number'),
            'order_item_id' => (int)$ticket->getData('order_item_id') ?: null,
            'from_status'   => $fromStatus,
            'to_status'     => $toStatus,
            'message'       => sprintf(
                '[CSKH] %s #%s cập nhật %s',
                Ticket::categoryLabel($category),
                $ticket->getData('ticket_number'),
                $summary
            ),
            'payload'       => ['changes' => $summary],
        ]);
    }
}
