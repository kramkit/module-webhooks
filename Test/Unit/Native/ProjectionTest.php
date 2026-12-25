<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Native;

use KramKit\Webhooks\Model\Native\Projection;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ProjectionTest extends TestCase
{
    public function testProjectsDeclaredScalarsFromMagentoObjectsAndArrays(): void
    {
        $projection = new Projection();
        $compiled = $projection->compile(
            " \t\r\nsku = product.sku : string\r\nqty=items.0.qty:number\n"
            . "quantity = product.availableQty : integer\rdisabled = product.disabled : boolean\n"
            . "optional = items.0.backorder : boolean?",
            ' product.storeId '
        );

        $product = new class ([
            'storeId' => '12',
            'sku' => 'Échantillon-東京',
            'availableQty' => '-2',
            'disabled' => '0',
            'passwordHash' => 'private',
        ]) extends DataObject {
            /**
             * Fail if a model method or magic getter is called during projection.
             *
             * @param mixed $key
             * @param mixed $index
             * @return never
             */
            public function getData($key = '', $index = null): never
            {
                throw new \LogicException('Model methods are not part of the projection.');
            }
        };
        $event = ['product' => $product, 'items' => [['qty' => '2.5000', 'order' => ['note' => 'Private']]]];
        self::assertSame([
            'store_id' => 12,
            'data' => [
                'sku' => 'Échantillon-東京',
                'qty' => 2.5,
                'quantity' => -2,
                'disabled' => false,
            ],
        ], $projection->project($compiled, $event));
        self::assertSame([
            'sku' => 'Example', 'qty' => 1.5, 'quantity' => 1, 'disabled' => true, 'optional' => true,
        ], $projection->sample($compiled));
    }

    public function testPreservesZeroFalseAndBlankStrings(): void
    {
        $projection = new Projection();
        $compiled = $projection->compile(
            "qty=payload.items.0.qty:integer\nordered=data.stock.ordered:number\n"
            . "sku=product.sku:string\nactive=context.active:boolean",
            ''
        );

        self::assertSame([
            'store_id' => 0,
            'data' => ['qty' => 0, 'ordered' => 0.0, 'sku' => '', 'active' => false],
        ], $projection->project($compiled, [
            'payload' => ['items' => [['qty' => '0']]],
            'data' => ['stock' => ['ordered' => 0]],
            'product' => new DataObject(['sku' => '']),
            'context' => ['active' => false],
        ]));
    }

    public function testRejectsMissingRequiredPathsAndEmptyOptionalProjection(): void
    {
        $projection = new Projection();
        self::assertNull($projection->project($projection->compile('sku=product.sku:string', ''), []));
        self::assertNull($projection->project($projection->compile('sku=product.sku:string?', ''), []));
        self::assertNull($projection->project($projection->compile('sku=product.sku:string?', ''), [
            'product' => new DataObject([]),
        ]));
    }

    public function testDoesNotReadAnUninitializedPhpLazyObject(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('Native lazy objects require PHP 8.4 or later.');
        }
        $class = new ReflectionClass(DataObject::class);
        $product = $class->newLazyGhost(static function (): never {
            throw new \LogicException('Projection must not initialize lazy objects.');
        });
        $projection = new Projection();
        $compiled = $projection->compile('sku=product.sku:string', '');
        self::assertNull($projection->project($compiled, ['product' => $product]));
        self::assertTrue($class->isUninitializedLazyObject($product));
    }

    public function testDistinguishesAbsentPathsFromNullOrMalformedOptionalValues(): void
    {
        $projection = new Projection();
        $compiled = $projection->compile("sku=product.sku:string\nqty=stock.qty:number?", '');
        $data = ['product' => ['sku' => 'P1']];

        self::assertSame(['store_id' => 0, 'data' => ['sku' => 'P1']], $projection->project($compiled, $data));
        self::assertNull($projection->project($compiled, $data + ['stock' => ['qty' => null]]));
        self::assertNull($projection->project($compiled, $data + ['stock' => new DataObject(['qty' => null])]));
        self::assertNull($projection->project($compiled, $data + ['stock' => 'wrong container']));
        self::assertNull($projection->project($compiled, $data + ['stock' => null]));
    }

    public function testProjectsTheMaximumFieldsAndTheDeepestSupportedPath(): void
    {
        $projection = new Projection();
        $lines = [];
        $data = [];
        for ($i = 1; $i < 24; $i++) {
            $lines[] = "value_$i=value_$i:integer";
            $data["value_$i"] = $i;
        }
        $lines[] = 'last=items.0.stock.availability.nested.qty:integer';
        $data['items'][0]['stock']['availability']['nested']['qty'] = 24;
        $fields = $projection->project($projection->compile(implode("\n", $lines), ''), $data)['data'];
        self::assertCount(24, $fields);
        self::assertSame(24, $fields['last']);
    }

    public function testAcceptsMaximumStringAndSafeIntegerBoundaries(): void
    {
        $projection = new Projection();
        $compiled = $projection->compile("sku=product.sku:string\nqty=product.qty:integer", 'product.store_id');
        $sku = str_repeat('é', 512);
        self::assertSame(
            ['store_id' => 65535, 'data' => ['sku' => $sku, 'qty' => -9007199254740991]],
            $projection->project($compiled, ['product' => [
                'sku' => $sku, 'qty' => '-9007199254740991', 'store_id' => '65535',
            ]])
        );
    }

    /**
     * @param string $mapping
     * @param string $storePath
     */
    #[DataProvider('invalidMappings')]
    public function testRejectsMalformedOrSensitiveDeclarations(string $mapping, string $storePath = ''): void
    {
        $this->expectException(LocalizedException::class);
        (new Projection())->compile($mapping, $storePath);
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function invalidMappings(): iterable
    {
        yield 'empty' => [' '];
        yield 'oversized' => [str_repeat(' ', 16385)];
        yield 'too many fields' => [
            implode("\n", array_map(static fn (int $i): string => "v_$i=sku:string", range(0, 24))),
        ];
        yield 'duplicated alias' => ["sku=product.sku:string\nsku=order.id:integer"];
        yield 'uppercase alias' => ['SKU=product.sku:string'];
        yield 'malformed alias' => ['my-sku=product.sku:string'];
        yield 'blank path' => ['sku= :string'];
        yield 'empty segment' => ['sku=items..sku:string'];
        yield 'method syntax' => ['sku=product.getSku():string'];
        yield 'path quoting' => ['sku=product."sku":string'];
        yield 'wildcard' => ['sku=items.*.sku:string'];
        yield 'index syntax' => ['sku=items[0].sku:string'];
        yield 'negative index' => ['sku=items.-1.sku:string'];
        yield 'padded index' => ['sku=items.01.sku:string'];
        yield 'overdepth' => ['sku=a.b.c.d.e.f.sku:string'];
        yield 'invalid type' => ['sku=product.sku:object'];
        yield 'trailing expression' => ['sku=product.sku:string? or 1'];
        yield 'control' => ["sku=product.sku:string\0"];
        yield 'PHP superglobal' => ['sku=_GET.sku:string'];
        yield 'prototype' => ['sku=constructor.sku:string'];
        yield 'global state' => ['sku=GLOBALS.sku:string'];
        yield 'request key' => ['sku=request.sku:string'];
        yield 'raw payload' => ['sku=product.payload:string'];
        yield 'credentials alias' => ['api_key=product.sku:string'];
        yield 'authorization alias' => ['authorization_flag=product.sku:string'];
        yield 'misleading alias' => ['sku=product.accessToken:string'];
        yield 'embedded private key' => ['sku=product.private_key.sku:string'];
        yield 'personal data' => ['sku=order.shippingAddress.id:string'];
        yield 'PII with compact spelling' => ['sku=order.customerEmail:string'];
        yield 'card reference' => ['sku=paymentDetails.token:string'];
        yield 'store path with method' => ['sku=product.sku:string', 'product.getStoreId()'];
        yield 'store path is sensitive' => ['sku=product.sku:string', 'session.store_id'];
    }

    /**
     * @param string $type
     * @param mixed $value
     */
    #[DataProvider('invalidScalars')]
    public function testRejectsMalformedScalarsWithoutReturningPartialData(string $type, mixed $value): void
    {
        $projection = new Projection();
        $compiled = $projection->compile("sku=product.sku:string\nvalue=product.value:$type?", '');
        self::assertNull($projection->project($compiled, ['product' => ['sku' => 'P1', 'value' => $value]]));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidScalars(): iterable
    {
        yield 'large string' => ['string', str_repeat('x', 1025)];
        yield 'invalid UTF-8' => ['string', "\xC3\x28"];
        yield 'ASCII control' => ['string', "x\n"];
        yield 'Unicode control' => ['string', "x\u{0085}"];
        yield 'numeric instead of a string' => ['string', 1];
        yield 'array instead of a string' => ['string', ['value']];
        yield 'object instead of a string' => ['string', new class () {
            /**
             * Fail if an arbitrary object is converted to a string.
             *
             * @return never
             */
            public function __toString(): string
            {
                throw new \LogicException('Objects are not part of the projection.');
            }
        }];
        yield 'padded integer' => ['integer', '01'];
        yield 'overflow integer' => ['integer', '9007199254740992'];
        yield 'underflow integer' => ['integer', -9007199254740992];
        yield 'scientific integer' => ['integer', '1e2'];
        yield 'integer as a float' => ['integer', 1.0];
        yield 'decimal integer' => ['integer', '1.00'];
        yield 'negative zero integer' => ['integer', '-0'];
        yield 'whitespace on number' => ['number', '1 '];
        yield 'exponent number' => ['number', '1e-7'];
        yield 'positive sign on number' => ['number', '+1'];
        yield 'NaN' => ['number', NAN];
        yield 'infinity' => ['number', INF];
        yield 'overflow number' => ['number', '9007199254740992.5'];
        yield 'text boolean' => ['boolean', 'false'];
        yield 'decimal boolean' => ['boolean', 1.0];
        yield 'wrong integer boolean' => ['boolean', 2];
    }

    /**
     * @param mixed $value
     */
    #[DataProvider('invalidStores')]
    public function testInvalidStoreNeverFallsBackToGlobal(mixed $value): void
    {
        $projection = new Projection();
        $compiled = $projection->compile('sku=product.sku:string', 'product.store_id');
        self::assertNull($projection->project($compiled, ['product' => ['sku' => 'P1', 'store_id' => $value]]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidStores(): iterable
    {
        yield 'missing' => [null];
        yield 'non-store ID' => [0];
        yield 'negative store ID' => ['-1'];
        yield 'overflow store ID' => [65536];
        yield 'boolean' => [true];
        yield 'float' => [1.0];
        yield 'padded store ID' => ['01'];
        yield 'surrounding whitespace' => [' 1'];
        yield 'store object' => [new DataObject(['id' => 1])];
    }
}
