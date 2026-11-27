<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Exchange;

use DatumBridge\Chatbot\Controller\AbstractJsonPost;
use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Model\Exchange\ExchangeService;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * POST /weaver/exchange/create
 * Body: {"order_access_token": "dbo1...", "item": "BLZ-M-BE", "new_size": "L",
 *        "method": "at_delivery|return_ship", "note": "optional"}
 */
class Create extends AbstractJsonPost
{
    private ExchangeService $exchangeService;

    public function __construct(
        HttpRequest $request,
        JsonFactory $resultJsonFactory,
        ChatbotHelper $helper,
        ExchangeService $exchangeService
    ) {
        parent::__construct($request, $resultJsonFactory, $helper);
        $this->exchangeService = $exchangeService;
    }

    protected function handle(array $body): array
    {
        return $this->exchangeService->create(
            (string)($body['order_access_token'] ?? ''),
            (string)($body['item'] ?? ''),
            (string)($body['new_size'] ?? ''),
            (string)($body['method'] ?? ''),
            (string)($body['note'] ?? '')
        );
    }
}
