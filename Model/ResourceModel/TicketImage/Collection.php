<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\ResourceModel\TicketImage;

use DatumBridge\Chatbot\Model\ResourceModel\TicketImage as Resource;
use DatumBridge\Chatbot\Model\Ticket\TicketImage as Model;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;

class Collection extends AbstractCollection
{
    protected $_idFieldName = 'entity_id';

    protected function _construct()
    {
        $this->_init(Model::class, Resource::class);
    }
}
