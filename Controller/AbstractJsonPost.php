<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Base for the public, server-to-server JSON endpoints the AI assistant calls
 * through magento-mcp. Subclasses return a body with `success` and, on failure,
 * an `error_code` that maps to the HTTP status below.
 */
abstract class AbstractJsonPost implements HttpPostActionInterface, CsrfAwareActionInterface
{
    private const HTTP_CODES = [
        'invalid_input'  => 400,
        'token_invalid'  => 401,
        'not_found'      => 404,
        'not_allowed'    => 409,
        'rate_limited'   => 429,
    ];

    protected HttpRequest $request;
    protected JsonFactory $resultJsonFactory;
    protected ChatbotHelper $helper;

    public function __construct(HttpRequest $request, JsonFactory $resultJsonFactory, ChatbotHelper $helper)
    {
        $this->request = $request;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->helper = $helper;
    }

    /**
     * @param array<string, mixed> $body decoded request body
     * @return array<string, mixed>
     */
    abstract protected function handle(array $body): array;

    public function execute(): Json
    {
        $result = $this->resultJsonFactory->create();
        $result->setHeader('Cache-Control', 'no-store', true);

        if (!$this->helper->isOrderLookupEnabled()) {
            return $result->setHttpResponseCode(404)->setData([
                'success'    => false,
                'error_code' => 'disabled',
                'message'    => 'Tính năng hỗ trợ đơn hàng chưa được bật.',
            ]);
        }

        try {
            $data = $this->handle($this->body());
        } catch (\Throwable $e) {
            $this->helper->log(static::class . ' failed: ' . $e->getMessage());
            return $result->setHttpResponseCode(500)->setData([
                'success'    => false,
                'error_code' => 'internal_error',
                'message'    => 'Hệ thống đang gặp sự cố. Vui lòng thử lại sau.',
            ]);
        }

        $code = (string)($data['error_code'] ?? '');
        if (isset(self::HTTP_CODES[$code])) {
            $result->setHttpResponseCode(self::HTTP_CODES[$code]);
        }
        return $result->setData($data);
    }

    private function body(): array
    {
        $raw = (string)$this->request->getContent();
        if ($raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                return $json;
            }
        }
        return (array)$this->request->getPostValue();
    }

    // Server-to-server JSON endpoint without a browser session: no form key to check.
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
