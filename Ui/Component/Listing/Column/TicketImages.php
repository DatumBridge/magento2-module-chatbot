<?php
/**
 * Copyright © DatumBridge. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace DatumBridge\Chatbot\Ui\Component\Listing\Column;

use DatumBridge\Chatbot\Model\ResourceModel\TicketImage\CollectionFactory;
use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * "Ảnh" column: one link per photo, opened through the ACL-protected admin
 * image action (files are not web-accessible).
 */
class TicketImages extends Column
{
    private CollectionFactory $collectionFactory;
    private UrlInterface $urlBuilder;
    private Escaper $escaper;

    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        CollectionFactory $collectionFactory,
        UrlInterface $urlBuilder,
        Escaper $escaper,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
        $this->collectionFactory = $collectionFactory;
        $this->urlBuilder = $urlBuilder;
        $this->escaper = $escaper;
    }

    public function prepareDataSource(array $dataSource)
    {
        $rows = $dataSource['data']['items'] ?? [];
        $ids = array_filter(array_map(static fn ($r) => (int)($r['entity_id'] ?? 0), $rows));
        if (!$ids) {
            return $dataSource;
        }
        $byTicket = [];
        $images = $this->collectionFactory->create()->addFieldToFilter('ticket_id', ['in' => $ids]);
        foreach ($images as $image) {
            $byTicket[(int)$image->getData('ticket_id')][] = $image;
        }
        $name = $this->getData('name');
        foreach ($dataSource['data']['items'] as &$row) {
            $links = [];
            foreach ($byTicket[(int)$row['entity_id']] ?? [] as $i => $image) {
                $url = $this->urlBuilder->getUrl('datumbridge/ticket/image', ['id' => $image->getId()]);
                $links[] = sprintf(
                    '<a href="%s" target="_blank" rel="noopener" title="%s">Ảnh %d</a>',
                    $this->escaper->escapeUrl($url),
                    $this->escaper->escapeHtmlAttr((string)$image->getData('original_name')),
                    $i + 1
                );
            }
            $row[$name] = $links ? implode(' · ', $links) : '—';
        }
        return $dataSource;
    }
}
