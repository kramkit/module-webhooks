<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Native;

use KramKit\Webhooks\Model\Storage;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

class Registry implements ResetAfterRequestInterface
{
    /** @var array<string, list<array>>|null Materialized only for matching event names. */
    private ?array $events = null;

    /** @var array<string, array> Raw definitions, loaded once per application request. */
    private array $definitions = [];

    /** @var array<string, list<string>> Enabled topic names grouped by exact dispatch name. */
    private array $index = [];

    /** @var array<string, array|null> Compiled projections, shared with the simulator. */
    private array $compiled = [];

    /** @var array<string, string> Topic labels for endpoints and the designer. */
    private array $topics = [];

    /**
     * Share one lazy lookup across the dispatcher and the catalog.
     *
     * @param Storage $storage
     * @param Projection $projection
     * @param DeploymentConfig $deployment
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly Projection $projection,
        private readonly DeploymentConfig $deployment
    ) {
    }

    /**
     * Discard the index on configuration changes and between application requests.
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->events = null;
        $this->topics = [];
        $this->index = [];
        $this->compiled = [];
        $this->definitions = [];
    }

    /**
     * Resolve an event without scanning unrelated bindings.
     *
     * @param string $name
     * @return array
     */
    public function matching(string $name): array
    {
        if ($this->events === null) {
            $this->load();
        }
        if (!isset($this->index[$name])) {
            return [];
        }
        if (!isset($this->events[$name])) {
            $this->events[$name] = [];
            foreach ($this->index[$name] as $topic) {
                $compiled = $this->definition($topic);
                if ($compiled !== null) {
                    $row = $this->definitions[$topic];
                    $this->events[$name][] = [
                        'id' => (int)$row['binding_id'], 'revision' => (int)$row['revision'],
                        'topic' => $topic, 'mode' => $row['mode'], 'compiled' => $compiled, 'event_name' => $name,
                    ];
                }
            }
        }
        return $this->events[$name];
    }

    /**
     * Keep paused topics available to existing endpoints and saved designs.
     *
     * @return array
     */
    public function topics(): array
    {
        if ($this->events === null) {
            $this->load();
        }
        return $this->topics;
    }

    /**
     * Build a sample only when the corresponding schema is requested.
     *
     * @param string $topic
     * @return array|null
     */
    public function sample(string $topic): ?array
    {
        if ($this->events === null) {
            $this->load();
        }
        $compiled = $this->definition($topic);
        return $compiled === null ? null : $this->projection->sample($compiled);
    }

    /**
     * Do not parse declarations for unrelated events during normal storefront requests.
     *
     * @param string $topic
     * @return array|null
     */
    private function definition(string $topic): ?array
    {
        if (!isset($this->definitions[$topic])) {
            return null;
        }
        if (!array_key_exists($topic, $this->compiled)) {
            $row = $this->definitions[$topic];
            try {
                $this->compiled[$topic] = $this->projection->compile($row['mapping'], $row['store_path']);
            } catch (\Magento\Framework\Exception\LocalizedException) {
                $this->compiled[$topic] = null;
            }
        }
        return $this->compiled[$topic];
    }

    /**
     * Index immutable topics once and exclude disabled bindings from the event lookup.
     *
     * @return void
     */
    private function load(): void
    {
        // Magento may dispatch events during connection setup. Never re-enter the lookup.
        $this->events = [];
        if (!$this->deployment->isDbAvailable()) {
            return;
        }
        $off = in_array($this->deployment->get('kramkit_webhooks/disable_native_events'), [true, 1, '1'], true);
        $db = $this->storage->db();
        $rows = $db->fetchAll($db->select()->from($this->storage->bindings, [
            'binding_id', 'revision', 'event_name', 'topic', 'label', 'store_path', 'mapping', 'mode',
        ])->order('binding_id ASC'));
        foreach ($rows as $row) {
            $topic = $row['topic'];
            $this->definitions[$topic] = $row;
            $this->topics[$topic] = $row['label'];
            if (!$off && in_array($row['mode'], ['active', 'observe'], true)) {
                $this->index[$row['event_name']][] = $topic;
            }
        }
    }
}
