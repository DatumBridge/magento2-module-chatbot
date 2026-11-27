<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model;

/**
 * Short-lived proof that a shopper verified ownership of one order.
 *
 * Issued by a successful lookup (order number + email/phone) or by a logged-in
 * customer opening one of their orders. Follow-up actions such as changing the
 * delivery address take this token instead of an order ID, so the assistant
 * can never act on an order the shopper did not verify.
 */
class OrderAccessToken
{
    private const PREFIX = 'dbo1.';
    private const PURPOSE = 'datumbridge-order-access';

    private TokenSigner $signer;

    public function __construct(TokenSigner $signer)
    {
        $this->signer = $signer;
    }

    /**
     * @return array{token: string, expires_at: int}
     */
    public function issue(int $orderId, int $storeId, int $ttl): array
    {
        $expiresAt = time() + max(60, $ttl);
        return [
            'token'      => $this->signer->sign(self::PREFIX, self::PURPOSE, ['o' => $orderId, 's' => $storeId, 'e' => $expiresAt]),
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @return array{order_id: int, store_id: int, expires_at: int}|null null when forged, malformed or expired
     */
    public function verify(string $token): ?array
    {
        $claims = $this->signer->verify(self::PREFIX, self::PURPOSE, $token);
        if ($claims === null || empty($claims['o'])) {
            return null;
        }
        return [
            'order_id'   => (int)$claims['o'],
            'store_id'   => (int)($claims['s'] ?? 0),
            'expires_at' => (int)$claims['e'],
        ];
    }
}
