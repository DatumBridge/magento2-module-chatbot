<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Service;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Model\CustomerAccessToken;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Keeps the `weaver_customer_token` cookie in step with the customer session:
 * set at login (and when the widget asks for the PAT), revoked at logout.
 * The cookie is readable by JS on purpose: the chatbox widget forwards it.
 */
class CustomerTokenCookie
{
    private CustomerAccessToken $customerToken;
    private CookieManagerInterface $cookieManager;
    private CookieMetadataFactory $cookieMetadataFactory;
    private RequestInterface $request;
    private StoreManagerInterface $storeManager;
    private ChatbotHelper $helper;

    public function __construct(
        CustomerAccessToken $customerToken,
        CookieManagerInterface $cookieManager,
        CookieMetadataFactory $cookieMetadataFactory,
        RequestInterface $request,
        StoreManagerInterface $storeManager,
        ChatbotHelper $helper
    ) {
        $this->customerToken = $customerToken;
        $this->cookieManager = $cookieManager;
        $this->cookieMetadataFactory = $cookieMetadataFactory;
        $this->request = $request;
        $this->storeManager = $storeManager;
        $this->helper = $helper;
    }

    /**
     * Mint a token for the customer and store it in the cookie.
     *
     * @return array{token: string, expires_at: int}|null
     */
    public function set(int $customerId): ?array
    {
        if ($customerId <= 0 || !$this->helper->isOrderLookupEnabled()) {
            return null;
        }
        try {
            $websiteId = (int)$this->storeManager->getStore()->getWebsiteId();
            $ttl = $this->helper->getCookieTtl();
            $issued = $this->customerToken->issue($customerId, $websiteId, $ttl);
            $metadata = $this->cookieMetadataFactory
                ->createPublicCookieMetadata()
                ->setDuration($ttl)
                ->setPath('/')
                ->setHttpOnly(false)
                ->setSameSite('Lax')
                ->setSecure($this->request->isSecure());
            $this->cookieManager->setPublicCookie(CustomerAccessToken::COOKIE_NAME, $issued['token'], $metadata);
            return $issued;
        } catch (\Throwable $e) {
            $this->helper->log('Could not set customer token cookie: ' . $e->getMessage());
            return null;
        }
    }

    public function clear(): void
    {
        try {
            $current = (string)$this->cookieManager->getCookie(CustomerAccessToken::COOKIE_NAME);
            if ($current !== '') {
                $this->customerToken->revoke($current);
            }
            $metadata = $this->cookieMetadataFactory
                ->createPublicCookieMetadata()
                ->setPath('/')
                ->setSameSite('Lax')
                ->setSecure($this->request->isSecure());
            $this->cookieManager->deleteCookie(CustomerAccessToken::COOKIE_NAME, $metadata);
        } catch (\Throwable $e) {
            $this->helper->log('Could not clear customer token cookie: ' . $e->getMessage());
        }
    }
}
