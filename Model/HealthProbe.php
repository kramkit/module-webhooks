<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

class HealthProbe
{
    /**
     * Initialize the HealthProbe services.
     *
     * @param Monitor $monitor Injected Monitor service.
     */
    public function __construct(private readonly Monitor $monitor)
    {
    }

    /**
     * Report webhook health for the global store scope.
     *
     * @param object $scope Health inspection scope.
     * @return array
     */
    public function inspect(object $scope): array
    {
        if ($scope->storeId !== 0 || !class_exists(\KramKit\StoreHealth\Model\Finding::class)) {
            return [];
        }
        $rows = $this->monitor->health();
        $issues = count(array_filter($rows, static fn(array $row): bool => (bool)$row['issues']));
        return [new \KramKit\StoreHealth\Model\Finding(
            'webhooks_dispatch',
            'queues',
            $issues ? 'warning' : 'pass',
            (string)__('Webhook delivery'),
            (string)__('%1 of %2 enabled destinations need attention.', $issues, count($rows)),
            (string)__('Review delayed messages, automatic pauses and the last worker heartbeat in KramKit Webhooks.'),
            (float)$issues,
            'endpoints'
        )];
    }
}
