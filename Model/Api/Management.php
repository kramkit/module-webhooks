<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Api;

use JsonException;
use KramKit\Webhooks\Api\Data\Attempt;
use KramKit\Webhooks\Api\Data\Delivery;
use KramKit\Webhooks\Api\Data\Endpoint;
use KramKit\Webhooks\Api\Data\EndpointInputInterface;
use KramKit\Webhooks\Api\Data\History;
use KramKit\Webhooks\Api\Data\Topic;
use KramKit\Webhooks\Api\ManagementInterface;
use KramKit\Webhooks\Model\Http\AuthConfig;
use KramKit\Webhooks\Model\Management as WebhookManagement;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use SensitiveParameter;
use Throwable;

class Management implements ManagementInterface
{
    private const STATUSES = ['', 'pending', 'retry', 'sending', 'delivered', 'failed', 'canceled'];
    private const MAX_CONFIG_BYTES = 100000;

    /**
     * Initialize the management service and API authorization checks.
     *
     * @param WebhookManagement $webhooks
     * @param Access $access
     */
    public function __construct(
        private readonly WebhookManagement $webhooks,
        private readonly Access $access
    ) {
    }

    /**
     * @inheritdoc
     */
    public function endpoints(): array
    {
        $this->access->assertAllowed(Access::VIEW);
        return array_map(
            static fn(array $row): Endpoint => new Endpoint($row),
            $this->read($this->webhooks->endpoints(...))
        );
    }

    /**
     * @inheritdoc
     */
    public function topics(): array
    {
        $this->access->assertAllowed(Access::VIEW);
        $topics = $this->read($this->webhooks->topics(...));
        return array_map(
            static fn(string $code, string $label): Topic => new Topic(['code' => $code, 'label' => $label]),
            array_keys($topics),
            array_values($topics)
        );
    }

    /**
     * @inheritdoc
     */
    public function history(int $endpointId = 0, string $status = '', int $page = 1): History
    {
        $this->access->assertAllowed(Access::VIEW);
        if ($endpointId < 0 || $page < 1 || $page > 2147483647 || !in_array($status, self::STATUSES, true)) {
            throw new InputException(__('Enter a valid endpoint, status and page for delivery history.'));
        }
        $history = $this->read(fn(): array => $this->webhooks->history($endpointId, $status, $page));
        return new History([
            'total' => $history['total'],
            'items' => array_map(static fn(array $row): Delivery => new Delivery($row), $history['items']),
        ]);
    }

    /**
     * @inheritdoc
     */
    public function delivery(string $id): Delivery
    {
        $this->access->assertAllowed(Access::VIEW);
        return new Delivery($this->deliveryRow($this->rowId($id)));
    }

    /**
     * @inheritdoc
     */
    public function attempts(string $id): array
    {
        $this->access->assertAllowed(Access::VIEW);
        $rowId = $this->rowId($id);
        $this->deliveryRow($rowId);
        return array_map(
            static fn(array $row): Attempt => new Attempt($row),
            $this->read(fn() => $this->webhooks->attempts($rowId))
        );
    }

