<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Cron;

use KramKit\Webhooks\Model\Monitor;
use KramKit\Webhooks\Model\Queue;
use KramKit\Webhooks\Model\Storage;
use KramKit\Webhooks\Model\Worker;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\MessageQueue\PublisherInterface;

class Process
{
    /**
     * Initialize the scheduled dispatcher with broker and database queue services.
     *
     * @param Worker $worker
     * @param Queue $queue
     * @param Storage $storage
     * @param Monitor $monitor
     * @param DeploymentConfig $config
     * @param PublisherInterface $broker
     */
    public function __construct(
        private readonly Worker $worker,
        private readonly Queue $queue,
        private readonly Storage $storage,
        private readonly Monitor $monitor,
        private readonly DeploymentConfig $config,
        private readonly PublisherInterface $broker
    ) {
    }

    /**
     * Dispatch eligible broker lanes or run the database worker when needed.
     *
     * @return void
     */
    public function execute(): void
    {
        $this->monitor->beat('dispatch');
        if ($this->config->get('kramkit_webhooks/queue') === 'magento') {
            try {
                $this->dispatch();
                if (!$this->monitor->stale('consumer', 180) || $this->monitor->oldestAge() < 180) {
                    return;
                }
                $this->monitor->beat('dispatch', 'consumer_stale');
            } catch (\Throwable) {
                $this->monitor->beat('dispatch', 'broker_unavailable');
            }
        }
        $this->worker->run(250, 40);
    }

    /**
     * Publish destination IDs while keeping authoritative encrypted records in Magento.
     *
     * @return int
     */
    public function dispatch(): int
    {
        $count = 0;
        $cutoff = gmdate('Y-m-d H:i:s', time() - 55);
        foreach ($this->queue->lanes(queuedBefore: $cutoff) as $id) {
            $this->broker->publish('kramkit.webhooks.dispatch', (string)$id);
            $this->storage->db()->update($this->storage->endpoints, [
                'last_queued' => gmdate('Y-m-d H:i:s'),
            ], ['endpoint_id = ?' => $id]);
            ++$count;
        }
        return $count;
    }
}
