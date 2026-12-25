<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use KramKit\Webhooks\Model\Http\Sender;
use Magento\Framework\Encryption\EncryptorInterface;

class Worker
{
    /**
     * Initialize the Worker services.
     *
     * @param Queue $queue Injected Queue service.
     * @param EndpointEditor $editor Injected EndpointEditor service.
     * @param EncryptorInterface $encryptor Injected EncryptorInterface service.
     * @param Sender $sender Injected Sender service.
     */
    public function __construct(
        private readonly Queue $queue,
        private readonly EndpointEditor $editor,
        private readonly EncryptorInterface $encryptor,
        private readonly Sender $sender
    ) {
    }

    /**
     * Deliver queued messages within the count and time budgets.
     *
     * @param int $limit Maximum attempts or deliveries.
     * @param int $budgetSeconds Time budget in seconds.
     * @param ?int $endpointId Endpoint identifier.
     * @return int
     */
    public function run(int $limit = 25, int $budgetSeconds = 40, ?int $endpointId = null): int
    {
        $count = 0;
        $connection = null;
        $config = [];
        $deadline = hrtime(true) + $budgetSeconds * 1_000_000_000;
        while ($count < $limit && hrtime(true) < $deadline && ($job = $this->queue->claim($endpointId)) !== null) {
            $start = hrtime(true);
            try {
                // A credentials-only edit can change the ciphertext without changing the route version.
                if ($connection !== $job['connection']) {
                    $config = $this->editor->decode($job['connection']);
                    $connection = $job['connection'];
                }
                $body = (string)$this->encryptor->decrypt($job['payload']);
                $this->validatePayload($body);
                $options = $job['transport'] ?? [];
                if (!empty($job['first_delivered_at'])) {
                    $options['redelivery'] = true;
                }
                $result = $this->sender->sendConfigured($options + $config, $job['delivery_id'], $job['topic'], $body);
            } catch (\JsonException) {
                $result = ['status' => 0, 'error' => 'invalid_json', 'retry_after' => 0];
            } catch (\Throwable) {
                // Exceptions can include request data. Keep only a fixed, operator-visible code.
                $result = ['status' => 0, 'error' => 'processing_error', 'retry_after' => 0];
            }
            $this->queue->finish($job, $result, (int)((hrtime(true) - $start) / 1_000_000));
            $count++;
        }
        return $count;
    }

    /**
     * Validate JSON at a bounded depth before sending the original bytes.
     *
     * @param string $body Decrypted payload.
     * @return void
     * @throws \UnexpectedValueException When the payload is missing.
     * @throws \JsonException When the payload is invalid.
     */
    private function validatePayload(#[\SensitiveParameter] string $body): void
    {
        if ($body === '') {
            throw new \UnexpectedValueException('Missing webhook payload.');
        }
        json_decode($body, true, 128, JSON_THROW_ON_ERROR);
    }
}
