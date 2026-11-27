<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

class ExchangeRequest extends AbstractDb
{
    protected $connectionName = 'sales';

    protected function _construct()
    {
        $this->_init('datumbridge_exchange_request', 'entity_id');
    }
}
