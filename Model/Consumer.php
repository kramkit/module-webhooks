<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

class Consumer
{
    /**
     * Initialize the Consumer services.
     *
     * @param Worker $worker Injected Worker service.
     * @param Monitor $monitor Injected Monitor service.
     */
    public function __construct(private readonly Worker $worker, private readonly Monitor $monitor)
    {
    }

    /**
     * Process the endpoint identified by a broker message.
     *
     * @param string $message Broker message body.
     */
    public function process(string $message): void
    {
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $message)) {
            return;
        }
        $this->monitor->beat('consumer');
        $this->worker->run(100, 25, (int)$message);
    }
}
