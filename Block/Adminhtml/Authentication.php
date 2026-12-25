<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Block\Adminhtml;

use Magento\Backend\Block\Template;

class Authentication extends Template
{
    /**
     * Return the endpoint’s public authentication settings with defaults for legacy endpoints.
     *
     * @return array
     */
    public function getAuthentication(): array
    {
        $parent = $this->getParentBlock();
        $endpoint = $parent instanceof Endpoint ? $parent->getEndpoint() : [];
        $hasBearer = (bool)($endpoint['has_bearer'] ?? false);
        return ($endpoint['auth'] ?? []) + [
            'auth_type' => $hasBearer ? 'bearer' : 'none',
            'has_bearer' => $hasBearer,
            'oauth_client_auth' => 'client_secret_basic',
            'header_count' => 0,
        ];
    }
}
