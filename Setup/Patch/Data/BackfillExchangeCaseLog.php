<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Setup\Patch\Data;

use DatumBridge\Chatbot\Model\CaseLog\CaseLogger;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Gives every size-exchange request created before the order case log existed
 * its "created" row (and a "status_changed" row for its current status), so
 * the log covers old requests too. Order comments already exist, so none are added.
 */
class BackfillExchangeCaseLog implements DataPatchInterface
{
    private ResourceConnection $resource;

    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    public function apply(): self
    {
        $connection = $this->resource->getConnection('sales');
        $requestTable = $this->resource->getTableName('datumbridge_exchange_request', 'sales');
        $logTable = $this->resource->getTableName(CaseLogger::TABLE, 'sales');

        $logged = $connection->fetchCol(
            $connection->select()->from($logTable, ['case_id'])->where('source = ?', CaseLogger::SOURCE_EXCHANGE_REQUEST)
        );
        $select = $connection->select()->from($requestTable);
        if ($logged) {
            $select->where('entity_id NOT IN (?)', $logged);
        }

        $timeColumns = [
            'reviewing'       => 'reviewing_at',
            'awaiting_pickup' => 'awaiting_at',
            'completed'       => 'completed_at',
            'rejected'        => 'rejected_at',
        ];
        foreach ($connection->fetchAll($select) as $row) {
            $base = [
                'order_id'           => (int)$row['order_id'],
                'order_increment_id' => (string)$row['order_increment_id'],
                'case_type'          => CaseLogger::TYPE_EXCHANGE,
                'source'             => CaseLogger::SOURCE_EXCHANGE_REQUEST,
                'case_id'            => (int)$row['entity_id'],
                'case_number'        => $row['request_number'],
                'order_item_id'      => $row['order_item_id'] ? (int)$row['order_item_id'] : null,
            ];
            $connection->insert($logTable, $base + [
                'action'     => CaseLogger::ACTION_CREATED,
                'to_status'  => 'created',
                'actor_type' => CaseLogger::ACTOR_CUSTOMER_AI,
                'message'    => sprintf(
                    'Yêu cầu đổi size #%s: %s, size %s → %s (bổ sung log)',
                    $row['request_number'],
                    $row['product_name'],
                    $row['size_from'],
                    $row['size_to']
                ),
                'payload'    => json_encode([
                    'product_name' => $row['product_name'],
                    'color'        => $row['color'],
                    'sku_from'     => $row['sku_from'],
                    'size_from'    => $row['size_from'],
                    'sku_to'       => $row['sku_to'],
                    'size_to'      => $row['size_to'],
                    'method'       => $row['method'],
                    'note'         => $row['note'],
                    'backfilled'   => true,
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $row['created_at'],
            ]);

            $status = (string)$row['status'];
            if (isset($timeColumns[$status])) {
                $connection->insert($logTable, $base + [
                    'action'      => CaseLogger::ACTION_STATUS_CHANGED,
                    'from_status' => null,
                    'to_status'   => $status,
                    'actor_type'  => CaseLogger::ACTOR_ADMIN,
                    'message'     => 'Trạng thái hiện tại khi bổ sung log: ' . $status,
                    'created_at'  => $row[$timeColumns[$status]] ?: $row['updated_at'],
                ]);
            }
        }
        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
