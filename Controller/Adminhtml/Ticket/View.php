<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Adminhtml\Ticket;

use DatumBridge\Chatbot\Model\ResourceModel\Ticket as TicketResource;
use DatumBridge\Chatbot\Model\Ticket\TicketFactory;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\Result\PageFactory;

/**
 * Ticket detail page: everything about one complaint, its photos, and (for
 * admins with ticket_update) a form to change status, category and the
 * internal note.
 */
class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'DatumBridge_Chatbot::ticket_view';

    private PageFactory $resultPageFactory;
    private TicketFactory $ticketFactory;
    private TicketResource $ticketResource;

    public function __construct(
        Context $context,
        PageFactory $resultPageFactory,
        TicketFactory $ticketFactory,
        TicketResource $ticketResource
    ) {
        parent::__construct($context);
        $this->resultPageFactory = $resultPageFactory;
        $this->ticketFactory = $ticketFactory;
        $this->ticketResource = $ticketResource;
    }

    public function execute()
    {
        $ticket = $this->ticketFactory->create();
        $this->ticketResource->load($ticket, (int)$this->getRequest()->getParam('id'));
        if (!$ticket->getId()) {
            $this->messageManager->addErrorMessage(__('This ticket no longer exists.'));
            return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('*/*/index');
        }

        $page = $this->resultPageFactory->create();
        $page->setActiveMenu('DatumBridge_Chatbot::ticket');
        $page->getConfig()->getTitle()->prepend(__('AI Support Tickets'));
        $page->getConfig()->getTitle()->prepend(__('Ticket #%1', $ticket->getData('ticket_number')));
        $page->getLayout()->getBlock('datumbridge.ticket.view')->setTicket($ticket);
        return $page;
    }
}
