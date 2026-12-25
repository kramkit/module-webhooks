<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Design;

/** Original starter mappings. A recipe never supplies credentials or changes the destination URL. */
class Recipes
{
    /**
     * Get the starter mappings and setup instructions for direct endpoints and workflows.
     *
     * @return array<string, array{label: string, topic: string, help: string, kind: string, mapping: array}>
     */
    public function all(): array
    {
        $order = $this->text(
            'Magento order ',
            'data.increment_id',
            ' received (',
            'data.currency',
            ' ',
            'data.grand_total',
            ').'
        );
        $literal = fn (mixed $value): array => $this->literal($value);
        $field = fn (string $path): array => $this->field($path);
        $object = fn (array $entries): array => $this->object($entries);
        $list = static fn (array $items): array => ['type' => 'array', 'items' => $items];

        $direct = [
            'slack' => ['Slack Incoming Webhook', 'order.created',
                'Create an Incoming Webhook in your Slack app and use its URL. The mapped message uses plain text.',
                ['text' => $order, 'mrkdwn' => $literal(false)]],
            'telegram' => ['Telegram bot message', 'order.created',
                'Use the Telegram Bot API sendMessage HTTPS URL including your bot token. Replace REPLACE_CHAT_ID'
                    . ' with the chat ID or channel username and grant the bot permission to post.',
                ['chat_id' => $literal('REPLACE_CHAT_ID'), 'text' => $order]],
            'discord' => ['Discord channel notification', 'order.created',
                'Create a channel webhook in Discord and use its webhook URL. Automatic mentions are disabled.',
                ['content' => $order, 'allowed_mentions' => $object(['parse' => $list([])])]],
            'teams' => ['Microsoft Teams Workflows card', 'order.created',
                'Use a Teams Workflows webhook configured to accept requests from anyone with its URL. Choose a'
                    . ' workflow that posts an Adaptive Card in the selected chat or channel.',
                ['type' => $literal('message'), 'attachments' => $list([$object([
                    'contentType' => $literal('application/vnd.microsoft.card.adaptive'),
                    'contentUrl' => $literal(null),
                    'content' => $object([
                        '$schema' => $literal('http://adaptivecards.io/schemas/adaptive-card.json'),
                        'type' => $literal('AdaptiveCard'),
                        'version' => $literal('1.2'),
                        'body' => $list([$object([
                            'type' => $literal('TextBlock'),
                            'text' => $order,
                            'wrap' => $literal(true),
                        ])]),
                    ]),
                ])])]],
            'google-chat' => ['Google Chat space notification', 'order.created',
                'Create an incoming webhook in the target Google Chat space and use its URL.',
                ['text' => $order]],
        ];

        $workflows = [
            'sheets' => [
                'Google Sheets order register',
                'order.created',
                'Use an HTTPS workflow trigger, then add a Google Sheets row with the timestamp, order number,'
                    . ' total, and currency. Configure the sheet connection and keep the order number as text.',
                [
                    'when' => 'occurred_at',
                    'order_number' => 'data.increment_id',
                    'total' => 'data.grand_total',
                    'currency' => 'data.currency',
                ],
            ],
            'make' => [
                'Make fulfillment handoff',
                'shipment.created',
                'Create a scenario with Custom webhook, then route the shipment reference and quantity to your'
                    . ' fulfillment workflow. Use the webhook URL from the first module.',
                [
                    'shipment_number' => 'data.increment_id',
                    'order_id' => 'data.order_id',
                    'quantity' => 'data.total_qty',
                ],
            ],
            'zapier' => [
                'Zapier invoice workflow',
                'invoice.created',
                'Start a Zap with Webhooks by Zapier and Catch Hook. Use the generated URL and map the invoice'
                    . ' fields into your next action.',
                [
                    'invoice_number' => 'data.increment_id',
                    'order_id' => 'data.order_id',
                    'amount' => 'data.grand_total',
                    'currency' => 'data.currency',
                ],
            ],
            'n8n' => [
                'n8n order routing',
                'order.created',
                'Configure an active POST Webhook workflow and paste its production URL. Branch on country or'
                    . ' shipping method and map the line items to the downstream node.',
                [
                    'order_number' => 'data.increment_id',
                    'country' => 'data.country_id',
                    'shipping_service' => 'data.shipping_method',
                ],
            ],
            'power-automate' => [
                'Power Automate billing workflow',
                'invoice.paid',
                'Use an HTTP request trigger configured for your environment. Parse the JSON and map it into the'
                    . ' billing action. Use a receiver or relay compatible with the authentication that your tenant'
                    . ' requires.',
                [
                    'invoice_number' => 'data.increment_id',
                    'grand_total' => 'data.grand_total',
                    'currency' => 'data.currency',
                    'store_id' => 'store_id',
                ],
            ],
            'pipedream' => [
                'Pipedream inventory intake',
                'stock.source_updated',
                'Use an HTTP trigger and read the posted JSON in the workflow. Route by source code to the'
                    . ' relevant inventory store.',
                [
                    'sku' => 'data.sku',
                    'warehouse' => 'data.source_code',
                    'on_hand' => 'data.qty',
                ],
            ],
            'workato' => [
                'Workato refund intake',
                'creditmemo.refunded',
                'Use an HTTP webhook trigger in a recipe. Map the original order ID and credit memo reference to'
                    . ' your accounting action.',
                [
                    'credit_memo' => 'data.increment_id',
                    'reference_order_id' => 'data.order_id',
                    'amount' => 'data.grand_total',
                    'currency' => 'data.currency',
                ],
            ],
            'airtable' => [
                'Airtable catalog review queue',
                'product.status_changed',
                'Use your workflow trigger URL. Add an Airtable create or update action keyed by SKU, with'
                    . ' current and previous status columns.',
                [
                    'sku' => 'data.sku',
                    'status' => 'data.status',
                    'previous_status' => 'data.previous_status',
                    'categories' => 'data.category_ids',
                ],
            ],
            'hubspot' => [
                'HubSpot order activity',
                'order.completed',
                'Use a workflow or relay with an authorized HubSpot connection. Look up the existing deal by your'
                    . ' Magento order reference property before updating it.',
                [
                    'external_order' => 'data.increment_id',
                    'value' => 'data.grand_total',
                    'currency_code' => 'data.currency',
                    'stage_signal' => 'data.status',
                ],
            ],
            'salesforce' => [
                'Salesforce completed order intake',
                'order.completed',
                'Use your relay URL. Find the order by an external ID field and connect through Salesforce'
                    . ' credentials in the relay.',
                [
                    'order_reference' => 'data.increment_id',
                    'amount' => 'data.grand_total',
                    'currency' => 'data.currency',
                    'current_state' => 'data.state',
                ],
            ],
            'dynamics' => [
                'Dynamics 365 order handoff',
                'order.created',
                'Use a workflow with your Dynamics 365 or Dataverse connection. Resolve product and customer'
                    . ' references in the workflow before creating a record.',
                [
                    'external_reference' => 'data.increment_id',
                    'total' => 'data.grand_total',
                    'currency' => 'data.currency',
                    'country' => 'data.country_id',
                ],
            ],
            'netsuite' => [
                'NetSuite order staging',
                'order.created',
                'Use an authenticated integration relay. Resolve subsidiary, customer and item IDs in NetSuite'
                    . ' before writing a sales order.',
                [
                    'external_reference' => 'data.increment_id',
                    'transaction_currency' => 'data.currency',
                    'order_status' => 'data.status',
                ],
            ],
            'odoo' => [
                'Odoo order import staging',
                'order.created',
                'Use a relay with access to your Odoo instance. Resolve the customer and product variants and'
                    . ' apply your fiscal position before saving a sales order.',
                [
                    'reference' => 'data.increment_id',
                    'delivery_country' => 'data.country_id',
                    'shipping_method' => 'data.shipping_method',
                ],
            ],
            'sap' => [
                'SAP Business One fulfillment intake',
                'shipment.created',
                'Use a secured relay with access to your Service Layer. Resolve the order document key and'
                    . ' warehouse in the relay before posting fulfillment.',
                [
                    'fulfillment_reference' => 'data.increment_id',
                    'commerce_order_id' => 'data.order_id',
                    'total_quantity' => 'data.total_qty',
                ],
            ],
            'quickbooks' => [
                'QuickBooks invoice staging',
                'invoice.created',
                'Use a workflow with an authorized QuickBooks connection. Match the source order to an existing'
                    . ' customer and resolve item and tax references before creating an invoice.',
                [
                    'invoice_reference' => 'data.increment_id',
                    'sale_id' => 'data.order_id',
                    'gross_amount' => 'data.grand_total',
                    'currency' => 'data.currency',
                ],
            ],
            'xero' => [
                'Xero credit note staging',
                'creditmemo.created',
                'Use an authorized Xero integration behind the webhook URL. Match the source invoice and'
                    . ' configure the appropriate credit note, tax and account mapping.',
                [
                    'reference' => 'data.increment_id',
                    'source_invoice_id' => 'data.invoice_id',
                    'credit_total' => 'data.grand_total',
                    'currency_code' => 'data.currency',
                ],
            ],
            'jira' => [
                'Jira payment review issue',
                'order.payment_review',
                'Use an HTTPS workflow trigger and a Jira create issue action. Choose the project, issue type,'
                    . ' and permissions in the workflow.',
                [
                    'order_reference' => 'data.increment_id',
                    'state' => 'data.state',
                    'status' => 'data.status',
                    'store_view_id' => 'store_id',
                ],
            ],
            'warehouse' => [
                'Warehouse pick list',
                'order.created',
                'Use your own warehouse intake endpoint. Resolve order line SKUs to items and exclude parent or'
                    . ' child rows according to your pick-list rules.',
                [
                    'order' => 'data.increment_id',
                    'shipping_method' => 'data.shipping_method',
                    'country' => 'data.country_id',
                ],
            ],
            'snowflake' => [
                'Snowflake stock event ingestion',
                'stock.reservation_placed',
                'Use your HTTP intake service to write to a staging table. Use the delivery ID for idempotency'
                    . ' and map the signed quantity delta separately from stock on hand.',
                [
                    'delivery' => 'delivery_id',
                    'sku' => 'data.sku',
                    'stock_id' => 'data.stock_id',
                    'quantity_delta' => 'data.quantity_delta',
                ],
            ],
            'bigquery' => [
                'BigQuery order lifecycle stream',
                'order.status_changed',
                'Use a relay with Google Cloud credentials and write to your dataset. Store the occurrence'
                    . ' timestamp and order status transition with an event ID.',
                [
                    'event_id' => 'event_id',
                    'occurred_at' => 'occurred_at',
                    'order_id' => 'data.entity_id',
                    'status_before' => 'data.previous_status',
                    'status_after' => 'data.status',
                ],
            ],
            'shipstation' => [
                'ShipStation shipment reconciliation',
                'shipment.tracking_added',
                'Connect a workflow with authorized ShipStation access. Match the Magento order and carrier to an'
                    . ' existing shipment and compare its fulfillment status.',
                [
                    'order_id' => 'data.order_id',
                    'shipment_id' => 'data.shipment_id',
                    'carrier' => 'data.carrier_code',
                ],
            ],
            'feed' => [
                'Product feed operations',
                'kramkit.feed_attention',
                'Post to your operations relay. Use the profile reference and scan counts to route a feed'
                    . ' incident and deduplicate alerts.',
                [
                    'profile' => 'data.profile_id',
                    'status' => 'data.status',
                    'products_eligible' => 'data.eligible',
                    'products_scanned' => 'data.scanned',
                ],
            ],
        ];

        $recipes = [];
        foreach ($direct as $id => [$label, $topic, $help, $entries]) {
            $recipes[$id] = $this->recipe($label, $topic, $help, 'direct', $entries);
        }
        foreach ($workflows as $id => [$label, $topic, $help, $paths]) {
            $entries = array_map($field, $paths);
            $entries['event_id'] ??= $field('event_id');
            if (in_array($id, ['n8n', 'dynamics', 'netsuite', 'odoo', 'warehouse'], true)) {
                $entries['lines'] = ['type' => 'each', 'field' => 'data.items', 'item' => $object([
                    'line_id' => $field('data.items.*.item_id'),
                    'parent_line_id' => $field('data.items.*.parent_item_id'),
                    'sku' => $field('data.items.*.sku'),
                    'quantity' => $field('data.items.*.qty'),
                    'line_total' => $field('data.items.*.row_total'),
                ])];
            }
            $recipes[$id] = $this->recipe($label, $topic, $help, 'workflow', $entries);
        }
        return $recipes;
    }

