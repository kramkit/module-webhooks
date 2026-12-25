<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Http;

use KramKit\Webhooks\Model\Http\AuthConfig;
use KramKit\Webhooks\Model\Http\EndpointPolicy;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuthConfigTest extends TestCase
{
    public function testKeepsAndClearsLegacyTokensAndDropsCredentialsFromOtherModes(): void
    {
        $auth = new AuthConfig(new EndpointPolicy());
        $prior = ['url' => 'https://example.org', 'secret' => 'original-signing-secret', 'bearer' => 'old-token'];
        $kept = $auth->merge(['bearer' => ''], $prior, false);
        self::assertSame(['auth_type' => 'bearer', 'bearer' => 'old-token', 'custom_headers' => []], $kept);
        self::assertSame('none', $auth->merge(['clear_bearer' => '1'], $prior, true)['auth_type']);

        $basic = $auth->merge([
            'auth_type' => 'basic', 'basic_username' => 'Entrepôt 東京', 'basic_password' => 'secret:password',
        ], $prior, true);
        self::assertSame('', $basic['bearer']);
        self::assertSame('Entrepôt 東京', $basic['basic_username']);
        self::assertSame($basic, $auth->merge(['auth_type' => 'basic', 'basic_password' => ''], $basic, false));
        self::assertSame([
            'auth_type' => 'basic',
            'has_bearer' => false,
            'oauth_client_auth' => 'client_secret_basic',
            'header_count' => 0,
        ], $auth->summary($basic));
    }

    public function testRetainsOrRemovesWriteOnlyCustomHeadersByRow(): void
    {
        $auth = new AuthConfig(new EndpointPolicy());
        $prior = $auth->merge([
            'custom_headers' => '[{"name":"x-first","value":"one"},{"name":"x-second","value":"two"}]',
        ], [], false);
        $next = $auth->merge(['custom_headers' => [
            ['name' => '', 'value' => '', 'remove' => '1'],
            ['name' => '', 'value' => 'new'],
            ['name' => '', 'value' => ''],
        ]], $prior, false);
        self::assertSame([['name' => 'x-second', 'value' => 'new']], $next['custom_headers']);
        self::assertSame(1, $auth->summary($next)['header_count']);
    }

    #[DataProvider('blockedUpdates')]
    public function testRejectsUnsafeUpdates(array $input, array $prior, bool $urlChanged): void
    {
        $this->expectException(LocalizedException::class);
        (new AuthConfig(new EndpointPolicy()))->merge($input, $prior, $urlChanged);
    }

    public static function blockedUpdates(): iterable
    {
        yield 'legacy bearer sent to new URL' => [[], ['bearer' => 'old-token'], true];
        yield 'same old token submitted under a custom header' => [[
            'auth_type' => 'none', 'custom_headers' => [['name' => 'X-Receiver', 'value' => 'old-token']],
        ], ['bearer' => 'old-token'], true];
        yield 'basic username delimiter' => [[
            'auth_type' => 'basic', 'basic_username' => 'user:admin', 'basic_password' => 'password',
        ], [], false];
        yield 'changed API key header' => [[
            'api_key_header' => 'New-Api-Key',
        ], ['auth_type' => 'api_key', 'api_key_header' => 'Api-Key', 'api_key' => 'secret-value'], false];
        yield 'duplicate API key header case' => [[
            'auth_type' => 'api_key', 'api_key_header' => 'Api-Key', 'api_key' => 'new-value',
            'custom_headers' => [['name' => 'aPi-kEy', 'value' => 'duplicate']],
        ], [], false];
        yield 'malformed custom JSON' => [['custom_headers' => '[{"name":'], [], false];
        $blockedHeaders = [
            'AuthorIZation', 'HoST', 'X_Forwarded_For', 'Transfer-Encoding', 'X-KramKit-Signature',
            'Idempotency-Key', 'Proxy-Authorization', 'x-http-method-override', 'Cookie', 'X-Original-URL',
        ];
        foreach ($blockedHeaders as $header) {
            yield $header => [['custom_headers' => [['name' => $header, 'value' => 'value']]], [], false];
        }
        yield 'header splitting' => [['custom_headers' => [['name' => 'X-Custom', 'value' => "a\r\nb"]]], [], false];
        $oauth = [
            'auth_type' => 'oauth2', 'oauth_token_url' => 'https://auth.example.org/token',
            'oauth_client_id' => 'client', 'oauth_client_secret' => 'secret',
        ];
        yield 'reuses secret at a different token endpoint' => [
            ['oauth_token_url' => 'https://different.example.org/token'], $oauth, false,
        ];
        yield 'changes client identity with old secret' => [['oauth_client_id' => 'another-client'], $oauth, false];
        yield 'OAuth token URL excludes credentials and redirects' => [
            ['oauth_token_url' => 'https://user@auth.example.org/token'] + $oauth, [], false,
        ];
    }
}
