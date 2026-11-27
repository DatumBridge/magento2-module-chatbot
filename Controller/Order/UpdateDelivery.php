<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Order;

use DatumBridge\Chatbot\Controller\AbstractJsonPost;
use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Model\DeliveryUpdater;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * POST /weaver/order/updateDelivery
 * Body: {"order_access_token": "dbo1...", "street": "456 Lê Lợi, P. Bến Nghé",
 *        "district": "Quận 1", "province": "TP.HCM", "note": "Giao giờ hành chính"}
 */
class UpdateDelivery extends AbstractJsonPost
{
    private DeliveryUpdater $deliveryUpdater;

    public function __construct(
        HttpRequest $request,
        JsonFactory $resultJsonFactory,
        ChatbotHelper $helper,
        DeliveryUpdater $deliveryUpdater
    ) {
        parent::__construct($request, $resultJsonFactory, $helper);
        $this->deliveryUpdater = $deliveryUpdater;
    }

    protected function handle(array $body): array
    {
        return $this->deliveryUpdater->update(
            (string)($body['order_access_token'] ?? ''),
            [
                'street'   => (string)($body['street'] ?? ''),
                'district' => (string)($body['district'] ?? ''),
                'province' => (string)($body['province'] ?? ''),
            ],
            (string)($body['note'] ?? '')
        );
    }
}
