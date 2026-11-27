<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Ticket\Source;

use DatumBridge\Chatbot\Model\Ticket\Ticket;
use Magento\Framework\Data\OptionSourceInterface;

class Category implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        $options = [];
        foreach (Ticket::CATEGORIES as $value => $def) {
            $options[] = ['value' => $value, 'label' => $def[0]];
        }
        return $options;
    }
}
