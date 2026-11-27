<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model;

use Magento\Framework\App\CacheInterface;

/**
 * Fixed-window counters kept in the Magento cache.
 *
 * Requests reach the store through the MCP server, so the client IP is the
 * MCP server's, not the shopper's. Limits that stop guessing are therefore
 * keyed by what is being guessed (the order number, the email/phone), and the
 * per-IP limit is only a coarse ceiling.
 */
class RateLimiter
{
    private const CACHE_PREFIX = 'datumbridge_rl_';
    private const CACHE_TAG = 'DATUMBRIDGE_RATE_LIMIT';

    private CacheInterface $cache;

    public function __construct(CacheInterface $cache)
    {
        $this->cache = $cache;
    }

    public function isBlocked(string $bucket, string $subject, int $limit): bool
    {
        return $this->count($bucket, $subject) >= $limit;
    }

    public function hit(string $bucket, string $subject, int $windowSeconds): int
    {
        $key = $this->key($bucket, $subject);
        $raw = $this->cache->load($key);
        $data = $raw ? json_decode($raw, true) : null;
        $now = time();
        if (!is_array($data) || ($data['until'] ?? 0) <= $now) {
            $data = ['n' => 0, 'until' => $now + $windowSeconds];
        }
        $data['n']++;
        $this->cache->save(json_encode($data), $key, [self::CACHE_TAG], max(1, $data['until'] - $now));
        return (int)$data['n'];
    }

    public function reset(string $bucket, string $subject): void
    {
        $this->cache->remove($this->key($bucket, $subject));
    }

    private function count(string $bucket, string $subject): int
    {
        $raw = $this->cache->load($this->key($bucket, $subject));
        $data = $raw ? json_decode($raw, true) : null;
        if (!is_array($data) || ($data['until'] ?? 0) <= time()) {
            return 0;
        }
        return (int)$data['n'];
    }

    private function key(string $bucket, string $subject): string
    {
        return self::CACHE_PREFIX . $bucket . '_' . hash('sha256', mb_strtolower($subject));
    }
}
