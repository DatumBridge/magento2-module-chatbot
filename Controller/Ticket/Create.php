<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Ticket;

use DatumBridge\Chatbot\Controller\AbstractJsonPost;
use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Model\Ticket\TicketService;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * POST /weaver/ticket/create
 * Body: {"order_access_token": "dbo1...", "category": "defective", "item": "SKU (optional)",
 *        "description": "Áo bị bung chỉ ở tay"}
 * Return / exchange after delivery: category "return" or "exchange", plus
 *        "item", "qty" (default 1), "reason" (code from ticket/options; required
 *        for return) and "new_size" (required for exchange).
 * Cancel request (only before shipping): category "cancel", description optional.
 */
class Create extends AbstractJsonPost
{
    private TicketService $ticketService;

    public function __construct(
        HttpRequest $request,
        JsonFactory $resultJsonFactory,
        ChatbotHelper $helper,
        TicketService $ticketService
    ) {
        parent::__construct($request, $resultJsonFactory, $helper);
        $this->ticketService = $ticketService;
    }

    protected function handle(array $body): array
    {
        return $this->ticketService->create(
            (string)($body['order_access_token'] ?? ''),
            (string)($body['category'] ?? ''),
            (string)($body['item'] ?? ''),
            (string)($body['description'] ?? ''),
            $body['qty'] ?? null,
            (string)($body['reason'] ?? ''),
            (string)($body['new_size'] ?? '')
        );
    }
}
