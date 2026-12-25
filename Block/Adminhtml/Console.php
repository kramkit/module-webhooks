<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Block\Adminhtml;

use KramKit\Webhooks\Model\Management;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

abstract class Console extends Template
{
    public const PAGE_SIZE = 20;
    public const ANALYTICS_WINDOWS = [1, 7, 14, 30];
    protected const DEFAULT_ANALYTICS_DAYS = 7;

    /**
     * Store view labels cached for the lifetime of this block.
     *
     * @var array<int, string>|null
     */
    private ?array $storeViews = null;

    /**
     * Initialize the shared admin console with its endpoint and store services.
     *
     * @param Context $context
     * @param Management $management
     * @param StoreManagerInterface $storeManager
     * @param array $data
     */
    public function __construct(
        Context $context,
        protected readonly Management $management,
        private readonly StoreManagerInterface $storeManager,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Check whether the current role may configure endpoints.
     *
     * @return bool
     */
    public function canManage(): bool
    {
        return $this->getAuthorization()->isAllowed('KramKit_Webhooks::manage');
    }

    /**
     * Check whether the current role may retry or cancel deliveries.
     *
     * @return bool
     */
    public function canRetry(): bool
    {
        return $this->getAuthorization()->isAllowed('KramKit_Webhooks::retry');
    }

    /**
     * Check whether the current role may view delivery history.
     *
     * @return bool
     */
    public function canView(): bool
    {
        return $this->getAuthorization()->isAllowed('KramKit_Webhooks::view');
    }

    /**
     * Check access to the Webhooks configuration section.
     *
     * @return bool
     */
    public function canConfigure(): bool
    {
        return $this->getAuthorization()->isAllowed('KramKit_Webhooks::settings')
            && $this->getAuthorization()->isAllowed('Magento_Config::config');
    }

    /**
     * Check whether the current role may manage synchronous validation.
     *
     * @return bool
     */
    public function canValidate(): bool
    {
        return $this->getAuthorization()->isAllowed('KramKit_Webhooks::validate');
    }

    /**
     * Check whether the current role may manage native Magento event bindings.
     *
     * @return bool
     */
    public function canManageBindings(): bool
    {
        return $this->getAuthorization()->isAllowed('KramKit_Webhooks::bindings');
    }

    /**
     * Return store view labels keyed by ID and sorted by label.
     *
     * @return array<int, string>
     */
    public function getStoreViews(): array
    {
        if ($this->storeViews === null) {
            $this->storeViews = [];
            foreach ($this->storeManager->getStores() as $store) {
                $this->storeViews[(int) $store->getId()] = (string) __('%1 (%2)', $store->getName(), $store->getCode());
            }
            asort($this->storeViews, SORT_NATURAL | SORT_FLAG_CASE);
        }

        return $this->storeViews;
    }

    /**
     * Format the global or store view label for a delivery or endpoint.
     *
     * @param int $storeId
     * @param bool $forEndpoint
     * @return string|Phrase
     */
    public function storeLabel(int $storeId, bool $forEndpoint = false): string|Phrase
    {
        if ($storeId === 0) {
            return $forEndpoint ? __('All store views and global events') : __('Global');
        }

        return $this->getStoreViews()[$storeId] ?? __('Store view #%1', $storeId);
    }

    /**
     * Return the translatable labels for known delivery statuses.
     *
     * @return array<string, Phrase>
     */
    public function getStatuses(): array
    {
        return [
            'pending' => __('Pending'),
            'retry' => __('Scheduled retry'),
            'sending' => __('Sending'),
            'delivered' => __('Delivered'),
            'failed' => __('Failed'),
            'canceled' => __('Canceled'),
        ];
    }

    /**
     * Resolve a delivery status to its translated label.
     *
     * @param string $status
     * @return Phrase
     */
    public function statusLabel(string $status): Phrase
    {
        return $this->getStatuses()[$status] ?? __('Unknown');
    }

    /**
     * Resolve the event label, falling back to the topic code for unknown events.
     *
     * @param string $topic
     * @return string|Phrase
     */
    public function topicLabel(string $topic): string|Phrase
    {
        if ($topic === 'webhook.test') {
            return __('Synthetic test');
        }

        $label = $this->management->topics()[$topic] ?? null;
        return $label === null ? $topic : __($label);
    }

    /**
     * Read the validated filters and bounded page number from the current request.
     *
     * @return array{endpoint_id: int, status: string, page: int, analytics_days: int}
     */
    public function getHistoryFilters(): array
    {
        $status = $this->getRequest()->getParam('status');

        return [
            'endpoint_id' => $this->getIntegerParam('endpoint_id', 0, 0),
            'status' => is_string($status) && isset($this->getStatuses()[$status]) ? $status : '',
            'page' => $this->getIntegerParam('page', 1, 1, intdiv(PHP_INT_MAX, self::PAGE_SIZE)),
            'analytics_days' => $this->getAnalyticsDays(),
        ];
    }

    /**
     * Build the dashboard URL with the supplied filters and history anchor.
     *
     * @param array $params
     * @return string
     */
    public function getHistoryUrl(array $params = []): string
    {
        return $this->getUrl('kkwebhooks/manage/index', [
            '_query' => $params + ['analytics_days' => $this->getAnalyticsDays()],
            '_fragment' => 'delivery-history',
        ]);
    }

    /**
     * Read the selected reporting window or use the seven-day default.
     *
     * @return int
     */
    private function getAnalyticsDays(): int
    {
        $days = $this->getIntegerParam('analytics_days', self::DEFAULT_ANALYTICS_DAYS, 1);
        return in_array($days, self::ANALYTICS_WINDOWS, true) ? $days : self::DEFAULT_ANALYTICS_DAYS;
    }

    /**
     * Read a request integer within the specified bounds or use the default.
     *
     * @param string $name
     * @param int $default
     * @param int $min
     * @param int $max
     * @return int
     */
    private function getIntegerParam(string $name, int $default, int $min, int $max = PHP_INT_MAX): int
    {
        $value = $this->getRequest()->getParam($name);
        if (!is_int($value) && !is_string($value)) {
            return $default;
        }

        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        return $number === false ? $default : $number;
    }
}
