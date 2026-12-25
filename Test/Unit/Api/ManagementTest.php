<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Api;

use KramKit\Webhooks\Api\Data\Delivery;
use KramKit\Webhooks\Api\Data\EndpointInputInterface;
use KramKit\Webhooks\Api\ManagementInterface;
use KramKit\Webhooks\Model\Api\Access;
use KramKit\Webhooks\Model\Api\EndpointInput;
use KramKit\Webhooks\Model\Api\Management;
use KramKit\Webhooks\Model\Management as WebhookManagement;
use Laminas\Code\Reflection\MethodReflection;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Reflection\TypeProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ManagementTest extends TestCase
{
    #[DataProvider('deniedIdentities')]
    public function testRejectsUnprivilegedActorsBeforeReadingRecords(
        int $userType,
        int $id,
        string $area,
        bool $allowed
    ): void {
        $webhooks = $this->createMock(WebhookManagement::class);
        $webhooks->expects(self::never())->method('endpoints');
        $api = new Management($webhooks, $this->access($userType, $id, $area, $allowed));
        $this->expectException(AuthorizationException::class);
        $api->endpoints();
    }

    public static function deniedIdentities(): iterable
    {
        yield 'guest' => [UserContextInterface::USER_TYPE_GUEST, 0, Area::AREA_WEBAPI_REST, true];
        yield 'customer' => [UserContextInterface::USER_TYPE_CUSTOMER, 12, Area::AREA_WEBAPI_REST, true];
        yield 'admin without view' => [UserContextInterface::USER_TYPE_ADMIN, 12, Area::AREA_WEBAPI_REST, false];
        yield 'admin without identity' => [UserContextInterface::USER_TYPE_ADMIN, 0, Area::AREA_WEBAPI_REST, true];
        yield 'integration over GraphQL' => [UserContextInterface::USER_TYPE_INTEGRATION, 12, Area::AREA_GRAPHQL, true];
        yield 'SOAP' => [UserContextInterface::USER_TYPE_ADMIN, 12, Area::AREA_WEBAPI_SOAP, true];
    }

    public function testEndpointAndDeliveryOutputContainsOnlyListedMetadata(): void
    {
        $webhooks = $this->createMock(WebhookManagement::class);
        $webhooks->expects(self::once())->method('endpoints')->willReturn([[
            'endpoint_id' => 1, 'name' => 'Example', 'host' => 'receiver.example.org', 'topics' => ['order.created'],
            'enabled' => 1, 'connection' => 'encrypted',
            'url' => 'https://receiver.example.org/private', 'bearer' => 'private-token',
        ]]);
        $webhooks->expects(self::once())->method('history')->with(1, 'failed', 2)->willReturn([
            'total' => 1,
            'items' => [[
                'id' => '4294967297', 'delivery_id' => 'example-id',
                'topic' => 'order.created', 'payload' => 'private-payload',
            ]],
        ]);
        $api = new Management($webhooks, $this->access(UserContextInterface::USER_TYPE_INTEGRATION));
        $endpoint = $api->endpoints()[0]->__toArray();
        self::assertSame('receiver.example.org', $endpoint['host']);
        self::assertTrue($endpoint['enabled']);
        foreach (['connection', 'url', 'bearer', 'auth'] as $field) {
            self::assertArrayNotHasKey($field, $endpoint);
        }
        $history = $api->history(1, 'failed', 2)->__toArray();
        self::assertSame('4294967297', $history['items'][0]['id']);
        self::assertArrayNotHasKey('payload', $history['items'][0]);
    }

    public function testSaveCreatesTheDomainInputAndDoesNotExposeItsCredentials(): void
    {
        $webhooks = $this->createMock(WebhookManagement::class);
        $webhooks->expects(self::once())->method('save')->with([
            'name' => 'Store events', 'topics' => ['order.created'], 'endpoint_id' => 123, 'revision' => 4,
            'store_id' => 0, 'enabled' => 1, 'url' => 'https://receiver.example.org/hook', 'bearer' => 'fixture-token',
        ])->willReturn(123);
        $api = new Management($webhooks, $this->access());
        $input = new EndpointInput();
        $input->setEndpointId(123);
        $input->setRevision(4);
        $input->setName('Store events');
        $input->setTopics(['order.created']);
        $input->setEnabled(true);
        $input->setConfigurationJson('{"url":"https://receiver.example.org/hook","bearer":"fixture-token"}');
        self::assertSame(123, $api->save($input));
    }

    public function testRejectsUnknownFieldsAndRedactsUnexpectedSaveFailures(): void
    {
        $webhooks = $this->createMock(WebhookManagement::class);
        $webhooks->expects(self::once())->method('save')->willThrowException(new \RuntimeException('fixture-token'));
        $api = new Management($webhooks, $this->access());
        try {
            $api->save(new EndpointInput(['configuration_json' => '{"name":"override"}']));
            self::fail('An unknown configuration field was accepted.');
        } catch (InputException $failure) {
            self::assertStringNotContainsString('override', $failure->getMessage());
        }

        $this->expectExceptionMessage('The webhook endpoint could not be saved.');
        $api->save(new EndpointInput(['configuration_json' => '{"bearer":"fixture-token"}']));
    }

    public function testMagentoRestReflectionSeesTheEndpointInputAndDeliveryTypes(): void
    {
        $processor = new TypeProcessor();
        $output = new MethodReflection(ManagementInterface::class, 'delivery');
        self::assertSame(Delivery::class, ltrim($processor->getGetterReturnType($output)['type'], '\\'));
        $input = new MethodReflection(ManagementInterface::class, 'save');
        $parameterType = $processor->getParamType($input->getParameters()[0]);
        self::assertSame(EndpointInputInterface::class, ltrim($parameterType, '\\'));
        $topics = new MethodReflection(EndpointInput::class, 'getTopics');
        self::assertSame('string[]', $processor->getGetterReturnType($topics)['type']);
    }

    private function access(
        int $type = UserContextInterface::USER_TYPE_ADMIN,
        int $id = 4,
        string $area = Area::AREA_WEBAPI_REST,
        bool $allowed = true
    ): Access {
        $context = $this->createStub(UserContextInterface::class);
        $context->method('getUserType')->willReturn($type);
        $context->method('getUserId')->willReturn($id);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn($allowed);
        $state = $this->createStub(State::class);
        $state->method('getAreaCode')->willReturn($area);
        return new Access($context, $authorization, $state);
    }
}
