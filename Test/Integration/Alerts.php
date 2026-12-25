<?php

declare(strict_types=1);

use KramKit\Webhooks\Model\AlertAddress;
use KramKit\Webhooks\Model\AlertEmail;
use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Monitor;
use KramKit\Webhooks\Model\Storage;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Mail\TransportInterfaceFactory;
use Magento\Framework\ObjectManagerInterface;
use Psr\Log\NullLogger;

if (PHP_SAPI !== 'cli' || getenv('WEBHOOKS_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento store with stopped workers and cron.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$management = $om->get(Management::class);
$storage = $om->get(Storage::class);
$db = $storage->db();
if ($management->endpoints() || $db->getTransactionLevel()) {
    throw new RuntimeException('Start with an empty Webhooks installation.');
}

$cfg = new class implements ScopeConfigInterface {
    /** @var string[] Default-scope test settings. */
    public array $values = [
        'kramkit_webhooks/alerts/email_enabled' => '0',
        'kramkit_webhooks/alerts/recipient_email' => 'notify@example.org',
        'kramkit_webhooks/alerts/sender_identity' => 'general',
        'trans_email/ident_general/name' => 'Webhooks Test',
        'trans_email/ident_general/email' => 'sender@example.org',
    ];

    public function getValue($path, $scopeType = self::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        if ($scopeType !== self::SCOPE_TYPE_DEFAULT || $scopeCode !== null) {
            throw new LogicException('Alert settings must use the default scope.');
        }
        return $this->values[$path] ?? null;
    }

    public function isSetFlag($path, $scopeType = self::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        return (bool)$this->getValue($path, $scopeType, $scopeCode);
    }
};
$capture = new class ($om) extends TransportInterfaceFactory {
    /** @var EmailMessageInterface[] Messages supplied to the fake transport. */
    public array $messages = [];
    /** @var bool Whether sending should raise an exception. */
    public bool $fail = false;

    public function create(array $data = []): TransportInterface
    {
        return new class ($this, $data['message']) implements TransportInterface {
            public function __construct(
                private readonly TransportInterfaceFactory $capture,
                private readonly EmailMessageInterface $message
            ) {
            }

            public function sendMessage(): void
            {
                $this->capture->messages[] = $this->message;
                if ($this->capture->fail) {
                    throw new RuntimeException('sensitive-transport-diagnostics');
                }
            }

            public function getMessage(): EmailMessageInterface
            {
                return $this->message;
            }
        };
    }
};
$builders = new class ($om, $capture) extends TransportBuilderFactory {
    public function __construct(
        private readonly ObjectManagerInterface $objects,
        private readonly TransportInterfaceFactory $capture
    ) {
        parent::__construct($objects);
    }

    public function create(array $data = []): TransportBuilder
    {
        return $this->objects->create(TransportBuilder::class, ['mailTransportFactory' => $this->capture] + $data);
    }
};
$logger = new class extends NullLogger {
    /** @var array Captured warning messages and contexts. */
    public array $warnings = [];

    public function warning(string|Stringable $message, array $context = []): void
    {
        $this->warnings[] = [(string)$message, $context];
    }
};
$monitor = $om->create(Monitor::class, ['email' => new AlertEmail($cfg, $builders, $logger, new AlertAddress())]);
$inbox = $om->get(ResourceConnection::class)->getTableName('adminnotification_inbox');
$checks = 0;
$check = static function (bool $passed, string $label) use (&$checks): void {
    if (!$passed) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$endpoint = [
    'name' => 'Private receiver name',
    'enabled' => 1,
    'store_id' => 0,
    'topics' => ['order.created'],
    'url' => 'https://receiver.example.org/private-hook',
    'secret' => bin2hex(random_bytes(32)),
    'bearer' => bin2hex(random_bytes(24)),
];
$noticeCount = static fn (): int => (int)$db->fetchOne($db->select()->from($inbox, 'COUNT(*)'));
$db->beginTransaction();
try {
    $monitor->beat('dispatch');
    $id = $management->save($endpoint);
    $ignored = $management->save(['name' => 'Muted receiver', 'settings' => ['alert' => 0]] + $endpoint);
    $management->save(['name' => 'Healthy receiver'] + $endpoint);
    $delivery = $management->test($id);
    $db->update($storage->deliveries, ['status' => 'failed'], ['delivery_id = ?' => $delivery]);
    foreach ([$id, $ignored] as $endpointId) {
        $db->update($storage->endpoints, ['blocked_until' => gmdate('Y-m-d H:i:s', time() + 300)], [
            'endpoint_id = ?' => $endpointId,
        ]);
    }
    $reset = static function () use ($db, $storage, $id): void {
        $db->update($storage->endpoints, ['last_alert' => null], ['endpoint_id = ?' => $id]);
    };

    $before = $noticeCount();
    $monitor->notify();
    $check(!$capture->messages && $noticeCount() === $before + 1, 'default inbox-only alert');
    $reset();
    $cfg->values['kramkit_webhooks/alerts/email_enabled'] = '1';
    $cfg->values['kramkit_webhooks/alerts/recipient_email'] = "notify@example.org\r\nBcc:other@example.org";
    $monitor->notify();
    $check(!$capture->messages && $noticeCount() === $before + 2, 'invalid recipient preserves inbox');
    $reset();
    $cfg->values['kramkit_webhooks/alerts/recipient_email'] = 'notify@example.org';
    $monitor->notify();
    $monitor->notify();
    $check(count($capture->messages) === 1 && $noticeCount() === $before + 3, 'shared cooldown and alert policy');
    [$message] = $capture->messages;
    $check(
        count($message->getTo()) === 1
            && $message->getTo()[0]->getEmail() === 'notify@example.org'
            && $message->getFrom()[0]->getEmail() === 'sender@example.org'
            && !$message->getCc() && !$message->getBcc(),
        'single recipient and configured sender'
    );
    $rendered = quoted_printable_decode($message->getBodyText());
    $check(
        str_contains($message->getSubject(), 'endpoint #' . $id)
            && str_contains($rendered, 'Endpoint #' . $id)
            && str_contains($rendered, 'Automatic pause')
            && str_contains($rendered, '1 failed deliveries')
            && str_contains($rendered, 'KramKit Webhooks in Magento Admin')
            && !str_contains($rendered, '{{'),
        'rendered health metadata and navigation'
    );
    foreach (['name', 'url', 'secret', 'bearer'] as $field) {
        $check(!str_contains($message->getSubject() . $rendered, $endpoint[$field]), 'email omits endpoint ' . $field);
    }
    $check(
        !str_contains($rendered, 'Test delivery from KramKit Webhooks') && !str_contains($rendered, $delivery),
        'email omits delivery identifiers and payloads'
    );
    $reset();
    $capture->fail = true;
    $monitor->notify();
    $monitor->notify();
    $check(
        count($capture->messages) === 2 && $noticeCount() === $before + 4,
        'send failure preserves inbox and cooldown'
    );
    $check(
        count($logger->warnings) === 2
            && $logger->warnings[1][1] === ['endpoint_id' => $id]
            && !str_contains($logger->warnings[1][0], 'sensitive-transport-diagnostics'),
        'safe warning on send failure'
    );
} finally {
    $db->rollBack();
}
fwrite(STDOUT, $checks . " alert checks passed.\n");
