# Synchronous cart and order validation

Use a decision service when Magento needs an answer before adding a product or placing an order. By default a validator approves or rejects the action. A separately authorized rule may also accept a [signed quantity reduction or fulfillment route](ResponseChanges.md). Magento retains control of pricing, addresses, inventory and payment. Keep the receiver free of business side effects because the shopper may repeat an action.

For a warehouse notification after an order is created, use the [asynchronous outbox](Merchant.md). The two validation events are separate from the 71 built-in queued topics and any [event bindings](NativeEvents.md). Queued delivery profiles, payload mappings, pause settings and retries do not apply to validators.

## Roll out a rule

1. Give the operator **View endpoints and delivery history** and **Manage validation rules and view decisions**. Open **System → Tools → KramKit Webhooks → Validation Rules**.
2. Choose **Add Validation Rule**. Pick **Add to Cart** or **Place Order**, the store view, a priority from 1 to 3 and an optional case-sensitive SKU prefix. Leave the mode **Disabled**. Each event and scope has three distinct priority slots.
3. Use a dedicated public HTTPS receiver on port 443 and a unique random signing secret of 32 to 128 printable ASCII characters without spaces. An optional Bearer token supplies additional authentication. Save the rule. The editor displays only the hostname. Blank credential fields keep existing values. Changing the URL requires a different signing secret and removal or replacement of any saved token.
4. Select **Send Test** on the disabled rule. This is a real signed POST containing synthetic data and a top-level `"test": true` marker. It uses store ID 0 for an all-store rule. The sample uses the configured prefix as the SKU or `SAMPLE-1` when blank. The action creates no cart, order or payment and leaves the rule disabled. A test denial confirms that a valid rejection reached Magento. A test error needs investigation.
5. Switch to **Observe** on a staging store. Try representative carts and compare **Would Deny** with the receiver’s expected decisions. This mode sends live request data and adds network latency. Review the store scope and privacy terms before using it with real shoppers.
6. Choose an enforcement policy. Test a positive case, a negative case and an unavailable service before rollout. When the service is mandatory for a sale, choose **Fail Closed**. Use a separate order rule if a cart restriction must hold at checkout.

| Mode | Explicit approval | Explicit rejection | Timeout, invalid reply, pause or expired DNS |
| --- | --- | --- | --- |
| Disabled | No shopper request | No shopper request | No shopper request |
| Observe | Continue | Continue and record Would Deny | Continue and record Observed Error |
| Fail Open | Continue | Block | Continue and record Allowed on Error |
| Fail Closed | Continue | Block | Block with a local temporary error |

Matching store and global rules both run. Enforcement comes first, then observation. Within each group priority 1 runs first, with the store-specific rule before the global rule at equal priority. A blocking decision stops the action immediately. A cart prefix applies to the requested catalog SKU. An order prefix applies to any visible SKU or selected configurable child SKU. A match sends the complete allowlisted snapshot including other visible lines.

## Receiver contract

Accept HTTPS POST with JSON. Verify `X-KramKit-Signature` as `v1=` plus the lowercase hexadecimal HMAC-SHA256 of the exact `X-KramKit-Timestamp` value, a dot and the raw body. Use a constant-time comparison, check timestamp freshness, verify the optional Bearer credential and reject unexpected events. The 32-character request ID appears in the signed body and both `X-KramKit-Delivery` and `Idempotency-Key`. `X-KramKit-Event` matches the event in the body. Require matching values. A test must never cause a business side effect.

Example before adding a product, with the cart as it exists before the requested quantity is applied.

~~~json
{
  "request_id": "7230d951e10f48138fffba74ccbd10f0",
  "event": "cart.add",
  "store_id": 1,
  "data": {
    "currency": "USD",
    "customer_is_guest": true,
    "customer_group_id": 0,
    "items": [{"sku": "BOOK-01", "qty": 1}],
    "requested_sku": "BOOK-01",
    "requested_qty": 2
  }
}
~~~

Example during quote submission, using existing quote totals.

~~~json
{
  "request_id": "937140598a554274836cc537f4478a41",
  "event": "order.place",
  "store_id": 1,
  "data": {
    "currency": "USD",
    "customer_is_guest": true,
    "customer_group_id": 0,
    "items": [{"sku": "TEE", "qty": 1, "selected_skus": ["TEE-M"]}],
    "grand_total": "29.0000",
    "shipping_country": "US",
    "shipping_method": "flatrate_flatrate"
  }
}
~~~

