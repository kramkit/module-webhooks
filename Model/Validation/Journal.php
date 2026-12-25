<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Validation;

use KramKit\Webhooks\Model\Storage;
use Magento\Framework\App\ResourceConnectionFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Psr\Log\LoggerInterface;

class Journal implements ResetAfterRequestInterface
{
    /** @var AdapterInterface|null Independent writer for transactional checkout requests. */
    private ?AdapterInterface $writer = null;

    /**
     * Track validation health separately from asynchronous delivery history.
     *
     * @param Storage $storage
     * @param LoggerInterface $logger
     * @param ResourceConnectionFactory $resources
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly LoggerInterface $logger,
        private readonly ResourceConnectionFactory $resources
    ) {
    }

    /**
     * Release the extra connection between requests.
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->writer = null;
    }

    /**
     * Record only safe metadata. A diagnostic write cannot override the validation decision.
     *
     * @param array $rule
     * @param array $entry
     * @param int $retryAfter
     * @return void
     */
    public function record(#[\SensitiveParameter] array $rule, array $entry, int $retryAfter): void
    {
        try {
            $db = $this->connection($rule);
            $db->insert($this->storage->decisions, [
                'validator_id' => $rule['validator_id'], 'revision' => $rule['revision'],
                'mode' => $rule['mode'], 'created_at' => gmdate('Y-m-d H:i:s'),
            ] + $entry);
            if ($rule['mode'] !== 'disabled') {
                $this->health($db, $rule, $entry, $retryAfter);
            }
        } catch (\Throwable) {
            $this->logger->warning('Webhook validation diagnostics could not be recorded.');
        }
    }

    /**
     * Keep decisions for saved rules outside a REST cart rollback.
     *
     * A rule still being created or revised must remain in its own transaction.
     *
     * @param array $rule
     * @return AdapterInterface
     */
    private function connection(#[\SensitiveParameter] array $rule): AdapterInterface
    {
        $db = $this->storage->db();
        if (!$db->getTransactionLevel()) {
            return $db;
        }
        $writer = $this->writer ??= $this->resources->create()->getConnection();
        $revision = $writer->fetchOne($writer->select()->from($this->storage->validators, 'revision')
            ->where('validator_id = ?', $rule['validator_id']));
        return (int)$revision < (int)$rule['revision'] ? $db : $writer;
    }

    /**
     * Back off on service errors, avoiding writes to the validator row on normal successful requests.
     *
     * @param AdapterInterface $db
     * @param array $rule
     * @param array $entry
     * @param int $retryAfter
     * @return void
     */
    private function health(
        AdapterInterface $db,
        #[\SensitiveParameter] array $rule,
        array $entry,
        int $retryAfter
    ): void {
        if (in_array($entry['reason'], ['paused', 'budget', 'snapshot', 'dns_expired', 'configuration'], true)) {
            return;
        }
        $where = ['validator_id = ?' => $rule['validator_id'], 'revision = ?' => $rule['revision']];
        $healthy = ['allow', 'deny', 'observe_allow', 'would_deny', 'change_ready', 'would_modify'];
        if (in_array($entry['outcome'], $healthy, true)) {
            if ((int)$rule['failures'] > 0) {
                $db->update($this->storage->validators, ['failures' => 0, 'blocked_until' => null], $where + [
                    'failures = ?' => $rule['failures'],
                    'blocked_until IS NULL OR blocked_until <= ?' => gmdate('Y-m-d H:i:s'),
                ]);
            }
            return;
        }
        $delay = in_array($entry['http_status'], [429, 503], true) ? max(0, min(300, $retryAfter)) : 0;
        $until = $db->quote(gmdate('Y-m-d H:i:s', time() + ($delay ?: 30)));
        $condition = $delay > 0 ? '1 = 1' : 'failures >= 2';
        // MySQL evaluates assignments from left to right. Inspect the previous count before incrementing it.
        $db->update($this->storage->validators, [
            'blocked_until' => new Expression(
                "CASE WHEN ($condition) AND (blocked_until IS NULL OR blocked_until < $until)"
                . " THEN $until ELSE blocked_until END"
            ),
            'failures' => new Expression('failures + 1'),
        ], $where);
    }
}
