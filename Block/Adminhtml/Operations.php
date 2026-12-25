<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Block\Adminhtml;

use KramKit\Webhooks\Model\Settings;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

class Operations extends Template
{
    /**
     * Initialize the operational settings panel.
     *
     * @param Context $context
     * @param Settings $settings
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Settings $settings,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Combine the current endpoint settings with the defaults for fields missing from older revisions.
     *
     * @return array
     */
    public function values(): array
    {
        $parent = $this->getParentBlock();
        $values = $parent instanceof Endpoint ? ($parent->getEndpoint()['settings'] ?? []) : [];
        return $values + $this->settings->read([]);
    }

    /**
     * Return Magento websites available for endpoint scoping.
     *
     * @return array
     */
    public function websites(): array
    {
        return $this->_storeManager->getWebsites();
    }
}
