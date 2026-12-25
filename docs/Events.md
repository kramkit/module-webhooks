# Event coverage

Choose the topics and store scope on each endpoint. A store-scoped subscription receives events for its own store view. Stock operations, imports, customer group definitions, export runs and diagnostic scans are global. A scope of All Store Views is required for global events. Product and category events use the saved store view, with global admin saves using store ID 0. Admin-created customers with a website but no store use the website's default store view.

Each payload uses an allowlisted snapshot of the operation. An order with a [signed fulfillment assignment](ResponseChanges.md) also includes `fulfillment_route`. An order includes eligible business fields such as status, currency, totals, country code, shipping and payment method codes, customer group ID, and item quantities. Order items include current catalog category assignments where available. They are captured at event time and can differ from the category assignments when the order was placed. Product snapshots include category IDs and price/status/visibility fields. IDs can identify individual customers, and tracking numbers identify shipments. Choose the fields appropriate for the receiving system using payload mapping and privacy controls.

The built-in snapshots exclude names, customer email addresses, street addresses, phone numbers, gateway transaction references, card data, merchant comments, uploaded checkout files, checkout answers, VAT registration numbers, raw import rows and diagnostic report contents. Currency amounts use decimal strings where available. A missing optional value can be represented as null. The six original topics remain available. Review additive fields on entity snapshots and the masking defaults for customer identifiers.

## Cart, newsletter and wishlist

The catalog includes 71 queued topics. The following six use store-specific events.

| Topics | Trigger and prerequisites |
| --- | --- |
| `cart.abandoned`, `cart.recovered` | An active saved cart passes the configured inactivity threshold or becomes an order after abandonment. Enable [cart tracking](Carts.md) and cron. |
| `newsletter.subscribed`, `newsletter.unsubscribed` | A subscription becomes active or an active subscription is withdrawn. Requires Magento Newsletter. |
| `wishlist.item_added`, `wishlist.item_removed` | A native wishlist item is created or deleted. Requires Magento Wishlist. |

See [Newsletter and wishlist events](Engagement.md) for exact payloads and duplicate handling.

## Sales and customers

| Topics | Magento action and scope |
| --- | --- |
| `order.created` | The order gets its ID and is saved. |
| `order.status_changed`, `order.state_changed` | An existing order's persisted status or state changes. The snapshot includes the previous state and status. A merchant-supplied status can change without a state transition. |
| `order.completed`, `order.canceled`, `order.closed`, `order.held`, `order.unheld`, `order.payment_review` | An existing order enters Magento's corresponding state, or leaves the held state. |
| `order.status_recorded` | Magento saves a new order history entry. The ID, order ID, recorded status and notification flags are included. Comment text is excluded. |
| `order.payment_received`, `order.refund_recorded` | A save on an existing order increases its persisted paid or refunded total. The current and previous totals are included. |
| `payment.authorized`, `payment.captured`, `payment.refunded`, `payment.voided` | Magento saves a new payment transaction of the corresponding type. These events require the payment extension to use Magento's transaction model; offline flows can use the order totals and invoice or credit memo topics. |
| `invoice.created`, `invoice.paid`, `invoice.canceled`, `invoice.state_changed` | Magento saves a new invoice or changes its state. A new invoice already in the paid state emits both creation and paid topics. |
| `shipment.created` | Magento saves a new shipment. The snapshot includes its order ID, total quantity and shipment items. |
| `shipment.tracking_added`, `shipment.tracking_updated`, `shipment.tracking_deleted` | Magento saves, changes the carrier or number of, or deletes a shipment tracking row. The snapshot includes the Magento shipment ID, carrier code and tracking number. |
| `creditmemo.created`, `creditmemo.refunded`, `creditmemo.canceled`, `creditmemo.state_changed` | Magento saves a credit memo or changes its state. A new credit memo already in the refunded state emits both creation and refunded topics. |
| `customer.created`, `customer.updated`, `customer.deleted`, `customer.group_changed` | Magento saves or deletes a customer, or changes the customer's group. Snapshots contain account, website and group IDs. |
| `customer_group.created`, `customer_group.updated`, `customer_group.deleted` | Magento saves or deletes a customer group. The group ID and tax class ID are included. |

Model operations may produce several relevant topics. For example, paying an existing invoice can produce `invoice.state_changed`, `invoice.paid` and `order.payment_received`.

## Catalog, import and inventory

