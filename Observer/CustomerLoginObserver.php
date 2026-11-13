<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Observer;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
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

    public function __construct(
        CookieManagerInterface $cookieManager,
        CookieMetadataFactory $cookieMetadataFactory,
        CustomerSession $customerSession,
        ChatbotHelper $helper,
        WeaverClient $weaverClient,
        RequestInterface $request
    ) {
        $this->cookieManager = $cookieManager;
        $this->cookieMetadataFactory = $cookieMetadataFactory;
        $this->customerSession = $customerSession;
        $this->helper = $helper;
        $this->weaverClient = $weaverClient;
        $this->request = $request;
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

            // If a conversation was opened before login, mint the session PAT
            if (!empty($conversationId) && !empty($sessionId)) {
                $result = $this->weaverClient->mintSessionPat($sessionId, $conversationId, $externalUserId);

                if ($result && !empty($result['pat'])) {
                    $pat = (string)$result['pat'];
                    $ttl = $this->helper->getCookieTtl();

                    // Store PAT into customer session for server-side access
                    $this->customerSession->setData('weaver_customer_pat', $pat);

                    // Write PAT to public cookie so Chatbox Widget JS can attach it in headers
                    $cookieMetadata = $this->cookieMetadataFactory
                        ->createPublicCookieMetadata()
                        ->setDuration($ttl)
                        ->setPath('/')
                        ->setHttpOnly(false)
                        ->setSameSite('Lax')
                        ->setSecure($this->request->isSecure());

                    $this->cookieManager->setPublicCookie(ChatbotHelper::COOKIE_NAME_PAT, $pat, $cookieMetadata);

                    $this->helper->log('Weaver PAT successfully stored in cookie and customer session', [
                        'cookieName' => ChatbotHelper::COOKIE_NAME_PAT,
                        'ttl'        => $ttl
                    ]);
                }
            } else {
                $this->helper->log('No active weaver_conversation_id found during login. PAT will be minted on demand if chat opens.');
            }
        } catch (\Throwable $e) {
            $this->helper->log('Exception in CustomerLoginObserver: ' . $e->getMessage());
        }
    }
}
