<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Block\Adminhtml;

use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Monitor;
use Magento\Backend\Block\Template\Context;
use Magento\Store\Model\StoreManagerInterface;

class Dashboard extends Console
{
    /**
     * Initialize the dashboard with access to queue monitoring.
     *
     * @param Context $context
     * @param Management $management
     * @param StoreManagerInterface $storeManager
     * @param Monitor $monitor
     * @param array $data
     */
    public function __construct(
        Context $context,
        Management $management,
        StoreManagerInterface $storeManager,
        private readonly Monitor $monitor,
        array $data = []
    ) {
        parent::__construct($context, $management, $storeManager, $data);
    }

    /**
     * Return the selected UTC window of delivery attempt totals, including empty days and the chart scale.
     *
     * @param int $endpointId
     * @param int $window
     * @return array
     */
    public function getAnalytics(int $endpointId, int $window = self::DEFAULT_ANALYTICS_DAYS): array
    {
        $window = in_array($window, self::ANALYTICS_WINDOWS, true) ? $window : self::DEFAULT_ANALYTICS_DAYS;
        $now = time();
        $analytics = $this->monitor->analytics($endpointId, $window);
        $days = [];
        for ($offset = $window - 1; $offset >= 0; --$offset) {
            $day = gmdate('Y-m-d', $now - $offset * 86400);
            $days[$day] = $analytics['days'][$day] ?? ['total' => 0, 'ok' => 0];
        }
        $analytics['days'] = $days;
        $analytics['max'] = max(1, max(array_map(static fn(array $day): int => (int)$day['total'], $days)));
        return $analytics;
    }

    /**
     * Return the health and circuit breaker state of each endpoint.
     *
     * @return array
     */
    public function getHealth(): array
    {
        return $this->monitor->health();
    }

    /**
     * Return the latest dispatch and consumer heartbeat records.
     *
     * @return array
     */
    public function getHeartbeats(): array
    {
        return $this->monitor->heartbeats();
    }

    /**
     * Return endpoint summaries for the dashboard and history filters.
     *
     * @return array
     */
    public function getEndpoints(): array
    {
        return $this->management->endpoints();
    }

    /**
     * Return delivery totals grouped by status.
     *
     * @return array
     */
    public function getCounts(): array
    {
        return $this->management->counts();
    }

    /**
     * Return a history page, clamping the requested page to the available results.
     *
     * @return array
     */
    public function getHistory(): array
    {
        $filters = $this->getHistoryFilters();
        $history = $this->management->history($filters['endpoint_id'], $filters['status'], $filters['page']);
        $lastPage = max(1, (int) ceil($history['total'] / self::PAGE_SIZE));
        if ($filters['page'] > $lastPage) {
            $filters['page'] = $lastPage;
            $history = $this->management->history($filters['endpoint_id'], $filters['status'], $lastPage);
        }

        return $history + ['filters' => $filters, 'last_page' => $lastPage];
    }
}
