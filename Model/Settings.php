<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use KramKit\Webhooks\Model\Http\DeliveryOptions;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Settings
{
    private const DEFAULTS = [
        'website_id' => 0, 'stock_id' => 0, 'source_code' => '',
        'rate' => 0, 'parallel' => 4, 'threshold' => 8, 'cooldown' => 300,
        'attempt_limit' => 5, 'alert' => 1, 'auto_reconcile' => 0, 'replay_hours' => 0,
    ];

    /**
     * Initialize the Settings services.
     *
     * @param StoreManagerInterface $stores Injected StoreManagerInterface service.
     */
    public function __construct(private readonly StoreManagerInterface $stores)
    {
    }

    /**
     * Read endpoint policy with defaults for missing values.
     *
     * @param array $row Stored endpoint row.
     * @return array
     */
    public function read(array $row): array
    {
        $value = empty($row['policy']) ? [] : json_decode($row['policy'], true, 8, JSON_THROW_ON_ERROR);
        return $value + self::DEFAULTS + DeliveryOptions::DEFAULTS;
    }

    /**
     * Validate policy values and store scope.
     *
     * @param array $input Submitted field values.
     * @param int $store Store view identifier.
     * @return array
     */
    public function normalize(array $input, int $store): array
    {
        $values = array_intersect_key($input, self::DEFAULTS) + self::DEFAULTS;
        foreach ([
            'replay_hours' => [0, 168],
            'website_id' => [0, 65535], 'stock_id' => [0, 2147483647],
            'rate' => [0, 60000], 'parallel' => [1, 50], 'threshold' => [0, 1000],
            'cooldown' => [10, 86400], 'attempt_limit' => [1, 10], 'alert' => [0, 1], 'auto_reconcile' => [0, 1],
        ] as $key => [$min, $max]) {
            $value = filter_var(
                $values[$key],
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => $min, 'max_range' => $max]]
            );
            if ($value === false
                || ($key === 'replay_hours' && !is_int($values[$key]) && !is_string($values[$key]))) {
                throw new LocalizedException(__('Enter %1 between %2 and %3.', $key, $min, $max));
            }
            $values[$key] = $value;
        }
        if (!is_string($values['source_code']) || !preg_match('/\A[a-zA-Z0-9_.-]{0,32}\z/', $values['source_code'])) {
            throw new LocalizedException(__('Enter a valid inventory source code.'));
        }
        if ($store && !isset($this->stores->getStores()[$store])) {
            throw new LocalizedException(__('Select an existing store view.'));
        }
        $website = $values['website_id'];
        if ($website && (!isset($this->stores->getWebsites()[$website])
            || ($store && $website !== (int)$this->stores->getStore($store)->getWebsiteId()))) {
            throw new LocalizedException(__('Select a website that contains the chosen store view.'));
        }
        return array_replace(self::DEFAULTS, $values) + DeliveryOptions::normalize($input);
    }

    /**
     * Extract the inventory and website routing scope.
     *
     * @param array $policy Normalized endpoint policy.
     * @return array
     */
    public function scope(array $policy): array
    {
        return array_intersect_key($policy, array_flip(['website_id', 'stock_id', 'source_code']));
    }
}
