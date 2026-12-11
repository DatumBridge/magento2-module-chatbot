<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Adminhtml\Ticket;

use DatumBridge\Chatbot\Model\CaseLog\CaseLogger;
use DatumBridge\Chatbot\Model\Ticket\Ticket;
use DatumBridge\Chatbot\Model\ResourceModel\Ticket as TicketResource;
use DatumBridge\Chatbot\Model\ResourceModel\Ticket\CollectionFactory;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Ui\Component\MassAction\Filter;

/**
 * Moves the selected tickets to the status given in the URL and logs the
 * change on each order, so the shopper sees it in the next ticket status check.
 */
class MassStatus extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'DatumBridge_Chatbot::ticket_update';

    private Filter $filter;
    private CollectionFactory $collectionFactory;
    private TicketResource $resource;
    private CaseLogger $caseLogger;

    public function __construct(
        Context $context,
        Filter $filter,
        CollectionFactory $collectionFactory,
        TicketResource $resource,
        CaseLogger $caseLogger
    ) {
        parent::__construct($context);
        $this->filter = $filter;
        $this->collectionFactory = $collectionFactory;
        $this->resource = $resource;
        $this->caseLogger = $caseLogger;
    }

    public function execute()
    {
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('*/*/index');
        $status = (string)$this->getRequest()->getParam('status');
        if (!isset(Ticket::STATUS_LABELS[$status]) || $status === Ticket::STATUS_RECEIVED) {
            $this->messageManager->addErrorMessage(__('Unknown ticket status.'));
            return $redirect;
        }

        $updated = 0;
        $collection = $this->filter->getCollection($this->collectionFactory->create());
        /** @var Ticket $ticket */
        foreach ($collection as $ticket) {
            $fromStatus = (string)$ticket->getData('status');
            if ($fromStatus === $status) {
                continue;
            }
            $ticket->setData('status', $status);
            $ticket->setData(Ticket::STATUS_TIME_COLUMNS[$status], gmdate('Y-m-d H:i:s'));
            $this->resource->save($ticket);
            $this->logOnOrder($ticket, $fromStatus, $status);
            $updated++;
        }

        $this->messageManager->addSuccessMessage(__('%1 ticket(s) moved to "%2".', $updated, Ticket::STATUS_LABELS[$status]));
        return $redirect;
    }

    private function logOnOrder(Ticket $ticket, string $fromStatus, string $status): void
    {
        $category = (string)$ticket->getData('category');
        $this->caseLogger->logAdmin((int)$ticket->getData('order_id'), Ticket::caseType($category), CaseLogger::ACTION_STATUS_CHANGED, [
            'source'        => CaseLogger::SOURCE_TICKET,
            'case_id'       => (int)$ticket->getId(),
            'case_number'   => (string)$ticket->getData('ticket_number'),
            'order_item_id' => (int)$ticket->getData('order_item_id') ?: null,
            'from_status'   => $fromStatus,
            'to_status'     => $status,
            'message'       => sprintf(
                '[CSKH] %s #%s chuyển sang: %s',
                Ticket::categoryLabel($category),
                $ticket->getData('ticket_number'),
                Ticket::STATUS_LABELS[$status]
            ),
        ]);
    }
}
