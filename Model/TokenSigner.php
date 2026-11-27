<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Config\ConfigOptionsListConstants;

/**
 * Stateless signed tokens: PREFIX . base64url(json claims) . "." . base64url(hmac_sha256).
 * Signed with the Magento crypt key, so only this store can mint or check them.
 * Every token carries an expiry claim `e` (unix seconds).
 */
class TokenSigner
{
    private DeploymentConfig $deploymentConfig;

    public function __construct(DeploymentConfig $deploymentConfig)
    {
        $this->deploymentConfig = $deploymentConfig;
    }

    public function sign(string $prefix, string $purpose, array $claims): string
    {
        $payload = $this->b64((string)json_encode($claims));
        return $prefix . $payload . '.' . $this->mac($purpose, $payload);
    }

    /**
     * @return array<string, mixed>|null claims, or null when forged, malformed or expired
     */
    public function verify(string $prefix, string $purpose, string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || strpos($token, $prefix) !== 0) {
            return null;
        }
        $parts = explode('.', substr($token, strlen($prefix)));
        if (count($parts) !== 2 || !hash_equals($this->mac($purpose, $parts[0]), $parts[1])) {
            return null;
        }
        $claims = json_decode((string)base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        if (!is_array($claims) || empty($claims['e']) || (int)$claims['e'] < time()) {
            return null;
        }
        return $claims;
    }

    private function mac(string $purpose, string $payload): string
    {
        return $this->b64(hash_hmac('sha256', $purpose . '|' . $payload, $this->secret(), true));
    }

    private function secret(): string
    {
        // crypt/key may hold several keys (one per line) after key rotation; sign with the newest.
        $keys = preg_split('/\s+/', trim((string)$this->deploymentConfig->get(ConfigOptionsListConstants::CONFIG_PATH_CRYPT_KEY)));
        $key = (string)end($keys);
        if ($key === '') {
            throw new \RuntimeException('Magento crypt key is not configured');
        }
        return $key;
    }

    private function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
