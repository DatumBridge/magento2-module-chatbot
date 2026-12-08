<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Helper;

use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Store\Model\ScopeInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Psr\Log\LoggerInterface;

class Data extends AbstractHelper
{
    public const XML_PATH_ENABLED         = 'datumbridge_chatbot/general/enabled';
    public const XML_PATH_BASE_URL        = 'datumbridge_chatbot/general/weaver_base_url';
    public const XML_PATH_API_KEY         = 'datumbridge_chatbot/general/weaver_api_key';
    public const XML_PATH_COOKIE_TTL      = 'datumbridge_chatbot/general/pat_cookie_ttl';
    public const XML_PATH_DEBUG_LOG       = 'datumbridge_chatbot/general/debug_log';

    public const XML_PATH_ORDER_LOOKUP_ENABLED   = 'datumbridge_chatbot/order_support/enabled';
    public const XML_PATH_ORDER_TOKEN_TTL        = 'datumbridge_chatbot/order_support/token_ttl';
    public const XML_PATH_ETA_DAYS_AFTER_ORDER   = 'datumbridge_chatbot/order_support/eta_days_after_order';
    public const XML_PATH_ETA_DAYS_AFTER_SHIP    = 'datumbridge_chatbot/order_support/eta_days_after_ship';
    public const XML_PATH_PACKING_STATUSES       = 'datumbridge_chatbot/order_support/packing_statuses';
    public const XML_PATH_DELIVERED_STATUSES     = 'datumbridge_chatbot/order_support/delivered_statuses';
    public const XML_PATH_EDITABLE_STATUSES      = 'datumbridge_chatbot/order_support/editable_statuses';
    public const XML_PATH_EXCHANGE_DISCOUNTED    = 'datumbridge_chatbot/order_support/exchange_discounted';

    public const COOKIE_NAME_CONVERSATION = 'weaver_conversation_id';
    public const COOKIE_NAME_PAT          = 'weaver_customer_pat';

    protected EncryptorInterface $encryptor;
    protected LoggerInterface $customLogger;

    public function __construct(
        Context $context,
        EncryptorInterface $encryptor,
        LoggerInterface $logger
    ) {
        parent::__construct($context);
        $this->encryptor = $encryptor;
        $this->customLogger = $logger;
    }

    public function isEnabled($storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getWeaverBaseUrl($storeId = null): string
    {
        $url = (string)$this->scopeConfig->getValue(
            self::XML_PATH_BASE_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return rtrim($url, '/');
    }

    public function getWeaverApiKey($storeId = null): string
    {
        $encrypted = (string)$this->scopeConfig->getValue(
            self::XML_PATH_API_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if (empty($encrypted)) {
            return '';
        }
        return (string)$this->encryptor->decrypt($encrypted);
    }

    public function getCookieTtl($storeId = null): int
    {
        $ttl = (int)$this->scopeConfig->getValue(
            self::XML_PATH_COOKIE_TTL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $ttl > 0 ? $ttl : 43200; // Default 12 hours
    }

    public function isDebugLogEnabled($storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_DEBUG_LOG,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function log(string $message, array $context = []): void
    {
        if ($this->isDebugLogEnabled()) {
            $formatted = '[DatumBridge_Chatbot] ' . $message;
            if (!empty($context)) {
                $formatted .= ' ' . json_encode($context);
            }
            $this->customLogger->info($formatted);
        }
    }

    public function isOrderLookupEnabled($storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_ORDER_LOOKUP_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getOrderTokenTtl($storeId = null): int
    {
        $ttl = (int)$this->scopeConfig->getValue(self::XML_PATH_ORDER_TOKEN_TTL, ScopeInterface::SCOPE_STORE, $storeId);
        return $ttl > 0 ? $ttl : 1800;
    }

    public function getEtaDaysAfterOrder($storeId = null): int
    {
        $days = $this->scopeConfig->getValue(self::XML_PATH_ETA_DAYS_AFTER_ORDER, ScopeInterface::SCOPE_STORE, $storeId);
        return is_numeric($days) && (int)$days >= 0 ? (int)$days : 5;
    }

    public function getEtaDaysAfterShip($storeId = null): int
    {
        $days = $this->scopeConfig->getValue(self::XML_PATH_ETA_DAYS_AFTER_SHIP, ScopeInterface::SCOPE_STORE, $storeId);
        return is_numeric($days) && (int)$days >= 0 ? (int)$days : 3;
    }

    /**
     * Order statuses that mean the warehouse has started packing the order.
     * An order with a shipment always counts as packed.
     *
     * @return string[]
     */
    public function getPackingStatuses($storeId = null): array
    {
        return $this->csvList(self::XML_PATH_PACKING_STATUSES, $storeId);
    }

    /**
     * Order statuses that mean the parcel reached the customer.
     *
     * @return string[]
     */
    public function getDeliveredStatuses($storeId = null): array
    {
        return $this->csvList(self::XML_PATH_DELIVERED_STATUSES, $storeId);
    }

    /**
     * Order statuses in which the shopper may still exchange a size or change
     * the delivery address/note (on top of "not packed, not shipped").
     *
     * @return string[]
     */
    public function getEditableStatuses($storeId = null): array
    {
        return $this->csvList(self::XML_PATH_EDITABLE_STATUSES, $storeId) ?: ['pending'];
    }

    public function isExchangeAllowedForDiscounted($storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_EXCHANGE_DISCOUNTED, ScopeInterface::SCOPE_STORE, $storeId);
    }

    private function csvList(string $path, $storeId): array
    {
        $raw = (string)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
        $parts = array_map('trim', explode(',', $raw));
        return array_values(array_filter($parts, static fn ($v) => $v !== ''));
    }
}
