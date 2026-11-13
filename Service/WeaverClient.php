<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Service;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use Magento\Framework\HTTP\Client\Curl;

class WeaverClient
{
    protected ChatbotHelper $helper;
    protected Curl $curlClient;

    public function __construct(
        ChatbotHelper $helper,
        Curl $curlClient
    ) {
        $this->helper = $helper;
        $this->curlClient = $curlClient;
    }

    /**
     * Mint a new Session PAT from Weaver Gateway
     * POST /v1/de/sessions
     *
     * @param string $sessionId Magento customer session ID
     * @param string $conversationId Weaver conversation ID
     * @param string $externalUserId Customer ID
     * @return array|null Returns ['pat' => string, 'expiresAt' => string] or null on failure
     */
    public function mintSessionPat(string $sessionId, string $conversationId, string $externalUserId): ?array
    {
        $baseUrl = $this->helper->getWeaverBaseUrl();
        $apiKey  = $this->helper->getWeaverApiKey();

        if (empty($baseUrl)) {
            $this->helper->log('Weaver Base URL is not configured. Skipping PAT minting.');
            return null;
        }

        $endpoint = $baseUrl . '/v1/de/sessions';
        $payload = [
            'sessionId'      => $sessionId,
            'conversationId' => $conversationId,
            'externalUserId' => $externalUserId
        ];

        $this->helper->log('Minting PAT Request', [
            'endpoint'       => $endpoint,
            'sessionId'      => $sessionId,
            'conversationId' => $conversationId,
            'externalUserId' => $externalUserId
        ]);

        try {
            $response = $this->sendHttpRequest('POST', $endpoint, $payload, $apiKey);
            if ($response && isset($response['pat'])) {
                $this->helper->log('PAT Minted Successfully', [
                    'patPrefix' => substr($response['pat'], 0, 10) . '...',
                    'expiresAt' => $response['expiresAt'] ?? null
                ]);
                return $response;
            }
            $this->helper->log('Weaver returned non-pat response', ['response' => $response]);
        } catch (\Throwable $e) {
            $this->helper->log('Error calling Weaver mint session API: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Create a conversation on Weaver Platform
     * POST /v1/de/conversations
     *
     * @param string $externalUserId Customer ID
     * @return string|null Conversation ID (wi-...) or null on failure
     */
    public function createConversation(string $externalUserId): ?string
    {
        $baseUrl = $this->helper->getWeaverBaseUrl();
        $apiKey  = $this->helper->getWeaverApiKey();

        if (empty($baseUrl) || empty($apiKey)) {
            $this->helper->log('Weaver credentials not configured for createConversation');
            return null;
        }

        $endpoint = $baseUrl . '/v1/de/conversations';
        $payload = [
            'externalUserId' => $externalUserId
        ];

        try {
            $response = $this->sendHttpRequest('POST', $endpoint, $payload, $apiKey);
            if ($response && !empty($response['conversationId'])) {
                $this->helper->log('Weaver conversation created successfully: ' . $response['conversationId']);
                return (string)$response['conversationId'];
            }
        } catch (\Throwable $e) {
            $this->helper->log('Error creating Weaver conversation: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Get or create a conversation on Weaver, then mint the Session PAT
     *
     * @param string $sessionId Magento customer session ID
     * @param string|null $conversationId Weaver conversation ID (if any)
     * @param string $externalUserId Customer ID
     * @return array|null Returns ['pat' => string, 'expiresAt' => string, 'conversationId' => string]
     */
    public function getOrCreateSessionPat(string $sessionId, ?string $conversationId, string $externalUserId): ?array
    {
        // 1. If conversationId is missing, create a real conversation on Weaver
        if (empty($conversationId)) {
            $conversationId = $this->createConversation($externalUserId);
            if (empty($conversationId)) {
                return null;
            }
        }

        // 2. Try minting PAT
        $result = $this->mintSessionPat($sessionId, $conversationId, $externalUserId);

        // 3. If failed (e.g. conversation expired or not found), create a new conversation and retry
        if (!$result) {
            $this->helper->log('Minting failed with conversationId ' . $conversationId . ', creating fresh conversation on Weaver...');
            $newConvId = $this->createConversation($externalUserId);
            if ($newConvId) {
                $conversationId = $newConvId;
                $result = $this->mintSessionPat($sessionId, $conversationId, $externalUserId);
            }
        }

        if ($result && !empty($result['pat'])) {
            $result['conversationId'] = $conversationId;
            return $result;
        }

        return null;
    }

    /**
     * Revoke Session PAT from Weaver Gateway
     * DELETE /v1/de/sessions/{sessionId}?conversationId={conversationId}
     *
     * @param string $sessionId Magento customer session ID
     * @param string|null $conversationId Weaver conversation ID
     * @return bool
     */
    public function revokeSessionPat(string $sessionId, ?string $conversationId = null): bool
    {
        $baseUrl = $this->helper->getWeaverBaseUrl();
        $apiKey  = $this->helper->getWeaverApiKey();

        if (empty($baseUrl) || empty($sessionId)) {
            return false;
        }

        $endpoint = $baseUrl . '/v1/de/sessions/' . urlencode($sessionId);
        if ($conversationId) {
            $endpoint .= '?conversationId=' . urlencode($conversationId);
        }

        $this->helper->log('Revoking PAT Request', ['endpoint' => $endpoint]);

        try {
            $this->sendHttpRequest('DELETE', $endpoint, null, $apiKey);
            $this->helper->log('PAT Revoked Successfully for session: ' . $sessionId);
            return true;
        } catch (\Throwable $e) {
            $this->helper->log('Error revoking Weaver PAT: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Send HTTP request using curl
     */
    private function sendHttpRequest(string $method, string $url, ?array $payload, string $apiKey): ?array
    {
        $ch = curl_init();

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json'
        ];
        if (!empty($apiKey)) {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload ?: []));
        } elseif ($method === 'DELETE') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        }

        $rawResponse = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        if (PHP_VERSION_ID < 80500 && is_resource($ch)) {
            curl_close($ch);
        }

        if ($curlError) {
            throw new \RuntimeException('cURL error: ' . $curlError);
        }

        if ($httpCode >= 200 && $httpCode < 300) {
            if ($rawResponse) {
                return json_decode($rawResponse, true);
            }
            return [];
        }

        throw new \RuntimeException("HTTP error {$httpCode}: " . ($rawResponse ?: 'No response body'));
    }
}
