<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Adminhtml\Ticket;

use DatumBridge\Chatbot\Model\Ticket\Ticket;
use DatumBridge\Chatbot\Model\ResourceModel\Ticket as TicketResource;
use DatumBridge\Chatbot\Model\ResourceModel\Ticket\CollectionFactory;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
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
    private OrderRepositoryInterface $orderRepository;
    private OrderStatusHistoryRepositoryInterface $historyRepository;

    public function __construct(
        Context $context,
        Filter $filter,
        CollectionFactory $collectionFactory,
        TicketResource $resource,
        OrderRepositoryInterface $orderRepository,
        OrderStatusHistoryRepositoryInterface $historyRepository
    ) {
        parent::__construct($context);
        $this->filter = $filter;
        $this->collectionFactory = $collectionFactory;
        $this->resource = $resource;
        $this->orderRepository = $orderRepository;
        $this->historyRepository = $historyRepository;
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
            if ($ticket->getData('status') === $status) {
                continue;
            }
            $ticket->setData('status', $status);
            $ticket->setData(Ticket::STATUS_TIME_COLUMNS[$status], gmdate('Y-m-d H:i:s'));
            $this->resource->save($ticket);
            $this->logOnOrder($ticket, $status);
            $updated++;
        }

        $this->messageManager->addSuccessMessage(__('%1 ticket(s) moved to "%2".', $updated, Ticket::STATUS_LABELS[$status]));
        return $redirect;
    }

    private function logOnOrder(Ticket $ticket, string $status): void
    {
        try {
            $order = $this->orderRepository->get((int)$ticket->getData('order_id'));
            $history = $order->addCommentToStatusHistory(sprintf(
                '[CSKH] Khiếu nại #%s chuyển sang: %s',
                $ticket->getData('ticket_number'),
                Ticket::STATUS_LABELS[$status]
            ), false, false);
            $history->setIsCustomerNotified(false);
            $this->historyRepository->save($history);
        } catch (\Throwable $e) {
            // The status change itself is saved; the order note is best effort.
        }
    }
}