Return HTTP 200 and a complete JSON object of at most 4,096 bytes. Echo the current `request_id` exactly. Use literal ASCII keys and tokens, with no duplicate keys, extra fields or escape sequences. The default rule understands approval and denial. A writable rule can also use the [signed change contract](ResponseChanges.md). These two responses correspond to the examples above.

~~~json
{"request_id":"7230d951e10f48138fffba74ccbd10f0","decision":"allow"}
~~~

~~~json
{"request_id":"937140598a554274836cc537f4478a41","decision":"deny","code":"region"}
~~~

For `deny`, the optional `code` selects a Magento translation for `stock`, `region`, `limit` or `policy`. Omitting it selects `policy`. For `allow`, omit the code. Unknown codes, text responses, HTTP 204, redirects, status errors and mismatched IDs are technical failures subject to the chosen mode. An ordinary echo service cannot approve an action. Never express a business denial solely through an HTTP error such as 403.

## Showing a rejection in a headless storefront

Read the Magento error message and keep the current cart available for correction. In the tested guest REST flows a rejection returned HTTP 400. GraphQL can return HTTP 200 with a rejected action. Check top-level errors and select `user_errors { code message }` on `addProductsToCart`. For `placeOrder`, request the error list alongside the order. Selecting just the order can hide the reason for a rejection.

~~~graphql
mutation SubmitCart($id: String!) {
  placeOrder(input: {cart_id: $id}) {
    orderV2 { number }
    errors { code message }
  }
}
~~~

Show the success page only after confirming that Magento returned an order. If the network connection drops during checkout, check the order status before attempting another submission.

## Time and failure limits

- The request timeout accepts 100–2,000 ms. The editor starts at 800 ms. Magento shares a network budget of 1,500 ms for cart additions and a separate 2,500 ms for order submissions across rules and repeated calls within one application request. A rule receives the smaller of its timeout and the remaining budget. Later rules use their error mode when the budget runs out. Magento, database and scheduling overhead can add time to the complete shopper response.
- The module sends one request per eligible rule and action, with no retry inside checkout. Three consecutive service failures pause that validator for 30 seconds. A positive Retry-After on HTTP 429 or 503 pauses it immediately for up to 300 seconds. An explicit rejection is a valid service response. A later valid decision resets failure tracking.
- Enabling or editing an active rule checks its public DNS addresses first. Magento cron refreshes snapshots every minute as expiry approaches. Each snapshot expires after 180 seconds. Lookup failure or an unsafe address invalidates the snapshot. Checkout uses the saved addresses, checks them again and pins them to the configured hostname with TLS verification. It performs no live DNS lookup. A stopped cron can therefore block purchases with Fail Closed. Disabled synthetic tests resolve the receiver separately.
- Review the latest 50 decisions globally or for one rule. Each includes a UTC date, request ID, rule revision, event, store, mode, outcome, fixed reason, HTTP status and duration. History excludes request and response bodies, tokens and URL paths. Cron removes records older than seven days in batches of up to 5,000 per minute.
- During a checkout transaction, Magento opens one additional database connection on demand to record decisions and failure counts for saved rules. A cart rollback preserves these records. Allow for that connection when sizing the database pool. A diagnostic write failure logs a warning and leaves the decision unchanged.

## Coverage and emergency controls

The plugins validate the incoming arguments of `Magento\Quote\Model\Quote::addProduct` and `Magento\Quote\Model\QuoteManagement::submit` in the storefront, REST, GraphQL and SOAP areas. They cover calls that reach those methods. They do not intercept every quantity edit, custom payment flow, multishipping flow, direct database change, Admin order or external import. Validation applies to each attempted action. A later rejection cannot undo an earlier successful addition in a batch. Test the installed checkout and payment extensions on staging.

Snapshots include up to 100 visible lines. Order lines may include selected configurable child SKUs. Shipping country and method can be null for virtual products or an absent shipping address. The payload excludes name, email, phone, street address, raw options, payment credentials and order identifiers. Oversized bodies above 65,536 bytes, invalid item data and ambiguous shipping addresses follow the technical failure mode.

Use **Disable Now** to stop a rule without contacting the receiver. Existing requests may already be in flight. For emergency recovery across all store views, merge the following setting into `app/etc/env.php` through the normal deployment process and reload long-running application processes. The switch also suspends synthetic tests. Remove the setting after checking DNS, cron, the service and rule modes.

~~~php
'kramkit_webhooks' => [
    'disable_validation' => true,
],
~~~

Preserve existing settings in that array, including the queue transport. Asynchronous delivery continues independently.
