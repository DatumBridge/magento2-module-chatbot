<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Customer;

use DatumBridge\Chatbot\Controller\AbstractJsonPost;
use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Model\CustomerOrders;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * POST /weaver/customer/orders
 * Body: {"customer_access_token": "dbc1...", "page": 1, "page_size": 5}
 */
class Orders extends AbstractJsonPost
{
    private CustomerOrders $customerOrders;

    public function __construct(
        HttpRequest $request,
        JsonFactory $resultJsonFactory,
        ChatbotHelper $helper,
        CustomerOrders $customerOrders
    ) {
        parent::__construct($request, $resultJsonFactory, $helper);
        $this->customerOrders = $customerOrders;
    }

    protected function handle(array $body): array
    {
        return $this->customerOrders->history(
            (string)($body['customer_access_token'] ?? ''),
            (int)($body['page'] ?? 1),
            (int)($body['page_size'] ?? 5)
        );
    }
}
