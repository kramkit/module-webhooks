<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;

class OrderExport
{
    private const SERVICE = \KramKit\OrderExport\Api\ExportInterface::class;

    /**
     * Initialize the OrderExport services.
     *
     * @param AuthorizationInterface $access Injected AuthorizationInterface service.
     * @param Manager $modules Injected Manager service.
     * @param ObjectManagerInterface $services Injected ObjectManagerInterface service.
     * @param Audit $audit Injected Audit service.
     */
    public function __construct(
        private readonly AuthorizationInterface $access,
        private readonly Manager $modules,
        private readonly ObjectManagerInterface $services,
        private readonly Audit $audit
    ) {
    }

    /**
     * Check module availability and export permissions.
     *
     * @return bool
     */
    public function available(): bool
    {
        if (!$this->modules->isEnabled('KramKit_OrderExport') || !interface_exists(self::SERVICE)) {
            return false;
        }
        foreach (['Magento_Sales::actions_view', 'KramKit_Webhooks::manage', 'KramKit_Webhooks::retry',
            'KramKit_OrderExport::run', 'KramKit_OrderExport::data', 'KramKit_OrderExport::api'] as $resource) {
            if (!$this->access->isAllowed($resource)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Queue an authorized order export.
     *
     * @param int $endpoint Endpoint identifier for the audit entry.
     * @param int $profile Export profile identifier.
     * @param int $revision Export profile revision number.
     * @param array $ids Selected order identifiers.
     * @return int
     */
    public function enqueue(int $endpoint, int $profile, int $revision, array $ids): int
    {
        if (!$this->available() || !$ids || count($ids) > 100 || $profile < 1 || $revision < 1) {
            throw new LocalizedException(__('Check your permissions, profile revision and order selection.'));
        }
        $job = $this->services->get(self::SERVICE)->enqueue($profile, $revision, 'selected', $ids);
        $this->audit->record('order_export', $endpoint, 'job/' . $job, count($ids));
        return $job;
    }
}
