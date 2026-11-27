<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Adminhtml\Exchange;

use DatumBridge\Chatbot\Model\Exchange\Request;
use DatumBridge\Chatbot\Model\ResourceModel\ExchangeRequest as ExchangeRequestResource;
use DatumBridge\Chatbot\Model\ResourceModel\ExchangeRequest\CollectionFactory;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Ui\Component\MassAction\Filter;

/**
 * Moves the selected requests to the status given in the URL and logs the
 * change on each order, so the shopper sees it in the next lookup.
 */
class MassStatus extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'DatumBridge_Chatbot::exchange_update';

    private Filter $filter;
    private CollectionFactory $collectionFactory;
    private ExchangeRequestResource $resource;
    private OrderRepositoryInterface $orderRepository;
    private OrderStatusHistoryRepositoryInterface $historyRepository;

    public function __construct(
        Context $context,
        Filter $filter,
        CollectionFactory $collectionFactory,
        ExchangeRequestResource $resource,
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
        if (!isset(Request::STATUS_LABELS[$status]) || $status === Request::STATUS_CREATED) {
            $this->messageManager->addErrorMessage(__('Unknown exchange status.'));
            return $redirect;
        }

        $updated = 0;
        $collection = $this->filter->getCollection($this->collectionFactory->create());
        /** @var Request $request */
        foreach ($collection as $request) {
            if ($request->getData('status') === $status) {
                continue;
            }
            $request->setData('status', $status);
            $request->setData(Request::STATUS_TIME_COLUMNS[$status], gmdate('Y-m-d H:i:s'));
            $this->resource->save($request);
            $this->logOnOrder($request, $status);
            $updated++;
        }

        $this->messageManager->addSuccessMessage(__('%1 request(s) moved to "%2".', $updated, Request::STATUS_LABELS[$status]));
        return $redirect;
    }

    private function logOnOrder(Request $request, string $status): void
    {
        try {
            $order = $this->orderRepository->get((int)$request->getData('order_id'));
            $history = $order->addCommentToStatusHistory(sprintf(
                '[CSKH] Yêu cầu đổi size #%s chuyển sang: %s',
                $request->getData('request_number'),
                Request::STATUS_LABELS[$status]
            ), false, false);
            $history->setIsCustomerNotified(false);
            $this->historyRepository->save($history);
        } catch (\Throwable $e) {
            // The status change itself is saved; the order note is best effort.
        }
    }
}
