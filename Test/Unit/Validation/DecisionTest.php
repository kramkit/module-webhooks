<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Validation;

use KramKit\Webhooks\Model\Validation\Decision;
use PHPUnit\Framework\TestCase;

class DecisionTest extends TestCase
{
    public function testOnlyTheCurrentRequestCanBeApproved(): void
    {
        $decision = new Decision();
        $ok = ['status' => 200, 'error' => ''];
        $allow = '{"decision":"allow","request_id":"abc"}';
        self::assertSame('allow', $decision->parse($ok + ['body' => $allow], 'abc'));
        self::assertSame('invalid_response', $decision->parse($ok + ['body' => $allow], 'other'));
        foreach ([
            '', 'null', '[]', '{', '{"decision":true,"request_id":"abc"}',
            '{"request_id":"abc","decision":"deny","decision":"allow"}',
            '{"decision":"allow","request_id":"abc","request_id":"abc"}',
            '{"decision":"allow","request_id":"abc","message":"private"}',
            '{"decision":"deny","request_id":"abc","code":"<script>"}',
            '{"decision":"allow","request_id":"abc","code":"stock"}',
            '{"decision":"allow","request_id":["abc"]}', '{"decision":"deny"}',
            '{"decision":"approve","request_id":"abc"}', str_repeat(' ', 4096) . $allow,
        ] as $body) {
            self::assertSame('invalid_response', $decision->parse($ok + ['body' => $body], 'abc'));
        }
        foreach ([201, 204, 302, 400, 403, 429, 500] as $status) {
            self::assertSame('http_error', $decision->parse(['status' => $status, 'body' => $allow], 'abc'));
        }
        self::assertSame('timeout', $decision->parse(['status' => 200, 'error' => 'timeout', 'body' => $allow], 'abc'));
    }

    public function testAReceiverDenialIsBindingInBothEnforcementModes(): void
    {
        $decision = new Decision();
        foreach (['policy', 'limit', 'stock', 'region'] as $code) {
            $data = ['request_id' => 'abc', 'decision' => 'deny', 'code' => $code];
            $response = ['status' => 200, 'body' => json_encode($data, JSON_THROW_ON_ERROR)];
            self::assertSame($code, $decision->parse($response, 'abc'));
            self::assertSame('deny', $decision->outcome('open', $code));
            self::assertSame('deny', $decision->outcome('closed', $code));
            self::assertSame('would_deny', $decision->outcome('observe', $code));
        }
        self::assertSame('policy', $decision->parse([
            'status' => 200, 'body' => '{"decision":"deny","request_id":"abc"}',
        ], 'abc'));
        self::assertSame('observe_error', $decision->outcome('observe', 'network_error'));
        self::assertSame('fail_closed', $decision->outcome('closed', 'invalid_response'));
        self::assertSame('fail_open', $decision->outcome('open', 'invalid_response'));
    }
}
