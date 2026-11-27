<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model;

use Magento\Framework\App\CacheInterface;

/**
 * Proof that the chat belongs to a logged-in customer ("vé khách hàng").
 *
 * Minted at login next to the Weaver Session PAT and stored in the
 * `weaver_customer_token` cookie. The chatbox forwards it, cms-backend adds it
 * to the conversation context, and the assistant passes it to the
 * my-orders tools. Logout revokes it before it expires.
 */
class CustomerAccessToken
{
    public const COOKIE_NAME = 'weaver_customer_token';

    private const PREFIX = 'dbc1.';
    private const PURPOSE = 'datumbridge-customer-access';
    private const REVOKED_PREFIX = 'datumbridge_ctok_revoked_';
    private const CACHE_TAG = 'DATUMBRIDGE_RATE_LIMIT';

    private TokenSigner $signer;
    private CacheInterface $cache;

    public function __construct(TokenSigner $signer, CacheInterface $cache)
    {
        $this->signer = $signer;
        $this->cache = $cache;
    }

    /**
     * @return array{token: string, expires_at: int}
     */
    public function issue(int $customerId, int $websiteId, int $ttl): array
    {
        $expiresAt = time() + max(300, $ttl);
        return [
            'token'      => $this->signer->sign(self::PREFIX, self::PURPOSE, [
                'c' => $customerId,
                'w' => $websiteId,
                'e' => $expiresAt,
                'n' => bin2hex(random_bytes(6)),
            ]),
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @return array{customer_id: int, website_id: int, expires_at: int}|null
     */
    public function verify(string $token): ?array
    {
        $claims = $this->signer->verify(self::PREFIX, self::PURPOSE, $token);
        if ($claims === null || empty($claims['c']) || $this->cache->load($this->revokedKey($token))) {
            return null;
        }
        return [
            'customer_id' => (int)$claims['c'],
            'website_id'  => (int)($claims['w'] ?? 0),
            'expires_at'  => (int)$claims['e'],
        ];
    }

    public function revoke(string $token): void
    {
        $claims = $this->signer->verify(self::PREFIX, self::PURPOSE, $token);
        if ($claims === null) {
            return;
        }
        $ttl = max(1, (int)$claims['e'] - time());
        $this->cache->save('1', $this->revokedKey($token), [self::CACHE_TAG], $ttl);
    }

    private function revokedKey(string $token): string
    {
        return self::REVOKED_PREFIX . hash('sha256', trim($token));
    }
}
