<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Exchange\Source;

use DatumBridge\Chatbot\Model\Exchange\Request;
use Magento\Framework\Data\OptionSourceInterface;

class Method implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        $options = [];
        foreach (Request::METHOD_LABELS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }
        return $options;
    }
}
