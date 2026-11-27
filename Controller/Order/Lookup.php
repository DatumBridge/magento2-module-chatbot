<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Order;

use DatumBridge\Chatbot\Controller\AbstractJsonPost;
use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Model\OrderLookup;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;

/**
 * POST /weaver/order/lookup
 * Body: {"order_number": "000000123", "verification": "0901234567"}
 *
 * Public by design, like Magento's own "Orders and Returns" page: no API token,
 * the shopper proves ownership with the email or phone on the order.
 */
class Lookup extends AbstractJsonPost
{
    private OrderLookup $orderLookup;
    private RemoteAddress $remoteAddress;

    public function __construct(
        HttpRequest $request,
        JsonFactory $resultJsonFactory,
        ChatbotHelper $helper,
        OrderLookup $orderLookup,
        RemoteAddress $remoteAddress
    ) {
        parent::__construct($request, $resultJsonFactory, $helper);
        $this->orderLookup = $orderLookup;
        $this->remoteAddress = $remoteAddress;
    }

    protected function handle(array $body): array
    {
        return $this->orderLookup->lookup(
            (string)($body['order_number'] ?? ''),
            (string)($body['verification'] ?? ''),
            (string)$this->remoteAddress->getRemoteAddress()
        );
    }
}
