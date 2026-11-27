<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Observer;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Service\CustomerTokenCookie;
use DatumBridge\Chatbot\Service\WeaverClient;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;

class CustomerLoginObserver implements ObserverInterface
{
    protected CookieManagerInterface $cookieManager;
    protected CookieMetadataFactory $cookieMetadataFactory;
    protected CustomerSession $customerSession;
    protected ChatbotHelper $helper;
    protected WeaverClient $weaverClient;
    protected RequestInterface $request;
    protected CustomerTokenCookie $customerTokenCookie;

    public function __construct(
        CookieManagerInterface $cookieManager,
        CookieMetadataFactory $cookieMetadataFactory,
        CustomerSession $customerSession,
        ChatbotHelper $helper,
        WeaverClient $weaverClient,
        RequestInterface $request,
        CustomerTokenCookie $customerTokenCookie
    ) {
        $this->cookieManager = $cookieManager;
        $this->cookieMetadataFactory = $cookieMetadataFactory;
        $this->customerSession = $customerSession;
        $this->helper = $helper;
        $this->weaverClient = $weaverClient;
        $this->request = $request;
        $this->customerTokenCookie = $customerTokenCookie;
    }

    public function execute(Observer $observer): void
    {
        if (!$this->helper->isEnabled()) {
            return;
        }

        try {
            // 1. Get customer from observer event
            $customer = $observer->getEvent()->getCustomer();
            if (!$customer || !$customer->getId()) {
                $this->helper->log('Customer login event without valid customer object');
                return;
            }
            $externalUserId = (string)$customer->getId();

            // Customer token for the "my orders" tools; does not depend on Weaver being reachable.
            $this->customerTokenCookie->set((int)$customer->getId());

            // 2. Get Magento Customer Session ID
            $sessionId = (string)$this->customerSession->getSessionId();
            if (empty($sessionId)) {
                $sessionId = session_id() ?: ('sid_' . $externalUserId . '_' . time());
            }

            // 3. Retrieve conversationId from cookie (set by Chatbox widget)
            $conversationId = $this->cookieManager->getCookie(ChatbotHelper::COOKIE_NAME_CONVERSATION);

            $this->helper->log('Customer logged in', [
                'customerId'     => $externalUserId,
                'sessionId'      => $sessionId,
                'conversationId' => $conversationId
            ]);

            // Mint or create Weaver conversation and Session PAT
            if (!empty($sessionId)) {
                $result = $this->weaverClient->getOrCreateSessionPat($sessionId, $conversationId, $externalUserId);

                if ($result && !empty($result['pat'])) {
                    $pat = (string)$result['pat'];
                    $resolvedConvId = (string)($result['conversationId'] ?? $conversationId);
                    $ttl = $this->helper->getCookieTtl();

                    // 1. Ensure conversationId is stored in public cookie so Chatbox uses this active session
                    $convCookieMetadata = $this->cookieMetadataFactory
                        ->createPublicCookieMetadata()
                        ->setDuration(86400 * 7)
                        ->setPath('/')
                        ->setHttpOnly(false)
                        ->setSameSite('Lax')
                        ->setSecure($this->request->isSecure());
                    $this->cookieManager->setPublicCookie(ChatbotHelper::COOKIE_NAME_CONVERSATION, $resolvedConvId, $convCookieMetadata);

                    // 2. Store PAT into public cookie so Chatbox Widget JS can attach it in headers
                    $patCookieMetadata = $this->cookieMetadataFactory
                        ->createPublicCookieMetadata()
                        ->setDuration($ttl)
                        ->setPath('/')
                        ->setHttpOnly(false)
                        ->setSameSite('Lax')
                        ->setSecure($this->request->isSecure());
                    $this->cookieManager->setPublicCookie(ChatbotHelper::COOKIE_NAME_PAT, $pat, $patCookieMetadata);

                    // 3. Store into customer session for server-side access
                    $this->customerSession->setData('weaver_customer_pat', $pat);
                    $this->customerSession->setData('weaver_conversation_id', $resolvedConvId);

                    $this->helper->log('Weaver conversation and PAT successfully stored in cookies', [
                        'conversationId' => $resolvedConvId,
                        'patPrefix'      => substr($pat, 0, 10) . '...',
                        'ttl'            => $ttl
                    ]);
                } else {
                    $this->helper->log('Failed to get or create Session PAT from Weaver');
                }
            }
        } catch (\Throwable $e) {
            $this->helper->log('Exception in CustomerLoginObserver: ' . $e->getMessage());
        }
    }
}
