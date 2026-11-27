<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\ResourceModel\ExchangeRequest;

use DatumBridge\Chatbot\Model\Exchange\Request;
use DatumBridge\Chatbot\Model\ResourceModel\ExchangeRequest as ExchangeRequestResource;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;

class Collection extends AbstractCollection
{
    protected $_idFieldName = 'entity_id';

    protected function _construct()
    {
        $this->_init(Request::class, ExchangeRequestResource::class);
    }
}
