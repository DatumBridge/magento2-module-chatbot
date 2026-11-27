<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Controller\Adminhtml\Ticket;

use DatumBridge\Chatbot\Model\ResourceModel\TicketImage as TicketImageResource;
use DatumBridge\Chatbot\Model\Ticket\TicketImageFactory;
use DatumBridge\Chatbot\Model\Ticket\TicketService;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Filesystem;

/**
 * Streams one ticket photo from var/datumbridge/tickets to an admin with
 * access to tickets. Photos are never served from a public URL.
 */
class Image extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'DatumBridge_Chatbot::ticket';

    private TicketImageFactory $imageFactory;
    private TicketImageResource $imageResource;
    private Filesystem $filesystem;

    public function __construct(
        Context $context,
        TicketImageFactory $imageFactory,
        TicketImageResource $imageResource,
        Filesystem $filesystem
    ) {
        parent::__construct($context);
        $this->imageFactory = $imageFactory;
        $this->imageResource = $imageResource;
        $this->filesystem = $filesystem;
    }

    public function execute()
    {
        /** @var Raw $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
        $image = $this->imageFactory->create();
        $this->imageResource->load($image, (int)$this->getRequest()->getParam('id'));

        $relative = TicketService::STORAGE_DIR . '/' . (string)$image->getData('file');
        $varDir = $this->filesystem->getDirectoryRead(DirectoryList::VAR_DIR);
        if (!$image->getId() || strpos((string)$image->getData('file'), '..') !== false || !$varDir->isFile($relative)) {
            return $result->setHttpResponseCode(404)->setContents('Not found');
        }

        return $result
            ->setHeader('Content-Type', (string)$image->getData('mime_type'), true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setHeader('Cache-Control', 'private, max-age=300', true)
            ->setContents($varDir->readFile($relative));
    }
}
