<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Ticket;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Model\OrderLookup;
use DatumBridge\Chatbot\Model\RateLimiter;
use DatumBridge\Chatbot\Model\ResourceModel\Ticket as TicketResource;
use DatumBridge\Chatbot\Model\ResourceModel\Ticket\CollectionFactory as TicketCollectionFactory;
use DatumBridge\Chatbot\Model\ResourceModel\TicketImage as TicketImageResource;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Complaints for a verified order: categories, creating the ticket, its
 * status, and photos uploaded by the chatbox with a per-ticket upload token.
 * Photos live in var/datumbridge/tickets/<ticket id>/ (not web-accessible);
 * staff open them from the admin ticket grid.
 */
class TicketService
{
    public const STORAGE_DIR = 'datumbridge/tickets';

    private const MAX_FILE_BYTES = 5 * 1024 * 1024;
    private const ALLOWED_MIME = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    private const CREATE_LIMIT = 5;
    private const CREATE_WINDOW = 86400;
    private const DESCRIPTION_MAX = 2000;

    private OrderLookup $orderLookup;
    private ChatbotHelper $helper;
    private TicketFactory $ticketFactory;
    private TicketResource $ticketResource;
    private TicketCollectionFactory $ticketCollectionFactory;
    private TicketImageFactory $imageFactory;
    private TicketImageResource $imageResource;
    private TicketFormatter $formatter;
    private UploadToken $uploadToken;
    private OrderStatusHistoryRepositoryInterface $historyRepository;
    private StoreManagerInterface $storeManager;
    private Filesystem $filesystem;
    private RateLimiter $rateLimiter;

    public function __construct(
        OrderLookup $orderLookup,
        ChatbotHelper $helper,
        TicketFactory $ticketFactory,
        TicketResource $ticketResource,
        TicketCollectionFactory $ticketCollectionFactory,
        TicketImageFactory $imageFactory,
        TicketImageResource $imageResource,
        TicketFormatter $formatter,
        UploadToken $uploadToken,
        OrderStatusHistoryRepositoryInterface $historyRepository,
        StoreManagerInterface $storeManager,
        Filesystem $filesystem,
        RateLimiter $rateLimiter
    ) {
        $this->orderLookup = $orderLookup;
        $this->helper = $helper;
        $this->ticketFactory = $ticketFactory;
        $this->ticketResource = $ticketResource;
        $this->ticketCollectionFactory = $ticketCollectionFactory;
        $this->imageFactory = $imageFactory;
        $this->imageResource = $imageResource;
        $this->formatter = $formatter;
        $this->uploadToken = $uploadToken;
        $this->historyRepository = $historyRepository;
        $this->storeManager = $storeManager;
        $this->filesystem = $filesystem;
        $this->rateLimiter = $rateLimiter;
    }