| Topics | Magento action and scope |
| --- | --- |
| `product.created`, `product.updated`, `product.deleted` | Magento's product model saves or deletes a product. |
| `product.status_changed`, `product.enabled`, `product.disabled`, `product.price_changed`, `product.sku_changed`, `product.visibility_changed` | An existing product model saves the corresponding attribute change. The price topic covers base and special prices. Previous values use Magento's loaded product baseline. |
| `product.mass_updated` | Magento's bulk product attribute resource saves a batch. The snapshot identifies each product and includes the known attribute codes among status, visibility, price, special price, tax class ID and weight. |
| `category.created`, `category.updated`, `category.deleted`, `category.moved` | Magento saves, deletes or moves a category. A move includes the new and previous parent IDs. |
| `category.products_changed` | Magento updates product assignments or positions from the category side. The snapshot includes affected product IDs. |
| `import.products_saved`, `import.products_deleted` | Magento's native product importer saves or deletes a validated batch. Messages contain up to 100 affected products with Magento IDs and SKUs where available. Replace imports can produce both topics. |
| `import.completed` | The native Import/Export entry point returns success. The summary lists the entity code, behavior and checked/invalid row and entity counts. Skip-on-error imports can complete with validation errors. |
| `stock.updated` | Compatibility topic for saved MSI source rows and saved legacy stock items on installations without MSI legacy synchronization. The legacy shape includes the persisted corrected quantity. |
| `stock.source_updated`, `stock.source_deleted` | MSI saves or removes a physical source row. Source updates give the SKU, source code, source quantity and status. Within a write batch, the final source/SKU state is published once per topic. |
| `stock.reservation_placed`, `stock.reservation_released` | MSI appends a negative reservation or positive compensation. Each message gives SKU, stock ID, quantity delta and a recognized sales event code where present. |
| `stock.salability_updated` | MSI's reservation consumer applies computed indexed salability flags for a stock. The snapshot includes the flag and Magento's current stock-level salable quantity where supported by the product type. The queue consumer must be running. Full inventory reindexes, source writes and unrelated custom stock updates can follow other paths. |

A source quantity belongs to a physical source. A reservation is a delta for the stock and SKU. Salable quantity is a stock-level reading that can reflect reservations, thresholds and changes made since the reservation was submitted. Subscribe to `stock.source_updated` for physical levels, and use reservation and indexed salability signals for stock-level reconciliation.

## Optional KramKit integrations

Install the corresponding module and add its topic to an enabled subscription. The webhook module can run independently.

| Topics | Source and included data |
| --- | --- |
| `kramkit.order_export_queued` | The KramKit Order Export service enqueues a run through its public API. Includes run and profile IDs, revision, selection scope and selected order count. Global scope. |
| `kramkit.checkout_fields_saved` | KramKit Checkout Fields projects the persisted answers at order placement or after an admin edit. Includes order ID and answer count in the order's store view. |
| `kramkit.vat_decision_recorded` | KramKit EU VAT stores decision evidence at order creation. Includes order ID, recognized route/status and application flag. Uses the order's store view. |
| `kramkit.feed_published`, `kramkit.feed_attention` | KramKit Product Feed publishes a run or records it as blocked or failed. Includes run ID, profile ID, status and counts in the profile's store view. |
| `kramkit.health_scan_recorded` | KramKit Store Health saves a scan. Includes scan ID, recognized origin and aggregate check counts. Global scope. |

## Transaction and coverage boundaries

Model saves, deletes, MSI source and reservation writes, bulk product attribute changes and the native product import delete hook record delivery rows inside their source transaction on a shared Magento database connection. A rollback discards the delivery rows with the source change. If a subscribed capture cannot write its delivery rows, the error propagates to the source operation. Delivery HTTP runs separately.

Bulk product import save summaries, import completion and MSI salability updates follow native Magento phases that can already have committed before capture runs. A failed outbox write is surfaced, and an earlier Magento write may remain committed. Reconcile these flows from Magento after any reported capture failure. Row-level bulk import and aggregate import topics are separate from model-save topics. Direct SQL, customized import adapters and integrations that bypass these Magento hooks require a dedicated publisher integration.

## Mapping an existing Magento event

Use [Magento event bindings](NativeEvents.md) to select an exact dispatch name and project a reviewed subset of the event data through Admin. Use the publisher interface below for explicit business snapshots in your own code. Reserve the `magento.` prefix for Admin mappings.

## Registering a third-party topic

In your module's global `etc/di.xml`, add a namespaced topic definition to the webhook catalog. The sample supplies both simulator data and the allowlisted field shape. Use a representative one-element sample for a list so its members can be validated recursively.

```xml
<type name="KramKit\Webhooks\Model\Event\Catalog">
    <arguments>
        <argument name="customTopics" xsi:type="array">
            <item name="erp.fulfilled" xsi:type="array">
                <item name="label" xsi:type="string">ERP fulfillment recorded</item>
                <item name="sample" xsi:type="string"><![CDATA[{"entity_id":42,"warehouse_code":"north"}]]></item>
            </item>
        </argument>
    </arguments>
</type>
```

Inject `KramKit\Webhooks\Api\EventPublisherInterface` and call `publish('erp.fulfilled', $storeId, ['entity_id' => 42, 'warehouse_code' => 'north'])`. Use an existing shared transaction when the notification and your data must commit together. Topic names must be unique, lowercase, dot-separated keys. Field names use lowercase letters, digits and underscores. Declared fields are optional at runtime. Fields that are present must match their sample types. Register only business fields suited to your integration and leave credentials and private customer details out of the snapshot.
