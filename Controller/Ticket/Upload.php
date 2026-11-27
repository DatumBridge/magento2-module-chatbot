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
use Magento\Framework\App\Action\HttpOptionsActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * POST /weaver/ticket/upload  (multipart/form-data)
 * Fields: upload_token = "dbu1..." from the ticket card, files[] = images.
 *
 * Called directly by the chatbox in the shopper's browser (another origin),
 * so it answers CORS. Access is controlled by the per-ticket upload token, not
 * by the origin or cookies.
 */
class Upload extends AbstractJsonPost implements HttpOptionsActionInterface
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

    public function execute(): Json
    {
        if ($this->request->isOptions()) {
            $result = $this->resultJsonFactory->create();
            return $this->withCors($result->setHttpResponseCode(204)->setData([]));
        }
        return $this->withCors(parent::execute());
    }

    protected function handle(array $body): array
    {
        return $this->ticketService->upload((string)($body['upload_token'] ?? ''), $this->uploadedFiles());
    }

    /**
     * Accepts "files[]" (several) or "file" (one) and returns a flat list.
     *
     * @return array<int, array<string, mixed>>
     */
    private function uploadedFiles(): array
    {
        $list = [];
        foreach (['files', 'file'] as $field) {
            $value = $this->request->getFiles($field);
            if (!$value) {
                continue;
            }
            $value = is_object($value) && method_exists($value, 'toArray') ? $value->toArray() : (array)$value;
            if (isset($value['tmp_name'])) {
                $value = [$value];
            }
            foreach ($value as $file) {
                if (is_array($file) && isset($file['tmp_name'])) {
                    $list[] = $file;
                }
            }
        }
        return $list;
    }

    private function withCors(Json $result): Json
    {
        $result->setHeader('Access-Control-Allow-Origin', '*', true);
        $result->setHeader('Access-Control-Allow-Methods', 'POST, OPTIONS', true);
        $result->setHeader('Access-Control-Allow-Headers', 'Content-Type', true);
        $result->setHeader('Access-Control-Max-Age', '600', true);
        return $result;
    }
}
