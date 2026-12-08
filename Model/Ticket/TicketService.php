<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Model\Ticket;

use DatumBridge\Chatbot\Helper\Data as ChatbotHelper;
use DatumBridge\Chatbot\Model\CaseLog\CaseLogger;
use DatumBridge\Chatbot\Model\OrderLookup;
use DatumBridge\Chatbot\Model\RateLimiter;
use DatumBridge\Chatbot\Model\ResourceModel\Ticket as TicketResource;
use DatumBridge\Chatbot\Model\ResourceModel\Ticket\CollectionFactory as TicketCollectionFactory;
use DatumBridge\Chatbot\Model\ResourceModel\TicketImage as TicketImageResource;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Support tickets for a verified order: complaints, and the requests staff
 * handle by hand - returns and exchanges after delivery (one product line and
 * a quantity each; a return needs product photos) and cancel requests (only
 * before the order is shipped). Also the ticket status, and photos uploaded by
 * the chatbox with a per-ticket upload token. Every ticket is written to the
 * order case log.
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
    private CaseLogger $caseLogger;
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
        CaseLogger $caseLogger,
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
        $this->caseLogger = $caseLogger;
        $this->storeManager = $storeManager;
        $this->filesystem = $filesystem;
        $this->rateLimiter = $rateLimiter;
    }

    /**
     * Categories (with whether each one is open for this order right now), the
     * sample return reasons, and the order lines with the quantity that can
     * still be returned or exchanged.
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
        $returnable = $this->returnableQtys($order);

        $categories = [];
        foreach (Ticket::CATEGORIES as $value => [$label, $needsItem]) {
            $blocked = $this->categoryBlockReason($order, $info, $value, $returnable);
            $isItemRequest = in_array($value, Ticket::ITEM_REQUEST_CATEGORIES, true);
            $categories[] = [
                'value'              => $value,
                'label'              => $label,
                'needs_item'         => $needsItem,
                'available'          => $blocked === null,
                'unavailable_reason' => $blocked,
                'needs_qty'          => $isItemRequest,
                'needs_reason'       => $value === Ticket::CATEGORY_RETURN,
                'needs_size'         => $value === Ticket::CATEGORY_EXCHANGE,
                'photos_required'    => $value === Ticket::CATEGORY_RETURN,
            ];
        }
        $reasons = [];
        foreach (Ticket::RETURN_REASONS as $value => $label) {
            $reasons[] = ['value' => $value, 'label' => $label];
        }
        $items = [];
        foreach ((array)$info['items'] as $item) {
            $items[] = [
                'item_id'        => $item['item_id'],
                'name'           => $item['name'],
                'sku'            => $item['sku'],
                'size'           => $item['size'],
                'color'          => $item['color'],
                'image_url'      => $item['image_url'],
                'qty_ordered'    => $this->qty((float)$item['qty']),
                'returnable_qty' => $this->qty($returnable[(int)$item['item_id']] ?? 0.0),
            ];
        }
        return [
            'success'        => true,
            'order_number'   => (string)$order->getIncrementId(),
            'categories'     => $categories,
            'return_reasons' => $reasons,
            'items'          => $items,
            'tickets'        => $this->tickets((int)$order->getId()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(
        string $token,
        string $category,
        string $itemRef,
        string $description,
        $qty = null,
        string $reason = '',
        string $newSize = ''
    ): array {
        $order = $this->orderLookup->loadByToken($token);
        if ($order === null) {
            return $this->orderLookup->tokenError();
        }
        if (!isset(Ticket::CATEGORIES[$category])) {
            return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Vui lòng chọn loại yêu cầu.');
        }
        $isItemRequest = in_array($category, Ticket::ITEM_REQUEST_CATEGORIES, true);
        $description = mb_substr(trim(strip_tags($description)), 0, self::DESCRIPTION_MAX);
        if (!$isItemRequest && $category !== Ticket::CATEGORY_CANCEL && mb_strlen($description) < 5) {
            return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Vui lòng mô tả ngắn gọn vấn đề bạn gặp phải.');
        }

        $info = $this->orderLookup->describe($order);
        $returnable = $isItemRequest ? $this->returnableQtys($order) : [];
        $blocked = $this->categoryBlockReason($order, $info, $category, $returnable);
        if ($blocked !== null) {
            return $this->orderLookup->error(OrderLookup::ERR_NOT_ALLOWED, $blocked);
        }

        // Attach a product only when the category is about one, or the shopper named it.
        $item = (Ticket::CATEGORIES[$category][1] || trim($itemRef) !== '') ? $this->resolveItem($order, $itemRef) : null;
        if (Ticket::CATEGORIES[$category][1] && $item === null) {
            return $this->orderLookup->error(
                OrderLookup::ERR_INVALID_INPUT,
                count($order->getAllVisibleItems()) > 1
                    ? 'Vui lòng cho biết sản phẩm nào trong đơn cần hỗ trợ.'
                    : 'Không tìm thấy sản phẩm này trong đơn hàng.'
            );
        }

        $data = ['qty' => null, 'reason' => null, 'size_to' => null];
        if ($isItemRequest) {
            $max = $returnable[(int)$item->getId()] ?? 0.0;
            $qty = ($qty === null || $qty === '') ? 1.0 : (float)$qty;
            if ($max < 1) {
                return $this->orderLookup->error(OrderLookup::ERR_NOT_ALLOWED, 'Sản phẩm này đã được yêu cầu hoàn trả/đổi hết số lượng.');
            }
            if ($qty < 1 || floor($qty) !== $qty || $qty > $max) {
                return $this->orderLookup->error(
                    OrderLookup::ERR_INVALID_INPUT,
                    sprintf('Số lượng phải từ 1 đến %s.', $this->qty($max))
                );
            }
            $reason = trim($reason);
            if ($reason !== '' && !isset(Ticket::RETURN_REASONS[$reason])) {
                return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Lý do không hợp lệ. Vui lòng chọn một lý do trong danh sách.');
            }
            if ($category === Ticket::CATEGORY_RETURN && $reason === '') {
                return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Vui lòng chọn lý do hoàn trả.');
            }
            $newSize = mb_substr(trim(strip_tags($newSize)), 0, 64);
            if ($category === Ticket::CATEGORY_EXCHANGE && $newSize === '') {
                return $this->orderLookup->error(OrderLookup::ERR_INVALID_INPUT, 'Vui lòng cho biết size bạn muốn đổi sang.');
            }
            $data = [
                'qty'     => $qty,
                'reason'  => $reason !== '' ? $reason : null,
                'size_to' => $category === Ticket::CATEGORY_EXCHANGE ? $newSize : null,
            ];
        }
        if ($description === '') {
            $description = $category === Ticket::CATEGORY_CANCEL
                ? 'Khách yêu cầu hủy đơn hàng.'
                : (string)Ticket::reasonLabel($data['reason'] ?? null);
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
        ] + $data);
        $this->ticketResource->save($ticket);
        $ticket->setData('ticket_number', 'TK' . str_pad((string)$ticket->getId(), 6, '0', STR_PAD_LEFT));
        $this->ticketResource->save($ticket);
        $this->ticketResource->load($ticket, $ticket->getId());

        $number = (string)$ticket->getData('ticket_number');
        $this->caseLogger->logCustomer($order, Ticket::caseType($category), CaseLogger::ACTION_CREATED, [
            'source'        => CaseLogger::SOURCE_TICKET,
            'case_id'       => (int)$ticket->getId(),
            'case_number'   => $number,
            'order_item_id' => $item ? (int)$item->getId() : null,
            'to_status'     => Ticket::STATUS_RECEIVED,
            'message'       => $this->createdComment($ticket, !empty($info['is_paid'])),
            'payload'       => [
                'category'    => $category,
                'product'     => $ticket->getData('product_name'),
                'sku'         => $ticket->getData('sku'),
                'qty'         => $data['qty'],
                'reason'      => $data['reason'],
                'size_to'     => $data['size_to'],
                'description' => $description,
                'is_paid'     => !empty($info['is_paid']),
            ],
        ]);

        $messages = [
            Ticket::CATEGORY_RETURN   => 'Đã tạo yêu cầu hoàn trả #%s. Vui lòng gửi ảnh sản phẩm để hoàn tất yêu cầu.',
            Ticket::CATEGORY_EXCHANGE => 'Đã tạo yêu cầu đổi hàng #%s. Nhân viên sẽ liên hệ để hướng dẫn đổi hàng.',
            Ticket::CATEGORY_CANCEL   => 'Đã gửi yêu cầu hủy đơn #%s. Nhân viên sẽ xác nhận việc hủy đơn với bạn.',
        ];
        return [
            'success'         => true,
            'message'         => sprintf($messages[$category] ?? 'Đã tiếp nhận khiếu nại #%s.', $number),
            'ticket'          => $this->formatter->format($ticket),
            'upload'          => $this->uploadInfo($ticket),
            'photos_required' => $ticket->needsPhotos(),
        ];
    }

    /**
     * Why this category cannot be opened for the order now, or null when it can.
     *
     * @param array<string, mixed> $info OrderLookup::describe()
     * @param array<int, float> $returnable
     */
    private function categoryBlockReason(Order $order, array $info, string $category, array $returnable): ?string
    {
        if (in_array($category, Ticket::ITEM_REQUEST_CATEGORIES, true)) {
            if (!empty($info['is_canceled'])) {
                return 'Đơn hàng đã hủy/đóng.';
            }
            if (empty($info['is_delivered'])) {
                return $category === Ticket::CATEGORY_RETURN
                    ? 'Chỉ có thể hoàn trả sau khi bạn đã nhận hàng.'
                    : 'Chỉ có thể đổi hàng sau khi bạn đã nhận hàng. Nếu đơn chưa đóng gói, bạn có thể đổi size trực tiếp.';
            }
            if (!array_filter($returnable, static fn ($q) => $q >= 1)) {
                return 'Các sản phẩm trong đơn đã được yêu cầu hoàn trả/đổi hết.';
            }
            return null;
        }
        if ($category === Ticket::CATEGORY_CANCEL) {
            if (empty($info['can_cancel'])) {
                return (string)($info['cancel_block_reason'] ?: 'Đơn hàng hiện không thể hủy.');
            }
            $open = $this->ticketCollectionFactory->create()
                ->addFieldToFilter('order_id', (int)$order->getId())
                ->addFieldToFilter('category', Ticket::CATEGORY_CANCEL)
                ->addFieldToFilter('status', ['neq' => Ticket::STATUS_RESOLVED])
                ->getFirstItem();
            if ($open->getId()) {
                return sprintf('Đơn hàng đã có yêu cầu hủy #%s đang được xử lý.', $open->getData('ticket_number'));
            }
        }
        return null;
    }

    /**
     * Quantity of each order line that can still be returned or exchanged:
     * ordered - refunded - already in return/exchange tickets.
     *
     * @return array<int, float> order item ID => quantity
     */
    private function returnableQtys(Order $order): array
    {
        $taken = [];
        $tickets = $this->ticketCollectionFactory->create()
            ->addFieldToFilter('order_id', (int)$order->getId())
            ->addFieldToFilter('category', ['in' => Ticket::ITEM_REQUEST_CATEGORIES]);
        foreach ($tickets as $ticket) {
            $id = (int)$ticket->getData('order_item_id');
            $taken[$id] = ($taken[$id] ?? 0.0) + (float)($ticket->getData('qty') ?: 1);
        }
        $qtys = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $id = (int)$item->getId();
            $qtys[$id] = max(0.0, (float)$item->getQtyOrdered() - (float)$item->getQtyRefunded() - ($taken[$id] ?? 0.0));
        }
        return $qtys;
    }

    private function createdComment(Ticket $ticket, bool $isPaid): string
    {
        $number = (string)$ticket->getData('ticket_number');
        $product = (string)$ticket->getData('product_name');
        $qty = $this->qty((float)$ticket->getData('qty'));
        $reason = Ticket::reasonLabel($ticket->getData('reason'));
        $description = (string)$ticket->getData('description');
        return trim($this->commentFor($ticket, $number, $product, $qty, $reason, $description, $isPaid));
    }

    private function commentFor(Ticket $ticket, string $number, string $product, $qty, ?string $reason, string $description, bool $isPaid): string
    {
        switch ($ticket->getData('category')) {
            case Ticket::CATEGORY_RETURN:
                return sprintf('[AI CSKH] Yêu cầu hoàn trả #%s: %s x%s. Lý do: %s. %s', $number, $product, $qty, $reason, $description);
            case Ticket::CATEGORY_EXCHANGE:
                return sprintf(
                    '[AI CSKH] Yêu cầu đổi hàng sau khi nhận #%s: %s x%s, đổi sang size %s.%s %s',
                    $number,
                    $product,
                    $qty,
                    $ticket->getData('size_to'),
                    $reason ? ' Lý do: ' . $reason . '.' : '',
                    $description
                );
            case Ticket::CATEGORY_CANCEL:
                return sprintf(
                    '[AI CSKH] Yêu cầu hủy đơn #%s%s: %s',
                    $number,
                    $isPaid ? ' (đơn đã thanh toán, cần hoàn tiền)' : '',
                    $description
                );
            default:
                return sprintf(
                    '[AI CSKH] Khiếu nại #%s (%s)%s: %s',
                    $number,
                    Ticket::categoryLabel((string)$ticket->getData('category')),
                    $product !== '' ? ' – ' . $product : '',
                    $description
                );
        }
    }

    /** 2.0 -> 2, 1.5 -> 1.5 */
    private function qty(float $qty)
    {
        return floor($qty) === $qty ? (int)$qty : $qty;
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
            'photos_required' => $ticket->needsPhotos(),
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
