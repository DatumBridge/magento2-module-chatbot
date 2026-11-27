<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Session;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Service\CustomerTokenCookie;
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
    protected CustomerTokenCookie $customerTokenCookie;

    public function __construct(
        Context $context,
        JsonFactory $resultJsonFactory,
        CustomerSession $customerSession,
        ChatbotHelper $helper,
        WeaverClient $weaverClient,
        CookieManagerInterface $cookieManager,
        CookieMetadataFactory $cookieMetadataFactory,
        CustomerTokenCookie $customerTokenCookie
    ) {
        parent::__construct($context);
        $this->resultJsonFactory = $resultJsonFactory;
        $this->customerSession = $customerSession;
        $this->helper = $helper;
        $this->weaverClient = $weaverClient;
        $this->cookieManager = $cookieManager;
        $this->cookieMetadataFactory = $cookieMetadataFactory;
        $this->customerTokenCookie = $customerTokenCookie;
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
        // Fresh customer token every time the widget syncs the session.
        $customerToken = $this->customerTokenCookie->set((int)$customerId);
        $sessionId = (string)$this->customerSession->getSessionId();
        if (empty($sessionId)) {
            $sessionId = session_id() ?: ('sid_' . $customerId . '_' . time());
        }

        // 1. Read conversationId from query/body parameter or fallback to cookie
        $conversationId = (string)$this->getRequest()->getParam('conversationId');
        if (empty($conversationId)) {
            $conversationId = (string)$this->cookieManager->getCookie(ChatbotHelper::COOKIE_NAME_CONVERSATION);
        }

        // 2. Mint or create Weaver conversation and Session PAT
        $mintResult = $this->weaverClient->getOrCreateSessionPat($sessionId, $conversationId, $customerId);

        if ($mintResult && !empty($mintResult['pat'])) {
            $pat = (string)$mintResult['pat'];
            $resolvedConvId = (string)($mintResult['conversationId'] ?? $conversationId);
            $ttl = $this->helper->getCookieTtl();

            // 1. Set conversationId cookie
            $convCookieMetadata = $this->cookieMetadataFactory
                ->createPublicCookieMetadata()
                ->setDuration(86400 * 7)
                ->setPath('/')
                ->setHttpOnly(false)
                ->setSameSite('Lax')
                ->setSecure($this->getRequest()->isSecure());
            $this->cookieManager->setPublicCookie(ChatbotHelper::COOKIE_NAME_CONVERSATION, $resolvedConvId, $convCookieMetadata);

            // 2. Set PAT cookie
            $patCookieMetadata = $this->cookieMetadataFactory
                ->createPublicCookieMetadata()
                ->setDuration($ttl)
                ->setPath('/')
                ->setHttpOnly(false)
                ->setSameSite('Lax')
                ->setSecure($this->getRequest()->isSecure());
            $this->cookieManager->setPublicCookie(ChatbotHelper::COOKIE_NAME_PAT, $pat, $patCookieMetadata);
            $this->customerSession->setData('weaver_customer_pat', $pat);
            $this->customerSession->setData('weaver_conversation_id', $resolvedConvId);

            return $result->setData([
                'success'        => true,
                'isLoggedIn'     => true,
                'pat'            => $pat,
                'conversationId' => $resolvedConvId,
                'expiresAt'      => $mintResult['expiresAt'] ?? null,
                'customerToken'  => $customerToken['token'] ?? null
            ]);
        }

        return $result->setData([
            'success'    => false,
            'isLoggedIn' => true,
            'pat'        => null,
            'customerToken' => $customerToken['token'] ?? null,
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
