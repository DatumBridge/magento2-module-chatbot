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
 * POST /weaver/customer/order
 * Body: {"customer_access_token": "dbc1...", "order_number": "000000123"}
 */
class Order extends AbstractJsonPost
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
        return $this->customerOrders->detail(
            (string)($body['customer_access_token'] ?? ''),
            (string)($body['order_number'] ?? '')
        );
    }
}