    /**
     * Package a trigger topic, setup instructions and an object mapping as a recipe.
     *
     * @param string $label
     * @param string $topic
     * @param string $help
     * @param string $kind
     * @param array<string,array> $entries
     * @return array
     */
    private function recipe(string $label, string $topic, string $help, string $kind, array $entries): array
    {
        return [
            'label' => $label,
            'topic' => $topic,
            'help' => $help,
            'kind' => $kind,
            'mapping' => $this->object($entries),
        ];
    }

    /**
     * Build an object node from its named child mapping nodes.
     *
     * @param array<string,array> $entries
     * @return array{type: string, entries: list<array{key: string, node: array}>}
     */
    private function object(array $entries): array
    {
        $fields = [];
        foreach ($entries as $key => $node) {
            $fields[] = ['key' => $key, 'node' => $node];
        }
        return ['type' => 'object', 'entries' => $fields];
    }

    /**
     * Build a field reference node from an event path.
     *
     * @param string $path
     * @return array{type: string, field: string}
     */
    private function field(string $path): array
    {
        return ['type' => 'field', 'field' => $path];
    }

    /**
     * Build a mapping node containing a fixed JSON value.
     *
     * @param mixed $value
     * @return array{type: string, value: mixed}
     */
    private function literal(mixed $value): array
    {
        return ['type' => 'literal', 'value' => $value];
    }

    /**
     * Build a message from alternating literal text segments and event field paths.
     *
     * @param string $values
     * @return array{type: string, parts: list<array>}
     */
    private function text(string ...$values): array
    {
        $parts = [];
        foreach ($values as $index => $value) {
            $parts[] = $index % 2 === 0 ? $this->literal($value) : $this->field($value);
        }
        return ['type' => 'text', 'parts' => $parts];
    }
}
