<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Ticket\Source;

use DatumBridge\Chatbot\Model\Ticket\Ticket;
use Magento\Framework\Data\OptionSourceInterface;

class ReturnReason implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        $options = [];
        foreach (Ticket::RETURN_REASONS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }
        return $options;
    }
}
