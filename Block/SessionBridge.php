<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Block;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

class SessionBridge extends Template
{
    protected ChatbotHelper $helper;
    protected CustomerSession $customerSession;
    protected CookieManagerInterface $cookieManager;

    public function __construct(
        Context $context,
        ChatbotHelper $helper,
        CustomerSession $customerSession,
        CookieManagerInterface $cookieManager,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->helper = $helper;
        $this->customerSession = $customerSession;
        $this->cookieManager = $cookieManager;
    }

    public function isEnabled(): bool
    {
        return $this->helper->isEnabled();
    }

    public function isLoggedIn(): bool
    {
        return (bool)$this->customerSession->isLoggedIn();
    }

    public function getCustomerId(): ?string
    {
        $id = $this->customerSession->getCustomerId();
        return $id ? (string)$id : null;
    }

    public function getConversationId(): ?string
    {
        return $this->cookieManager->getCookie(ChatbotHelper::COOKIE_NAME_CONVERSATION);
    }

    public function getCustomerPat(): ?string
    {
        return $this->cookieManager->getCookie(ChatbotHelper::COOKIE_NAME_PAT);
    }

    public function getMintPatUrl(): string
    {
        return $this->getUrl('weaver/session/pat');
    }
}
