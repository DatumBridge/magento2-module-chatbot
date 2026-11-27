<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Ticket;

use DatumBridge\Chatbot\Model\ResourceModel\TicketImage as TicketImageResource;
use Magento\Framework\Model\AbstractModel;

class TicketImage extends AbstractModel
{
    protected function _construct()
    {
        $this->_init(TicketImageResource::class);
    }
}
