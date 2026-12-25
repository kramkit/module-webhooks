<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Queue;

use KramKit\Webhooks\Model\EndpointEditor;
use KramKit\Webhooks\Model\Http\Sender;
use KramKit\Webhooks\Model\Queue;
use KramKit\Webhooks\Model\Worker;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\TestCase;

class WorkerTest extends TestCase
{
    public function testConnectionReuseEndsOnRotationAndAtTheEndOfEachRun(): void
    {
        $queue = $this->createMock(Queue::class);
        $editor = $this->createMock(EndpointEditor::class);
        $crypt = $this->createStub(EncryptorInterface::class);
        $sender = $this->createMock(Sender::class);
        $job = ['delivery_id' => 'test', 'topic' => 'webhook.test', 'payload' => 'encrypted'];
        $first = ['connection' => 'original'] + $job;
        $rotated = ['connection' => 'rotated'] + $job;
        $queue->expects(self::exactly(4))->method('claim')->willReturn($first, $first, $rotated, $rotated);
        $queue->expects(self::exactly(4))->method('finish')->willReturn(true);
        $editor->expects(self::exactly(3))->method('decode')
            ->willReturnCallback(static fn (string $value): array => ['key' => $value]);
        $body = '{ "message": "Café 東京" }';
        $crypt->method('decrypt')->willReturn($body);
        $sent = [];
        $sender->expects(self::exactly(4))->method('sendConfigured')->willReturnCallback(
            static function (array $config, string $id, string $topic, string $bytes) use (&$sent, $body): array {
                self::assertSame($body, $bytes);
                $sent[] = $config['key'];
                return ['status' => 204, 'error' => '', 'retry_after' => 0];
            }
        );
        $worker = new Worker($queue, $editor, $crypt, $sender);
        self::assertSame(3, $worker->run(3));
        self::assertSame(1, $worker->run(1));
        self::assertSame(['original', 'original', 'rotated', 'rotated'], $sent);
    }

    public function testInvalidJsonIsNeverSent(): void
    {
        $queue = $this->createMock(Queue::class);
        $editor = $this->createStub(EndpointEditor::class);
        $crypt = $this->createStub(EncryptorInterface::class);
        $sender = $this->createMock(Sender::class);
        $job = ['connection' => 'original', 'delivery_id' => 'test', 'topic' => 'webhook.test', 'payload' => 'body'];
        $queue->method('claim')->willReturn($job);
        $editor->method('decode')->willReturn(['key' => 'test']);
        $crypt->method('decrypt')->willReturn('{"missing":', str_repeat('[', 140) . str_repeat(']', 140));
        $sender->expects(self::never())->method('sendConfigured');
        $queue->expects(self::exactly(2))->method('finish')->with(
            $job,
            ['status' => 0, 'error' => 'invalid_json', 'retry_after' => 0],
            self::isInt()
        )->willReturn(true);
        self::assertSame(2, (new Worker($queue, $editor, $crypt, $sender))->run(2));
    }
}
