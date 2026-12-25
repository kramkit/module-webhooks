<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Block\Adminhtml;

use KramKit\Webhooks\Model\Design\Fields;
use KramKit\Webhooks\Model\Design\Recipes;
use KramKit\Webhooks\Model\Design\Rules;
use KramKit\Webhooks\Model\Http\DeliveryOptions;
use KramKit\Webhooks\Model\Management;
use Magento\Backend\Block\Template\Context;
use Magento\Store\Model\StoreManagerInterface;

class Endpoint extends Console
{
    /**
     * Initialize the editor with the available payload fields and mapping recipes.
     *
     * @param Context $context
     * @param Management $management
     * @param StoreManagerInterface $storeManager
     * @param Fields $fields
     * @param Recipes $recipes
     * @param array $data
     */
    public function __construct(
        Context $context,
        Management $management,
        StoreManagerInterface $storeManager,
        private readonly Fields $fields,
        private readonly Recipes $recipes,
        array $data = []
    ) {
        parent::__construct($context, $management, $storeManager, $data);
    }

    /**
     * Return the loaded endpoint or the initial values for a new endpoint.
     *
     * @return array
     */
    public function getEndpoint(): array
    {
        return $this->getData('endpoint') ?? [
            'endpoint_id' => 0,
            'name' => '',
            'host' => '',
            'store_id' => 0,
            'topics' => [],
            'enabled' => 1,
            'has_bearer' => false,
            'revision' => 0,
            'design' => [],
        ];
    }

    /**
     * Return the queued delivery settings displayed by the endpoint editor.
     *
     * @return array
     */
    public function getTransportSettings(): array
    {
        return ($this->getEndpoint()['settings'] ?? []) + DeliveryOptions::DEFAULTS + ['replay_hours' => 0];
    }

    /**
     * Return supported methods for queued deliveries.
     *
     * @return list<string>
     */
    public function getHttpMethods(): array
    {
        return DeliveryOptions::METHODS;
    }

    /**
     * Return the maximum queued request timeout in milliseconds.
     *
     * @return int
     */
    public function getMaxTimeoutMs(): int
    {
        return DeliveryOptions::MAX_TIMEOUT_MS;
    }

    /**
     * Return available event choices keyed by topic code.
     *
     * @return array<string, string>
     */
    public function getTopics(): array
    {
        return $this->management->topics();
    }

    /**
     * Serialize localized mapping controls and the private preview URL for the editor.
     *
     * @return string
     * @throws \JsonException
     */
    public function getDesignerInit(): string
    {
        $topics = [];
        $labels = [];
        foreach ($this->getTopics() as $topic => $label) {
            $labels[$topic] = (string)__($label);
            $topics[$topic] = [];
            foreach ($this->fields->list([$topic]) as $path => $field) {
                $topics[$topic][$path] = $field['type'];
            }
        }
        $fields = $this->fields->list(array_keys($topics));
        foreach ($fields as &$field) {
            $field['label'] = (string)__($field['label']);
        }
        unset($field);
        $operators = Rules::OPERATORS;
        foreach ($operators as &$operator) {
            $operator[0] = (string)__($operator[0]);
        }
        unset($operator);
        $recipes = $this->recipes->all();
        foreach ($recipes as &$recipe) {
            $recipe['label'] = (string)__($recipe['label']);
            $recipe['help'] = (string)__($recipe['help']);
        }
        unset($recipe);

        return json_encode(['KramKit_Webhooks/js/designer' => [
            'topicLabels' => $labels,
            'topics' => $topics,
            'fields' => $fields,
            'operators' => $operators,
            'recipes' => $recipes,
            'previewUrl' => $this->getUrl('kkwebhooks/manage/preview', ['_query' => ['isAjax' => 1]]),
        ]], JSON_THROW_ON_ERROR);
    }
}
