<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Test\Unit\Design;

use KramKit\Webhooks\Model\Design\Designer;
use KramKit\Webhooks\Model\Design\Fields;
use KramKit\Webhooks\Model\Design\Mapping;
use KramKit\Webhooks\Model\Design\Recipes;
use KramKit\Webhooks\Model\Design\Rules;
use KramKit\Webhooks\Model\Event\Catalog;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DesignerTest extends TestCase
{
    public function testNestedRulesEvaluateAmountsAndIndependentLineValues(): void
    {
        $catalog = new Catalog();
        $designer = $this->designer($catalog);
        $definition = $designer->normalize(['rules' => ['type' => 'all', 'children' => [
            self::condition('data.grand_total', 'gte', '38.80'),
            self::condition('data.items.*.sku', 'starts', 'DEMO-'),
            self::condition('data.items.*.category_ids', 'in', [18, 50]),
            ['type' => 'any', 'children' => [
                self::condition('data.country_id', 'eq', 'NL'),
                self::condition('data.country_id', 'eq', 'FR'),
            ]],
        ]]], ['order.created']);

        $order = $catalog->sample('order.created');
        self::assertTrue($designer->evaluate($definition, 'order.created', 1, $order)['matched']);
        $order['grand_total'] = '38.79';
        self::assertSame('conditions', $designer->evaluate($definition, 'order.created', 1, $order)['reason']);
        $order['grand_total'] = '38.80';
        $order['country_id'] = null;
        self::assertFalse($designer->evaluate($definition, 'order.created', 1, $order)['matched']);
        $order['country_id'] = 'FR';
        $order['items'][0]['category_ids'] = [];
        $order['items'][] = ['sku' => 'ANOTHER', 'category_ids' => [18]];
        self::assertTrue($designer->evaluate($definition, 'order.created', 1, $order)['matched']);
    }

    public function testSimulationExplainsNestedConditionsWithoutReturningValues(): void
    {
        $catalog = new Catalog();
        $designer = $this->designer($catalog);
        $design = $designer->normalize(['rules' => ['type' => 'any', 'children' => [
            self::condition('data.country_id', 'eq', 'NEVER_ECHO'),
            self::condition('data.status', 'eq', 'processing'),
        ]]], ['order.created']);
        $result = $designer->evaluate($design, 'order.created', 1, $catalog->sample('order.created'), [], true);
        self::assertSame([true, false, true], array_column($result['checks'], 'matched'));
        self::assertSame(['1', '1.1', '1.2'], array_column($result['checks'], 'position'));
        self::assertStringNotContainsString('NEVER_ECHO', json_encode($result['checks'], JSON_THROW_ON_ERROR));
        self::assertSame([], $designer->evaluate($design, 'order.created', 1, [])['checks']);
    }

    public function testNegationRequiresAValueAndChecksEveryLine(): void
    {
        $catalog = new Catalog();
        $designer = $this->designer($catalog);
        $definition = $designer->normalize([
            'rules' => self::condition('data.items.*.sku', 'not_in', ['CUP', 'MUG']),
        ], ['order.created']);
        foreach ([
            [[], false],
            [[['sku' => 'BOTTLE']], true],
            [[['sku' => 'BOTTLE'], ['sku' => 'CUP']], false],
            [[['sku' => null]], false],
        ] as [$items, $expected]) {
            $result = $designer->evaluate($definition, 'order.created', 1, ['items' => $items]);
            self::assertSame($expected, $result['matched']);
        }
    }

    public function testSharedStatusRuleUsesTheSameComparisonTypeForAllSubscriptions(): void
    {
        $catalog = new Catalog();
        $designer = $this->designer($catalog);
        $definition = $designer->normalize([
            'rules' => self::condition('data.status', 'eq', 'processing'),
        ], ['order.created', 'stock.updated']);
        self::assertTrue($designer->evaluate($definition, 'order.created', 1, ['status' => 'processing'])['matched']);
        self::assertFalse($designer->evaluate($definition, 'stock.updated', 1, ['status' => 0])['matched']);
    }

    public function testNestedMappingUsesTypedDataAndProtectsPrivateValuesBeforeRendering(): void
    {
        $catalog = new Catalog();
        $designer = $this->designer($catalog);
        $mapping = self::object([
            'order' => self::object([
                'number' => self::field('data.increment_id'),
                'customer' => self::field('data.customer_id'),
                'country' => self::field('data.country_id'),
                'at' => self::field('occurred_at'),
            ]),
            'items' => ['type' => 'each', 'field' => 'data.items', 'item' => self::object([
                'sku' => self::field('data.items.*.sku'),
                'quantity' => self::field('data.items.*.qty'),
                'category_ids' => self::field('data.items.*.category_ids'),
                'note' => ['type' => 'literal', 'value' => 'Café 東京'],
            ])],
            'narration' => ['type' => 'text', 'parts' => [
                ['type' => 'literal', 'value' => 'Customer '],
                self::field('data.customer_id'),
                self::field('data.country_id'),
            ]],
        ]);
        $design = $designer->normalize([
            'mapping' => $mapping,
            'privacy' => ['data.country_id' => 'omit', 'data.items.*.category_ids' => 'mask'],
        ], ['order.created']);
        $order = $catalog->sample('order.created') + ['billing_address' => ['street' => 'Private street']];
        $order['items'][0]['forbidden'] = 'Not declared';
        $result = $designer->evaluate($design, 'order.created', 1, $order, ['occurred_at' => '2026-01-23T12:00:00Z']);
        self::assertTrue($result['matched']);
        self::assertSame([
            'number' => '000001042', 'customer' => '[redacted]', 'at' => '2026-01-23T12:00:00Z',
        ], (array)$result['payload']['order']);
        self::assertSame([
            'sku' => 'DEMO-MUG', 'quantity' => 2.0, 'category_ids' => '[redacted]', 'note' => 'Café 東京',
        ], (array)$result['payload']['items'][0]);
        self::assertSame('Customer [redacted]', $result['payload']['narration']);
        self::assertArrayNotHasKey('country_id', $result['data']);
        self::assertArrayNotHasKey('billing_address', $result['data']);
        self::assertArrayNotHasKey('forbidden', $result['data']['items'][0]);
    }

    public function testStandardEnvelopeReceivesAllowlistedLegacyInventoryAndMaskedTracking(): void
    {
        $catalog = new Catalog();
        $designer = $this->designer($catalog);
        $legacy = [
            'entity_id' => 85, 'product_id' => 41, 'stock_id' => 1, 'website_id' => 1, 'qty' => null, 'status' => 0,
        ];
        $first = $designer->evaluate([], 'stock.updated', 0, $legacy + ['credentials' => 'Omit']);
        self::assertSame($legacy, $first['data']);
        self::assertNull($first['payload']);
        $second = $designer->evaluate([], 'shipment.tracking_added', 1, $catalog->sample('shipment.tracking_added'));
        self::assertSame('[redacted]', $second['data']['tracking_number']);
    }

    public function testAllRecipesProduceValidObjectsForTheirSampleTopics(): void
    {
        $catalog = new Catalog();
        $designer = $this->designer($catalog);
        $recipes = (new Recipes())->all();
        self::assertGreaterThanOrEqual(20, count($recipes));
        $results = [];
        foreach ($recipes as $key => $recipe) {
            $topic = $recipe['topic'];
            $design = $designer->normalize(['mapping' => $recipe['mapping']], [$topic]);
            $evaluation = $designer->evaluate($design, $topic, 1, $catalog->sample($topic));
            self::assertTrue($evaluation['matched'], $key);
            self::assertNotEmpty($evaluation['payload'], $key);
            $results[$key] = $evaluation['payload'];
        }
        self::assertSame('Magento order 000001042 received (EUR 38.80).', $results['slack']['text']);
        self::assertFalse($results['slack']['mrkdwn']);
        self::assertSame('REPLACE_CHAT_ID', $results['telegram']['chat_id']);
        self::assertSame([], $results['discord']['allowed_mentions']->parse);
        self::assertSame('application/vnd.microsoft.card.adaptive', $results['teams']['attachments'][0]->contentType);
        self::assertSame('TextBlock', $results['teams']['attachments'][0]->content->body[0]->type);
        self::assertSame('DEMO-MUG', $results['n8n']['lines'][0]->sku);
    }

    public function testEverySampleHasASanitizedSnapshot(): void
    {
        $catalog = new Catalog();
        $designer = $this->designer($catalog);
        foreach ($catalog->topics() as $topic => $label) {
            $sample = $catalog->sample($topic);
            $result = $designer->evaluate([], $topic, 1, $sample);
            self::assertSame(array_keys($sample), array_keys($result['data']), $label);
            self::assertTrue($result['matched'], $label);
        }
    }

    #[DataProvider('invalidDesigns')]
    public function testRejectsMalformedOrUnavailableNodes(array $design): void
    {
        $this->expectException(LocalizedException::class);
        $this->designer(new Catalog())->normalize($design, ['order.created']);
    }

    public static function invalidDesigns(): iterable
    {
        yield 'invalid group' => [['rules' => ['type' => 'all', 'children' => []]]];
        yield 'unknown rule field' => [['rules' => self::condition('data.secret_token', 'eq', 'secret')]];
        yield 'private rule field' => [['rules' => self::condition('data.customer_id', 'eq', 27)]];
        yield 'unsupported condition' => [['rules' => self::condition('data.grand_total', 'contains', '8')]];
        yield 'bad numeric condition' => [['rules' => self::condition('data.grand_total', 'gte', 'amount')]];
        yield 'outside line scope' => [['mapping' => self::object(['item' => self::field('data.items.*.sku')])]];
        yield 'invalid JSON key' => [['mapping' => self::object(['__proto__' => self::field('data.increment_id')])]];
        yield 'unavailable mapping field' => [['mapping' => self::object(['sku' => self::field('data.sku')])]];
        yield 'unknown privacy field' => [['privacy' => ['data.secret_token' => 'omit']]];
    }

    private function designer(Catalog $catalog): Designer
    {
        $fields = new Fields($catalog);
        return new Designer($fields, new Rules($fields), new Mapping($fields));
    }

    private static function condition(string $field, string $operator, mixed $value): array
    {
        return ['type' => 'condition', 'field' => $field, 'operator' => $operator, 'value' => $value];
    }

    private static function object(array $entries): array
    {
        $nodes = [];
        foreach ($entries as $key => $node) {
            $nodes[] = ['key' => $key, 'node' => $node];
        }
        return ['type' => 'object', 'entries' => $nodes];
    }

    private static function field(string $path): array
    {
        return ['type' => 'field', 'field' => $path];
    }
}
