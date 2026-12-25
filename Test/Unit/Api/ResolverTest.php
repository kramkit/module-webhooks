<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Api;

use GraphQL\Language\Parser;
use KramKit\Webhooks\Model\Api\Access;
use KramKit\Webhooks\Model\Api\Management;
use KramKit\Webhooks\Model\Management as WebhookManagement;
use KramKit\Webhooks\Model\Resolver\Management as Resolver;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ResolverTest extends TestCase
{
    #[DataProvider('deniedGraphQlRequests')]
    public function testRejectsGraphQlRequestsBeforeLoadingData(bool $secure, int $type, int $id, bool $allowed): void
    {
        $service = $this->createMock(WebhookManagement::class);
        $service->expects(self::never())->method('topics');
        $resolver = $this->resolver($service, $secure, $allowed);
        $this->expectException(GraphQlAuthorizationException::class);
        $resolver->resolve(
            $this->field('kramkitWebhookTopics'),
            $this->context($type, $id),
            $this->createStub(ResolveInfo::class)
        );
    }

    public static function deniedGraphQlRequests(): iterable
    {
        yield 'plain HTTP' => [false, UserContextInterface::USER_TYPE_ADMIN, 5, true];
        yield 'guest context' => [true, UserContextInterface::USER_TYPE_GUEST, 0, true];
        yield 'customer context' => [true, UserContextInterface::USER_TYPE_CUSTOMER, 5, true];
        yield 'unmatched admin identity' => [true, UserContextInterface::USER_TYPE_ADMIN, 6, true];
        yield 'missing ACL' => [true, UserContextInterface::USER_TYPE_ADMIN, 5, false];
    }

    public function testGraphQlReturnsTypedMetadataForAnAuthorizedAdmin(): void
    {
        $service = $this->createMock(WebhookManagement::class);
        $service->expects(self::once())->method('topics')->willReturn(['order.created' => 'Order created']);
        $resolver = $this->resolver($service, true, true);
        $response = $resolver->resolve(
            $this->field('kramkitWebhookTopics'),
            $this->context(UserContextInterface::USER_TYPE_ADMIN, 5),
            $this->createStub(ResolveInfo::class)
        );
        self::assertSame([['code' => 'order.created', 'label' => 'Order created']], $response);
    }

    public function testEndpointArgumentScopesBothHistoryAndTestDelivery(): void
    {
        $service = $this->createMock(WebhookManagement::class);
        $service->expects(self::once())->method('history')->with(23, 'pending', 1)
            ->willReturn(['items' => [], 'total' => 0]);
        $service->expects(self::once())->method('test')->with(23, 'webhook.test')->willReturn('test-delivery');
        $resolver = $this->resolver($service, true, true);
        $context = $this->context(UserContextInterface::USER_TYPE_ADMIN, 5);
        $info = $this->createStub(ResolveInfo::class);
        $history = $resolver->resolve(
            $this->field('kramkitWebhookHistory'),
            $context,
            $info,
            null,
            ['endpointId' => 23, 'status' => 'pending']
        );
        self::assertSame(0, $history['total']);
        $queued = $resolver->resolve(
            $this->field('kramkitWebhookQueueTest'),
            $context,
            $info,
            null,
            ['endpointId' => 23]
        );
        self::assertSame('test-delivery', $queued);
    }

    public function testGraphQlSchemaParsesAndReadFieldsDisableCaching(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/etc/schema.graphqls');
        $document = Parser::parse($source);
        $queries = $document->definitions[0]->fields;
        self::assertCount(5, $queries);
        $mutations = $document->definitions[1]->fields;
        self::assertSame('endpointId', $queries[2]->arguments[0]->name->value);
        self::assertSame('endpointId', $mutations[1]->arguments[0]->name->value);
        foreach ($queries as $query) {
            self::assertSame('cache', $query->directives[1]->name->value);
            self::assertFalse($query->directives[1]->arguments[0]->value->value);
        }
    }

    private function resolver(WebhookManagement $service, bool $secure, bool $allowed): Resolver
    {
        $request = $this->createStub(Http::class);
        $request->method('isSecure')->willReturn($secure);
        $identity = $this->createStub(UserContextInterface::class);
        $identity->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_ADMIN);
        $identity->method('getUserId')->willReturn(5);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn($allowed);
        $state = $this->createStub(State::class);
        $state->method('getAreaCode')->willReturn(Area::AREA_GRAPHQL);
        $access = new Access($identity, $authorization, $state);
        return new Resolver(new Management($service, $access), $access, $request);
    }

    private function context(int $type, int $id): ContextInterface
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getUserType')->willReturn($type);
        $context->method('getUserId')->willReturn($id);
        return $context;
    }

    private function field(string $name): Field
    {
        $field = $this->createStub(Field::class);
        $field->method('getName')->willReturn($name);
        return $field;
    }
}