    /**
     * Categories and order lines the shopper can complain about.
     *
     * @return array<string, mixed>
     */
    public function options(string $token): array
    {
        $order = $this->orderLookup->loadByToken($token);
        if ($order === null) {
            return $this->orderLookup->tokenError();
        }
        $info = $this->orderLookup->describe($order);

        $categories = [];
        foreach (Ticket::CATEGORIES as $value => [$label, $needsItem]) {
            $categories[] = ['value' => $value, 'label' => $label, 'needs_item' => $needsItem];
        }
        $items = [];
        foreach ((array)$info['items'] as $item) {
            $items[] = [
                'item_id'   => $item['item_id'],
                'name'      => $item['name'],
                'sku'       => $item['sku'],
                'size'      => $item['size'],
                'color'     => $item['color'],
                'image_url' => $item['image_url'],
            ];
        }
        return [
            'success'      => true,
            'order_number' => (string)$order->getIncrementId(),
            'categories'   => $categories,
            'items'        => $items,
            'tickets'      => $this->tickets((int)$order->getId()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(string $token, string $category, string $itemRef, string $description): array
    {
        $order = $this->orderLookup->loadByToken($token);
        if ($order === null) {
            return $this->orderLookup->tokenError();
        }
        if (!isset(Ticket::CATEGORIES[$category])) {
            return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Vui lòng chọn loại khiếu nại.');
        }
        $description = mb_substr(trim(strip_tags($description)), 0, self::DESCRIPTION_MAX);
        if (mb_strlen($description) < 5) {
            return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Vui lòng mô tả ngắn gọn vấn đề bạn gặp phải.');
        }

        // Attach a product only when the category is about one, or the shopper named it.
        $item = (Ticket::CATEGORIES[$category][1] || trim($itemRef) !== '') ? $this->resolveItem($order, $itemRef) : null;
        if (Ticket::CATEGORIES[$category][1] && $item === null) {
            return $this->orderLookup->error(
                OrderLookup::ERR_INVALID_INPUT,
                count($order->getAllVisibleItems()) > 1
                    ? 'Vui lòng cho biết sản phẩm nào trong đơn gặp vấn đề.'
                    : 'Không tìm thấy sản phẩm này trong đơn hàng.'
            );
        }

        $orderKey = 'order-' . $order->getId();
        if ($this->rateLimiter->isBlocked('ticket_create', $orderKey, self::CREATE_LIMIT)) {
            return $this->orderLookup->error(OrderLookup::ERR_RATE_LIMITED, 'Đơn hàng đã có nhiều yêu cầu hỗ trợ trong hôm nay. Vui lòng chờ CSKH phản hồi.');
        }
        $this->rateLimiter->hit('ticket_create', $orderKey, self::CREATE_WINDOW);

        $children = $item ? (array)$item->getChildrenItems() : [];
        /** @var Ticket $ticket */
        $ticket = $this->ticketFactory->create();
        $ticket->addData([
            'order_id'           => (int)$order->getId(),
            'order_increment_id' => (string)$order->getIncrementId(),
            'store_id'           => (int)$order->getStoreId(),
            'order_item_id'      => $item ? (int)$item->getId() : null,
            'product_name'       => $item ? (string)$item->getName() : null,
            'sku'                => $item ? (string)($children ? reset($children)->getSku() : $item->getSku()) : null,
            'category'           => $category,
            'description'        => $description,
            'status'             => Ticket::STATUS_RECEIVED,
        ]);
        $this->ticketResource->save($ticket);
        $ticket->setData('ticket_number', 'TK' . str_pad((string)$ticket->getId(), 6, '0', STR_PAD_LEFT));
        $this->ticketResource->save($ticket);
        $this->ticketResource->load($ticket, $ticket->getId());

        $history = $order->addCommentToStatusHistory(sprintf(
            '[AI CSKH] Khiếu nại #%s (%s)%s: %s',
            $ticket->getData('ticket_number'),
            Ticket::categoryLabel($category),
            $item ? ' – ' . $item->getName() : '',
            $description
        ), false, false);
        $history->setIsCustomerNotified(false);
        $this->historyRepository->save($history);

        return [
            'success' => true,
            'message' => sprintf('Đã tiếp nhận khiếu nại #%s.', $ticket->getData('ticket_number')),
            'ticket'  => $this->formatter->format($ticket),
            'upload'  => $this->uploadInfo($ticket),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $token): array
    {
        $order = $this->orderLookup->loadByToken($token);
        if ($order === null) {
            return $this->orderLookup->tokenError();
        }
        return [
            'success'      => true,
            'order_number' => (string)$order->getIncrementId(),
            'tickets'      => $this->tickets((int)$order->getId()),
        ];
    }

    /**
     * Store photos sent by the chatbox for the ticket named in the upload token.
     *
     * @param array<int, array{name?: string, type?: string, tmp_name?: string, error?: int, size?: int}> $files
     * @return array<string, mixed>
     */
    public function upload(string $uploadToken, array $files): array
    {
        $ticketId = $this->uploadToken->ticketId($uploadToken);
        /** @var Ticket $ticket */
        $ticket = $this->ticketFactory->create();
        if ($ticketId !== null) {
            $this->ticketResource->load($ticket, $ticketId);
        }
        if (!$ticket->getId()) {
            return $this->orderLookup->error(OrderLookup::ERR_TOKEN_INVALID, 'Phiên tải ảnh đã hết hạn. Vui lòng yêu cầu trợ lý mở lại khiếu nại.');
        }
        if (!$files) {
            return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Vui lòng chọn ảnh để tải lên.');
        }

        $remaining = Ticket::MAX_IMAGES - (int)$ticket->getData('image_count');
        if ($remaining <= 0) {
            return $this->orderLookup->error(OrderLookup::ERR_NOT_ALLOWED, sprintf('Mỗi khiếu nại chỉ nhận tối đa %d ảnh.', Ticket::MAX_IMAGES));
        }

        $varDir = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        $folder = self::STORAGE_DIR . '/' . (int)$ticket->getId();
        $varDir->create($folder);

        $saved = [];
        $rejected = [];
        foreach ($files as $file) {
            $name = mb_substr(basename((string)($file['name'] ?? 'image')), 0, 200);
            if (count($saved) >= $remaining) {
                $rejected[] = ['name' => $name, 'reason' => sprintf('Đã đủ %d ảnh.', Ticket::MAX_IMAGES)];
                continue;
            }
            $tmp = (string)($file['tmp_name'] ?? '');
            if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
                $rejected[] = ['name' => $name, 'reason' => 'Tải ảnh không thành công.'];
                continue;
            }
            $size = (int)filesize($tmp);
            if ($size <= 0 || $size > self::MAX_FILE_BYTES) {
                $rejected[] = ['name' => $name, 'reason' => 'Ảnh vượt quá 5MB.'];
                continue;
            }
            // Trust the bytes, not the browser's type or the file name.
            $mime = (string)(new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
            if (!isset(self::ALLOWED_MIME[$mime]) || @getimagesize($tmp) === false) {
                $rejected[] = ['name' => $name, 'reason' => 'Chỉ nhận ảnh JPG, PNG hoặc WEBP.'];
                continue;
            }

            $relative = $folder . '/' . bin2hex(random_bytes(12)) . '.' . self::ALLOWED_MIME[$mime];
            if (!move_uploaded_file($tmp, $varDir->getAbsolutePath($relative))) {
                $rejected[] = ['name' => $name, 'reason' => 'Không lưu được ảnh.'];
                continue;
            }

            $image = $this->imageFactory->create();
            $image->addData([
                'ticket_id'     => (int)$ticket->getId(),
                'file'          => substr($relative, strlen(self::STORAGE_DIR) + 1),
                'original_name' => $name,
                'mime_type'     => $mime,
                'size'          => $size,
            ]);
            $this->imageResource->save($image);
            $saved[] = ['id' => (int)$image->getId(), 'name' => $name, 'size' => $size];
        }

        if ($saved) {
            $ticket->setData('image_count', (int)$ticket->getData('image_count') + count($saved));
            $this->ticketResource->save($ticket);
        }

        return [
            'success'       => (bool)$saved,
            'error_code'    => $saved ? null : OrderLookup::ERR_INVALID_INPUT,
            'message'       => $saved
                ? sprintf('Đã nhận %d ảnh cho khiếu nại #%s.', count($saved), $ticket->getData('ticket_number'))
                : ($rejected[0]['reason'] ?? 'Không nhận được ảnh nào.'),
            'ticket_number' => (string)$ticket->getData('ticket_number'),
            'saved'         => $saved,
            'rejected'      => $rejected,
            'image_count'   => (int)$ticket->getData('image_count'),
            'remaining'     => Ticket::MAX_IMAGES - (int)$ticket->getData('image_count'),
        ];
    }

    /**
     * Upload endpoint + token the chatbox uses to send photos for this ticket.
     *
     * @return array{url: string, token: string, expires_at: string, max_files: int, remaining: int, max_file_mb: int}
     */
    private function uploadInfo(Ticket $ticket): array
    {
        $storeId = (int)$ticket->getData('store_id');
        $issued = $this->uploadToken->issue((int)$ticket->getId(), $this->helper->getOrderTokenTtl($storeId));
        $base = rtrim((string)$this->storeManager->getStore($storeId)->getBaseUrl(UrlInterface::URL_TYPE_LINK, true), '/');
        return [
            'url'         => $base . '/weaver/ticket/upload',
            'token'       => $issued['token'],
            'expires_at'  => gmdate('c', $issued['expires_at']),
            'max_files'   => Ticket::MAX_IMAGES,
            'remaining'   => Ticket::MAX_IMAGES - (int)$ticket->getData('image_count'),
            'max_file_mb' => (int)(self::MAX_FILE_BYTES / 1024 / 1024),
        ];
    }

    private function tickets(int $orderId): array
    {
        $list = [];
        $collection = $this->ticketCollectionFactory->create()
            ->addFieldToFilter('order_id', $orderId)
            ->setOrder('entity_id', 'DESC');
        foreach ($collection as $ticket) {
            $list[] = $this->formatter->format($ticket);
        }
        return $list;
    }

    private function resolveItem(Order $order, string $itemRef): ?Order\Item
    {
        $items = array_values($order->getAllVisibleItems());
        $ref = mb_strtolower(trim($itemRef));
        if ($ref === '') {
            return count($items) === 1 ? $items[0] : null;
        }
        foreach ($items as $item) {
            $skus = [mb_strtolower((string)$item->getSku())];
            foreach ((array)$item->getChildrenItems() as $child) {
                $skus[] = mb_strtolower((string)$child->getSku());
            }
            if ((string)$item->getId() === $ref || in_array($ref, $skus, true)
                || mb_strpos(mb_strtolower((string)$item->getName()), $ref) !== false
            ) {
                return $item;
            }
        }
        return null;
    }
}
