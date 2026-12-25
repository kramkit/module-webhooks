# Magento event bindings

Use **System → Tools → KramKit Webhooks → Magento Events** when a third-party extension or a Magento workflow dispatches an event that the built-in catalog does not cover. A binding turns a named dispatch into a typed webhook topic. The destination, filters, privacy rules, signing, delivery history and retries use the [standard outbox](Merchant.md).

## Try a binding without sending data

1. Give the operator dashboard access and **Map Magento events to webhook topics**. Restrict this permission to people who can review the source extension and the data it supplies.
2. Identify the exact event and argument names from the source extension. Choose a concrete event such as `warehouse_pick_ready`. Wildcards and patterns are rejected. The name is normalized to lowercase. An observer class, PHP method or plugin name is not an event.
3. Add a binding with label `Warehouse pick ready` and alias `pick_ready`. The registered topic will be `magento.pick_ready`. Use `item.store_id` as the store path. Leave it blank only for a global event. An explicit store path must resolve to an existing storefront ID at dispatch.
4. Enter the following **Allowed Fields**.

~~~text
sku = item.sku : string
units = item.qty : integer
priority = priority : boolean
zone = warehouse.zone : string?
~~~

5. Preview a synthetic JSON object. Only use invented values. Preview performs no network request, creates no binding and writes no event record.

~~~json
{"item":{"store_id":1,"sku":"MUG-1","qty":"4"},"priority":false}
~~~

The preview returns the chosen store and these three fields. The optional zone is absent.

~~~json
{"store_id":1,"data":{"sku":"MUG-1","units":4,"priority":false}}
~~~

6. Save the new binding. It starts disabled. Select **Observe Only** and perform the real operation on staging. Check the valid and skipped counters and the last result. Observation stores aggregate diagnostics without the event body.
7. Configure an endpoint for `magento.pick_ready` and verify the design using the simulator. The simulator uses representative values derived from the declared types. Send a synthetic test to a staging receiver. A synthetic test is independent of the binding mode.
8. Confirm the reviewed fields and choose **Queue Deliveries**. Repeat the operation and verify its delivery ID at the receiver. A valid projection with no matching destination increments the valid counter but queues no request.

## Supported data and limits

Declare 1–24 distinct output fields, one per line, up to 4,096 bytes total. Paths have up to six dot-separated keys. Numeric indexes can select one member of a list. Arrays and the stored data of Magento `DataObject` instances are supported. The mapper does not call model getters, follow arbitrary object properties or serialize whole entities. A missing required field, an explicit null, an invalid supplied value or an empty projection skips the whole dispatch for that binding. The `?` suffix allows an absent field.

| Type | Accepted data |
| --- | --- |
| `string` | UTF-8 text without control characters, up to 1,024 bytes |
| `integer` | A whole number or a canonical integer string in the JSON safe range |
| `number` | A bounded finite number or a supported decimal string |
| `boolean` | True, false, 1 or 0, including the strings `"1"` and `"0"` |

For an event without arguments, use `source = @event : string`, leave the store path blank and preview `{}`. This field comes from the registered event name. It cannot be replaced by a dispatched value. This is also useful when the event contains only private objects.

Common sensitive key names, including credentials, payment details and customer contact fields, are blocked even inside paths. Key checks cannot infer the meaning of a field such as `note`. Review the underlying data before enabling a binding. Avoid free text, authentication events, internal logging, session activity and very frequent framework events.

## Delivery and rollback

Capture runs after Magento observers return through the intercepted event manager. A thrown observer exception skips capture. A shared database transaction rolls back its outbox rows and binding counters with the original write. Events outside that transaction can reach the queue before a later business operation fails. Prefer a final business event when the distinction matters. A repeated dispatch is a separate occurrence. Capture errors are isolated from the dispatcher. Keep Magento logging and the receiver under observation.

A binding's event name, store path and field contract stay fixed. To change them, create a new alias, observe it, review the new subscription, then disable the old binding. Disabling stops new capture. The old topic and existing queued deliveries remain available. Use the endpoint controls to pause or cancel queued work. The module checks the binding revision before enqueueing work and rejects stale Admin actions.

For an emergency stop, set `kramkit_webhooks/disable_native_events` to `true` in deployment configuration using the store's normal process. Reload long-running processes. Remove the setting to resume capture. The index refreshes at the next request or reset. Restart persistent consumers after binding edits. This switch leaves the built-in event catalog and synchronous validators available.
