<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Ticket;

use DatumBridge\Chatbot\Model\TokenSigner;

/**
 * Lets the chatbox upload photos for ONE ticket straight to Magento, without
 * any other access. Handed to the chatbox inside the ticket card.
 */
class UploadToken
{
    private const PREFIX = 'dbu1.';
    private const PURPOSE = 'datumbridge-ticket-upload';

    private TokenSigner $signer;

    public function __construct(TokenSigner $signer)
    {
        $this->signer = $signer;
    }

    /**
     * @return array{token: string, expires_at: int}
     */
    public function issue(int $ticketId, int $ttl): array
    {
        $expiresAt = time() + max(300, $ttl);
        return [
            'token'      => $this->signer->sign(self::PREFIX, self::PURPOSE, ['t' => $ticketId, 'e' => $expiresAt]),
            'expires_at' => $expiresAt,
        ];
    }

    public function ticketId(string $token): ?int
    {
        $claims = $this->signer->verify(self::PREFIX, self::PURPOSE, $token);
        return $claims && !empty($claims['t']) ? (int)$claims['t'] : null;
    }
}
