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

class CustomerLogoutObserver implements ObserverInterface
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
            $sessionId = (string)$this->customerSession->getSessionId();
            $conversationId = $this->cookieManager->getCookie(ChatbotHelper::COOKIE_NAME_CONVERSATION);

            $this->helper->log('Customer logged out', [
                'sessionId'      => $sessionId,
                'conversationId' => $conversationId
            ]);

            if (!empty($sessionId)) {
                // Inform Weaver to revoke the active PAT hash for this session
                $this->weaverClient->revokeSessionPat($sessionId, $conversationId);
            }

            // Delete PAT from cookie
            $cookieMetadata = $this->cookieMetadataFactory
                ->createPublicCookieMetadata()
                ->setPath('/')
                ->setSameSite('Lax')
                ->setSecure($this->request->isSecure());

            $this->cookieManager->deleteCookie(ChatbotHelper::COOKIE_NAME_PAT, $cookieMetadata);

            // Revoke and delete the customer token used by the "my orders" tools
            $this->customerTokenCookie->clear();

            // Clear session data
            $this->customerSession->unsetData('weaver_customer_pat');

            $this->helper->log('Deleted weaver_customer_pat cookie on logout');
        } catch (\Throwable $e) {
            $this->helper->log('Exception in CustomerLogoutObserver: ' . $e->getMessage());
        }
    }
}
