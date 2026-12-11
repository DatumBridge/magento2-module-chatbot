<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Adminhtml\Exchange;

use DatumBridge\Chatbot\Model\CaseLog\CaseLogger;
use DatumBridge\Chatbot\Model\Exchange\Request;
use DatumBridge\Chatbot\Model\ResourceModel\ExchangeRequest as ExchangeRequestResource;
use DatumBridge\Chatbot\Model\ResourceModel\ExchangeRequest\CollectionFactory;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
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
    private CaseLogger $caseLogger;

    public function __construct(
        Context $context,
        Filter $filter,
        CollectionFactory $collectionFactory,
        ExchangeRequestResource $resource,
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
        if (!isset(Request::STATUS_LABELS[$status])
            || in_array($status, [Request::STATUS_CREATED, Request::STATUS_AWAITING], true)
        ) {
            $this->messageManager->addErrorMessage(__('Unknown exchange status.'));
            return $redirect;
        }

        $updated = 0;
        $collection = $this->filter->getCollection($this->collectionFactory->create());
        /** @var Request $request */
        foreach ($collection as $request) {
            $fromStatus = (string)$request->getData('status');
            if ($fromStatus === $status) {
                continue;
            }
            $request->setData('status', $status);
            $request->setData(Request::STATUS_TIME_COLUMNS[$status], gmdate('Y-m-d H:i:s'));
            $this->resource->save($request);
            $this->logOnOrder($request, $fromStatus, $status);
            $updated++;
        }

        $this->messageManager->addSuccessMessage(__('%1 request(s) moved to "%2".', $updated, Request::STATUS_LABELS[$status]));
        return $redirect;
    }

    private function logOnOrder(Request $request, string $fromStatus, string $status): void
    {
        $this->caseLogger->logAdmin((int)$request->getData('order_id'), CaseLogger::TYPE_EXCHANGE, CaseLogger::ACTION_STATUS_CHANGED, [
            'source'        => CaseLogger::SOURCE_EXCHANGE_REQUEST,
            'case_id'       => (int)$request->getId(),
            'case_number'   => (string)$request->getData('request_number'),
            'order_item_id' => (int)$request->getData('order_item_id') ?: null,
            'from_status'   => $fromStatus,
            'to_status'     => $status,
            'message'       => sprintf(
                '[CSKH] Yêu cầu đổi size #%s chuyển sang: %s',
                $request->getData('request_number'),
                Request::STATUS_LABELS[$status]
            ),
        ]);
    }
}
