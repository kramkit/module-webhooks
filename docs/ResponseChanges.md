# Signed checkout changes

A [validation rule](Validation.md) can grant a single, action-specific permission. The default is **Approve or deny only**. Grant **Configure signed cart and order changes** in addition to validation access to operators responsible for changing these rules. Existing rules gain no write permission during upgrade.

## Choose a permitted change

| Magento action | Permitted field | Effect |
| --- | --- | --- |
| Add to Cart | `requested_qty` | Reduce the number of whole units being added. Existing quantities are left in place. |
| Place Order | `fulfillment_route` | Tag the new order with a code selected from the rule's local list. |

For a warehouse that has only two units left, a rule may reduce an addition of four to two. A positive JSON integer below the original whole quantity is required. A request for one, a decimal addition, an increase or zero cannot be changed. The original addition must be at most 100,000,000 units. Use `deny` with `stock` if the item is unavailable. Simple, virtual, configurable and downloadable products support adjustment. Reset requests and other product types retain approval and denial only. Magento still enforces product, stock and quantity rules. Surface the resulting cart quantity to the shopper before payment and verify the final cart on the storefront, particularly with custom quantity increments or headless clients.

For order routing, enter up to 20 comma-separated codes such as `north,south,oversize`. Each starts with a lowercase letter and uses up to 32 lowercase letters, digits, underscores or hyphens. The selected code is attached during quote submission and stored on `sales_order.kramkit_fulfillment_route`. It appears on the Admin order page and in standard order snapshots as `fulfillment_route` when present. The warehouse integration decides how to use it. This tag does not change the shipping method, source assignment, inventory reservations or payment.

## Implement the response

First verify the [incoming request signature, timestamp and identifiers](Validation.md). A writable request advertises the permitted field as top-level `change_field`. If absent, send only an approval or denial. For a change, return HTTP 200 and a flat JSON object with exactly five fields within 4,096 bytes. Use `request_id`, `decision` set to `modify`, `field`, `value` and `signature`. The field must match the advertised permission.

For example, to reduce an addition of four units to two, sign the five lines below with HMAC-SHA256 using the literal signing secret for this receiver. Join them with a single LF and no trailing newline. Use the lowercase hexadecimal digest prefixed with `v1=`. Request IDs are fresh for each call. Never reuse a response.

~~~text
kramkit.modify.v1
7faedbced1334b5f897100140fcfa2a7
cart.add
requested_qty
2
~~~

This PHP helper constructs a reply after the receiver has authenticated the Magento request and decided on a permitted value.

~~~php
function signedChange(array $request, int|string $value, string $secret): string
{
    $id = $request['request_id'];
    $event = $request['event'];
    $field = $request['change_field'];
    $message = implode("\n", ['kramkit.modify.v1', $id, $event, $field, (string)$value]);
    return json_encode([
        'request_id' => $id,
        'decision' => 'modify',
        'field' => $field,
        'value' => $value,
        'signature' => 'v1=' . hash_hmac('sha256', $message, $secret),
    ], JSON_THROW_ON_ERROR);
}
~~~

A quantity is a JSON integer. A route is an exact string. Do not return arbitrary patches, HTML, prices, discounts, addresses, payment details or extra fields. A bad signature, unknown route, unsupported field, duplicate key or invalid value follows the rule's technical failure policy. Fail Open discards the invalid proposal. Fail Closed blocks the action. Neither uses the rejected value.

## Verify before enforcement

1. Save a disabled rule with the intended change field. **Send Test** uses three units for an adjustable cart addition. A valid signed change records **Test Change Accepted** and has no business side effect.
2. Use **Observe** to see **Would Change** without altering a live cart or order. Confirm the receiver handles both synthetic and real requests.
3. Test the enforcing mode with one accepted change, one invalid signature, a timeout and an explicit denial. **Change Proposed** records a validated proposal, not a completed purchase. Diagnostics omit the proposed value and the response body.
4. Check the resulting cart, order, payment and receiver record. Check unchanged totals for order routing. Verify normal behavior with the rule disabled.

All matching validators see the same original action. Modifications wait until all enforcing checks have finished. Multiple quantity reductions use the smallest approved quantity. Different approved order routes block submission even when both rules use Fail Open. A later denial prevents every pending change. Observation never participates in merging proposals. A submission exception clears the temporary order association.

Choose **Disable Now** to stop a rule. The existing validation emergency switch suspends the entire validation pipeline, including changes. Removing permissions cannot reverse an order or cart change already accepted by Magento.
