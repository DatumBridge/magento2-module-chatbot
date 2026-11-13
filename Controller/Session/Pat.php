<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Session;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Service\WeaverClient;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;

class Pat extends Action implements HttpGetActionInterface, HttpPostActionInterface, CsrfAwareActionInterface
{
    protected JsonFactory $resultJsonFactory;
    protected CustomerSession $customerSession;
    protected ChatbotHelper $helper;
    protected WeaverClient $weaverClient;
    protected CookieManagerInterface $cookieManager;
    protected CookieMetadataFactory $cookieMetadataFactory;

    public function __construct(
        Context $context,
        JsonFactory $resultJsonFactory,
        CustomerSession $customerSession,
        ChatbotHelper $helper,
        WeaverClient $weaverClient,
        CookieManagerInterface $cookieManager,
        CookieMetadataFactory $cookieMetadataFactory
    ) {
        parent::__construct($context);
        $this->resultJsonFactory = $resultJsonFactory;
        $this->customerSession = $customerSession;
        $this->helper = $helper;
        $this->weaverClient = $weaverClient;
        $this->cookieManager = $cookieManager;
        $this->cookieMetadataFactory = $cookieMetadataFactory;
    }

    public function execute()
    {
        $result = $this->resultJsonFactory->create();

        if (!$this->helper->isEnabled()) {
            return $result->setData([
                'success' => false,
                'message' => 'Chatbot integration is disabled'
            ]);
        }

        $isLoggedIn = $this->customerSession->isLoggedIn();
        if (!$isLoggedIn) {
            return $result->setData([
                'success'    => true,
                'isLoggedIn' => false,
                'pat'        => null,
                'message'    => 'Customer is guest / pre-login'
            ]);
        }

        $customerId = (string)$this->customerSession->getCustomerId();
        $sessionId = (string)$this->customerSession->getSessionId();
        if (empty($sessionId)) {
            $sessionId = session_id() ?: ('sid_' . $customerId . '_' . time());
        }

        // 1. Read conversationId from query/body parameter or fallback to cookie
        $conversationId = (string)$this->getRequest()->getParam('conversationId');
        if (empty($conversationId)) {
            $conversationId = (string)$this->cookieManager->getCookie(ChatbotHelper::COOKIE_NAME_CONVERSATION);
        }

        if (empty($conversationId)) {
            return $result->setData([
                'success'    => false,
                'isLoggedIn' => true,
                'pat'        => null,
                'message'    => 'conversationId is required to mint PAT'
            ]);
        }

        // Save conversationId to cookie if provided via param
        $cookieMetadata = $this->cookieMetadataFactory
            ->createPublicCookieMetadata()
            ->setDuration(86400 * 7)
            ->setPath('/')
            ->setHttpOnly(false)
            ->setSameSite('Lax')
            ->setSecure($this->getRequest()->isSecure());
        $this->cookieManager->setPublicCookie(ChatbotHelper::COOKIE_NAME_CONVERSATION, $conversationId, $cookieMetadata);

        // 2. Mint PAT from Weaver
        $mintResult = $this->weaverClient->mintSessionPat($sessionId, $conversationId, $customerId);

        if ($mintResult && !empty($mintResult['pat'])) {
            $pat = (string)$mintResult['pat'];
            $ttl = $this->helper->getCookieTtl();

            // Set cookie
            $patCookieMetadata = $this->cookieMetadataFactory
                ->createPublicCookieMetadata()
                ->setDuration($ttl)
                ->setPath('/')
                ->setHttpOnly(false)
                ->setSameSite('Lax')
                ->setSecure($this->getRequest()->isSecure());
            $this->cookieManager->setPublicCookie(ChatbotHelper::COOKIE_NAME_PAT, $pat, $patCookieMetadata);
            $this->customerSession->setData('weaver_customer_pat', $pat);

            return $result->setData([
                'success'    => true,
                'isLoggedIn' => true,
                'pat'        => $pat,
                'expiresAt'  => $mintResult['expiresAt'] ?? null
            ]);
        }

        return $result->setData([
            'success'    => false,
            'isLoggedIn' => true,
            'pat'        => null,
            'message'    => 'Failed to mint PAT from Weaver Platform'
        ]);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