    /**
     * @inheritdoc
     */
    public function save(#[SensitiveParameter] EndpointInputInterface $endpoint): int
    {
        $this->access->assertAllowed(Access::MANAGE);
        $id = $endpoint->getEndpointId();
        $revision = $endpoint->getRevision();
        if ($id < 0 || $revision < 0 || ($id === 0) !== ($revision === 0)) {
            throw new InputException(__('Provide the current revision when editing a webhook endpoint.'));
        }
        $data = [
            'name' => $endpoint->getName(),
            'topics' => $endpoint->getTopics(),
            'endpoint_id' => $id,
            'revision' => $revision,
            'store_id' => $endpoint->getStoreId(),
            'enabled' => (int)$endpoint->getEnabled(),
        ] + $this->configuration($endpoint->getConfigurationJson());

        try {
            return $this->webhooks->save($data);
        } catch (LocalizedException) {
            throw new InputException(
                __('Check the endpoint configuration, event subscription and revision before saving.')
            );
        } catch (Throwable) {
            throw new LocalizedException(__('The webhook endpoint could not be saved.'));
        }
    }

    /**
     * @inheritdoc
     */
    public function test(int $endpointId, string $topic = 'webhook.test'): string
    {
        $this->access->assertAllowed(Access::MANAGE);
        if ($endpointId < 1 || !preg_match('/\A[a-z][a-z0-9_.]{1,127}\z/', $topic)) {
            throw new InputException(__('Select an endpoint and a valid topic for the test.'));
        }
        try {
            return $this->webhooks->test($endpointId, $topic);
        } catch (LocalizedException) {
            throw new InputException(
                __('Check that the endpoint is enabled and the test topic matches its subscription and rules.')
            );
        } catch (Throwable) {
            throw new LocalizedException(__('The webhook test could not be queued.'));
        }
    }

    /**
     * @inheritdoc
     */
    public function retry(string $id): bool
    {
        $this->access->assertAllowed(Access::RETRY);
        $rowId = $this->rowId($id);
        try {
            $this->webhooks->retry($rowId);
            return true;
        } catch (LocalizedException) {
            throw new InputException(__('Select a failed webhook delivery to queue it again.'));
        } catch (Throwable) {
            throw new LocalizedException(__('The webhook delivery could not be queued again.'));
        }
    }

    /**
     * @inheritdoc
     */
    public function cancel(string $id): bool
    {
        $this->access->assertAllowed(Access::RETRY);
        $rowId = $this->rowId($id);
        try {
            $this->webhooks->cancel($rowId);
            return true;
        } catch (LocalizedException) {
            throw new InputException(__('Select a pending, retrying or failed webhook delivery to cancel it.'));
        } catch (Throwable) {
            throw new LocalizedException(__('The webhook delivery could not be canceled.'));
        }
    }

    /**
     * Load a delivery record or report a missing identifier.
     *
     * @param int $id
     * @return array<string, mixed>
     * @throws NoSuchEntityException
     */
    private function deliveryRow(int $id): array
    {
        return $this->read(fn() => $this->webhooks->delivery($id))
            ?? throw new NoSuchEntityException(__('The webhook delivery could not be found.'));
    }

    /**
     * Translate errors from a repository read into a public API message.
     *
     * @param callable $operation Read operation returning an array or null.
     * @return array|null
     * @throws LocalizedException
     */
    private function read(callable $operation): ?array
    {
        try {
            return $operation();
        } catch (Throwable) {
            throw new LocalizedException(__('Webhook records could not be loaded.'));
        }
    }

    /**
     * Validate and convert a canonical positive delivery row identifier.
     *
     * @param string $id
     * @return int
     * @throws InputException
     */
    private function rowId(string $id): int
    {
        $value = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false || (string)$value !== $id) {
            throw new InputException(__('Enter a valid webhook delivery row identifier.'));
        }
        return $value;
    }

    /**
     * Decode the write-only endpoint configuration and validate its top-level fields.
     *
     * @param string $json
     * @return array<string, mixed>
     * @throws InputException
     */
    private function configuration(#[SensitiveParameter] string $json): array
    {
        if ($json === '') {
            return [];
        }
        if (strlen($json) > self::MAX_CONFIG_BYTES || !str_starts_with(ltrim($json), '{')) {
            throw new InputException(__('Supply a webhook configuration JSON object of up to 100 KB.'));
        }
        try {
            $data = json_decode($json, true, 24, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InputException(__('Supply valid webhook configuration JSON.'));
        }
        $allowed = ['url', 'secret', 'settings', 'design', ...AuthConfig::FIELDS];
        if (!is_array($data) || array_diff(array_keys($data), $allowed)) {
            throw new InputException(__('The webhook configuration contains unsupported fields.'));
        }
        return $data;
    }
}
