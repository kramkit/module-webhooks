<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Native;

use KramKit\Webhooks\Model\Audit;
use KramKit\Webhooks\Model\Event\Catalog;
use KramKit\Webhooks\Model\Storage;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;

class Bindings
{
    /**
     * Keep the event and field contract fixed for the lifetime of each topic.
     *
     * @param Storage $storage
     * @param Registry $registry
     * @param Catalog $catalog
     * @param Projection $projection
     * @param Audit $audit
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly Registry $registry,
        private readonly Catalog $catalog,
        private readonly Projection $projection,
        private readonly Audit $audit
    ) {
    }

    /**
     * Read definitions and aggregate counters without event data.
     *
     * @return array
     */
    public function all(): array
    {
        $db = $this->storage->db();
        return $db->fetchAll($db->select()->from($this->storage->bindings)->order('binding_id DESC'));
    }

    /**
     * Register a disabled topic. Never replace an endpoint's existing data source.
     *
     * @param array $input
     * @return int
     */
    public function create(array $input): int
    {
        $name = strtolower($this->text($input, 'event_name', 160));
        $alias = $this->text($input, 'alias', 55);
        $label = $this->text($input, 'label', 100);
        if (!preg_match('~\A[a-z][a-z0-9_./:-]*\z~', $name) || !preg_match('/\A[a-z][a-z0-9_]*\z/', $alias)
            || $label === '' || preg_match('/[\x00-\x1f\x7f<>]/', $label)) {
            throw new LocalizedException(__('Check the exact Magento event name, topic alias and label.'));
        }
        $topic = 'magento.' . $alias;
        if (isset($this->catalog->topics()[$topic])) {
            throw new LocalizedException(__('Choose an unused webhook topic alias.'));
        }
        [$mapping, $path] = $this->mapping($input);
        $this->projection->compile($mapping, $path);
        try {
            $id = $this->storage->atomic(function ($db) use ($name, $topic, $label, $mapping, $path) {
                $db->insert($this->storage->bindings, [
                    'event_name' => $name, 'topic' => $topic, 'label' => $label,
                    'mapping' => $mapping, 'store_path' => $path, 'mode' => 'disabled',
                ]);
                $id = (int)$db->lastInsertId($this->storage->bindings);
                $this->audit->record('binding_create', 0, 'binding/' . $id . '/1');
                return $id;
            });
        } catch (DuplicateException) {
            throw new LocalizedException(__('Choose an unused webhook topic alias.'));
        }
        $this->registry->_resetState();
        return $id;
    }

    /**
     * Switch one exact revision, preserving all prior subscriptions and queued work.
     *
     * @param int $id
     * @param int $revision
     * @param string $mode
     * @return void
     */
    public function setMode(int $id, int $revision, string $mode): void
    {
        if ($id < 1 || $revision < 1 || $revision >= 4294967295
            || !in_array($mode, ['disabled', 'observe', 'active'], true)) {
            throw new LocalizedException(__('Choose a valid Magento event and capture mode.'));
        }
        $this->storage->atomic(function ($db) use ($id, $revision, $mode) {
            $changed = $db->update($this->storage->bindings, [
                'mode' => $mode, 'revision' => $revision + 1,
            ], ['binding_id = ?' => $id, 'revision = ?' => $revision, 'mode <> ?' => $mode]);
            if (!$changed) {
                throw new LocalizedException(__('Reload the event mapping and choose a different mode.'));
            }
            $this->audit->record('binding_' . $mode, 0, 'binding/' . $id . '/' . ($revision + 1));
        });
        $this->registry->_resetState();
    }

    /**
     * Preview synthetic JSON without looking up a receiver or touching the outbox.
     *
     * @param array $input
     * @param string $sample
     * @return array
     */
    public function preview(array $input, #[\SensitiveParameter] string $sample): array
    {
        [$mapping, $path] = $this->mapping($input);
        $compiled = $this->projection->compile($mapping, $path);
        $data = strlen($sample) <= 16384 ? json_decode($sample, true, 16) : null;
        if (!is_array($data) || !str_starts_with(ltrim($sample), '{')) {
            throw new LocalizedException(__('Provide a synthetic JSON object of up to 16 KB.'));
        }
        $event = strtolower($this->text($input, 'event_name', 160));
        $result = $this->projection->project($compiled, $data, $event);
        if (!$result) {
            throw new LocalizedException(__('Check the sample fields, their types and the store path.'));
        }
        return $result;
    }

    /**
     * Apply identical field limits during preview and save.
     *
     * @param array $input
     * @return array{string, string}
     */
    private function mapping(array $input): array
    {
        $mapping = $this->text($input, 'mapping', 4096);
        if (strlen($mapping) > 4096) {
            throw new LocalizedException(__('Limit the mapping to 4,096 bytes.'));
        }
        return [$mapping, $this->text($input, 'store_path', 256)];
    }

    /**
     * Read one bounded text field without coercing non-scalar values.
     *
     * @param array $input
     * @param string $key
     * @param int $limit
     * @return string
     */
    private function text(array $input, string $key, int $limit): string
    {
        $text = $input[$key] ?? '';
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > $limit
            || str_contains($text, "\0")) {
            throw new LocalizedException(__('Check the field lengths and use valid UTF-8 text.'));
        }
        return trim($text);
    }
}
