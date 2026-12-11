<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\CaseLog;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use Magento\Backend\Model\Auth\Session as AdminSession;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;

/**
 * Single place that records what happened to an order's size exchanges,
 * returns and shopper changes: one row in datumbridge_order_case_log (the
 * structured, append-only record) plus the usual comment in the order history
 * so staff see it on the order page.
 *
 * Logging never breaks the action it records: failures are written to the
 * module debug log instead of being thrown.
 */
class CaseLogger
{
    public const TABLE = 'datumbridge_order_case_log';

    public const TYPE_EXCHANGE     = 'exchange';
    public const TYPE_RETURN       = 'return';
    public const TYPE_CANCEL       = 'cancel';
    public const TYPE_COMPLAINT    = 'complaint';
    public const TYPE_ORDER_UPDATE = 'order_update';

    /** What case_id points to. */
    public const SOURCE_EXCHANGE_REQUEST = 'exchange_request';
    public const SOURCE_TICKET           = 'ticket';

    public const ACTION_CREATED         = 'created';
    public const ACTION_STATUS_CHANGED  = 'status_changed';
    public const ACTION_ADDRESS_CHANGED = 'address_changed';
    public const ACTION_NOTE_ADDED      = 'note_added';

    public const ACTOR_CUSTOMER_AI = 'customer_ai';
    public const ACTOR_ADMIN       = 'admin';
    public const ACTOR_SYSTEM      = 'system';

    private ResourceConnection $resource;
    private Json $json;
    private OrderRepositoryInterface $orderRepository;
    private OrderStatusHistoryRepositoryInterface $historyRepository;
    private AdminSession $adminSession;
    private ChatbotHelper $helper;

    public function __construct(
        ResourceConnection $resource,
        Json $json,
        OrderRepositoryInterface $orderRepository,
        OrderStatusHistoryRepositoryInterface $historyRepository,
        AdminSession $adminSession,
        ChatbotHelper $helper
    ) {
        $this->resource = $resource;
        $this->json = $json;
        $this->orderRepository = $orderRepository;
        $this->historyRepository = $historyRepository;
        $this->adminSession = $adminSession;
        $this->helper = $helper;
    }

    /**
     * Something the shopper did through the AI assistant.
     *
     * @param array<string, mixed> $fields see record()
     */
    public function logCustomer(Order $order, string $caseType, string $action, array $fields = []): void
    {
        $this->record($order, $caseType, $action, ['actor_type' => self::ACTOR_CUSTOMER_AI] + $fields);
    }

    /**
     * Something a staff member did in the admin. The admin user is taken from
     * the current admin session.
     *
     * @param array<string, mixed> $fields see record()
     */
    public function logAdmin(int $orderId, string $caseType, string $action, array $fields = []): void
    {
        $user = $this->adminSession->getUser();
        $fields += [
            'actor_type' => self::ACTOR_ADMIN,
            'actor_id'   => $user ? (int)$user->getId() : null,
            'actor_name' => $user ? (string)$user->getUserName() : null,
        ];
        try {
            $order = $this->orderRepository->get($orderId);
        } catch (\Throwable $e) {
            $this->helper->log('CaseLogger: order ' . $orderId . ' not found: ' . $e->getMessage());
            return;
        }
        $this->record($order, $caseType, $action, $fields);
    }

    /**
     * @param array<string, mixed> $fields
     *        source (exchange_request|ticket), case_id, case_number, order_item_id, from_status, to_status,
     *        actor_type, actor_id, actor_name, message, payload (array),
     *        order_comment (string|null: comment for the order history, default = message),
     *        visible_on_front (bool: show the order comment to the customer, default false)
     */
    public function record(Order $order, string $caseType, string $action, array $fields = []): void
    {
        $message = isset($fields['message']) ? (string)$fields['message'] : null;
        try {
            $this->resource->getConnection('sales')->insert(
                $this->resource->getTableName(self::TABLE, 'sales'),
                [
                    'order_id'           => (int)$order->getId(),
                    'order_increment_id' => (string)$order->getIncrementId(),
                    'case_type'          => $caseType,
                    'source'             => $fields['source'] ?? null,
                    'case_id'            => $fields['case_id'] ?? null,
                    'case_number'        => $fields['case_number'] ?? null,
                    'order_item_id'      => $fields['order_item_id'] ?? null,
                    'action'             => $action,
                    'from_status'        => $fields['from_status'] ?? null,
                    'to_status'          => $fields['to_status'] ?? null,
                    'actor_type'         => $fields['actor_type'] ?? self::ACTOR_SYSTEM,
                    'actor_id'           => $fields['actor_id'] ?? null,
                    'actor_name'         => $fields['actor_name'] ?? null,
                    'message'            => $message,
                    'payload'            => isset($fields['payload']) ? $this->json->serialize($fields['payload']) : null,
                ]
            );
        } catch (\Throwable $e) {
            $this->helper->log('CaseLogger: could not write log row: ' . $e->getMessage());
        }

        $comment = array_key_exists('order_comment', $fields) ? $fields['order_comment'] : $message;
        if ($comment === null || $comment === '') {
            return;
        }
        try {
            $history = $order->addCommentToStatusHistory((string)$comment, false, !empty($fields['visible_on_front']));
            $history->setIsCustomerNotified(false);
            $this->historyRepository->save($history);
        } catch (\Throwable $e) {
            $this->helper->log('CaseLogger: could not add order comment: ' . $e->getMessage());
        }
    }
}
