# Receiver integration

This chapter describes queued event deliveries. [Synchronous validation](Validation.md) uses a separate request envelope and requires a complete decision response.

## Default event envelope

By default the worker sends an HTTPS POST with `Content-Type: application/json`. Each matching endpoint gets a distinct delivery ID. Endpoints receiving the same captured change share an event ID. A retry preserves the original body and IDs, and signs them with a fresh timestamp and the current signing key.

An endpoint can also use PUT or PATCH, and can send [URL-encoded forms](Authentication.md). The signature covers the bytes on the wire. For forms, verify before decoding percent escapes or converting plus signs to spaces. The PHP example below expects JSON.

The following example uses the standard envelope.

```json
{
  "version": 1,
  "event_id": "626b38e97aef4bd2a5a90bceda495bb2",
  "delivery_id": "819d09d92cb642bf808f243537867ba4",
  "event": "order.created",
  "occurred_at": "2026-12-24T11:26:00Z",
  "store_id": 1,
  "data": {
    "entity_id": 814,
    "increment_id": "000000814",
    "status": "pending",
    "currency": "EUR",
    "grand_total": "125.4000"
  }
}
```

The example is formatted for readability. The timestamp in the envelope records capture time in UTC. Store ID zero indicates a global change. Monetary values are decimal strings when available. Preserve leading zeros in order increment IDs. Refer to [Event coverage](Events.md) for triggers, fields and limitations.

An endpoint can replace the envelope with a custom JSON object. The designer supports event fields, literals, composed text, nested objects, arrays and repeated collection items. Conditions evaluate allowlisted source data before privacy settings mask or omit output fields. Unavailable values can render as null and unavailable collections as empty arrays. Custom payloads may omit the standard identifiers, topic or test flag. Agree on a schema with the receiver and inspect the draft preview before enabling delivery. See [Designer](Designer.md).

The standard synthetic test adds `test: true`. A custom mapping can omit it. The delivery ID in the request headers identifies the delivery, including synthetic tests. The HMAC covers the timestamp and body, so headers outside the body are not independently authenticated. When using custom JSON, retain identifiers in the signed payload if the receiver needs cryptographic binding to those values. Test IDs are generated independently of source entity IDs. A test of a selected topic uses synthetic sample data and must satisfy the saved conditions.

## Authenticate the request

| Header | Meaning |
| --- | --- |
| `X-KramKit-Timestamp` | Attempt time in Unix seconds |
| `X-KramKit-Signature` | `v1=` followed by lowercase hex HMAC-SHA256 of the timestamp, a literal period and the exact request body |
| `X-KramKit-Delivery` | Delivery ID |
| `Idempotency-Key` | The same delivery ID |
| `X-KramKit-Event` | Event topic |
| `X-KramKit-Redelivery` | Set to `1` on a manually requested repeat of an accepted delivery. This advisory header does not authorize bypassing deduplication. |
| `Authorization` | Optional additional authentication, according to endpoint configuration |

Configure a unique signing secret independently for each endpoint. Use the literal secret bytes. If a secret was generated as a hexadecimal string, use those characters directly. Verify the exact raw request bytes before parsing JSON. Compare signatures and any expected token in constant time. Additional authentication methods and custom headers are described in [Authentication](Authentication.md).

The following PHP example verifies the default envelope and an optional bearer token. Supply credentials from the receiver's secret store. Translate rejected requests and JSON errors into an HTTP 4xx response without echoing secrets or request bytes. For custom JSON, verify the HMAC and validate the agreed payload schema without requiring standard envelope fields. Treat header-only metadata accordingly.

```php
function verifyWebhook(string $raw, array $server, string $secret, string $token = ''): array
{
    $stamp = $server['HTTP_X_KRAMKIT_TIMESTAMP'] ?? '';
    $signature = $server['HTTP_X_KRAMKIT_SIGNATURE'] ?? '';
    if ($secret === '' || !preg_match('/^[0-9]{1,12}$/D', $stamp) || abs(time() - (int)$stamp) > 300) {
        throw new RuntimeException('Invalid timestamp or configuration.');
    }
    $expected = 'v1=' . hash_hmac('sha256', $stamp . '.' . $raw, $secret);
    if (!hash_equals($expected, $signature)) {
        throw new RuntimeException('Invalid signature.');
    }
    if ($token !== '' && !hash_equals('Bearer ' . $token, $server['HTTP_AUTHORIZATION'] ?? '')) {
        throw new RuntimeException('Invalid token.');
    }
    $event = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    $id = $event['delivery_id'] ?? '';
    if (!is_array($event) || ($event['version'] ?? null) !== 1 || !is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)
        || $id !== ($server['HTTP_X_KRAMKIT_DELIVERY'] ?? null)
        || $id !== ($server['HTTP_IDEMPOTENCY_KEY'] ?? null)
        || !isset($event['event']) || $event['event'] !== ($server['HTTP_X_KRAMKIT_EVENT'] ?? null)
    ) {
        throw new RuntimeException('Invalid event envelope.');
    }
    return $event;
}

```

Read `php://input` once. After verification, validate the topic and required fields. In one local transaction, save the event to a durable inbox with a unique constraint on the receiver and delivery ID, and schedule processing. Return success for a repeated accepted ID without repeating the business action. Return 2xx only once the transaction commits. Timeouts and worker interruption can produce duplicate requests. Keep deduplication records for the manual replay and recovery window. Use entity identity and current Magento state when ordering matters.

## Capture and delivery boundaries

Magento observers and plugins capture allowlisted snapshots. For supported model saves, deletes, inventory writes and other transactional hooks, delivery rows are written on the shared source connection. A rollback discards those rows. If a subscribed capture cannot write its rows, the error can propagate to the source operation. Some import summaries, import completion and salability updates run after native phases that may already have committed. Reconcile those flows after a reported capture failure.

Direct SQL and custom integrations that bypass the supported hooks are outside the capture contract. See [Event coverage](Events.md) for specific paths. A module can publish a registered custom topic through the event publisher interface. Use a shared transaction when the notification and source data must commit together.

Workers claim eligible rows under short database locks. Each attempt has a unique lease token. A late worker cannot overwrite the result of a recovered lease. Changing an endpoint's route increments its route version and cancels pending, retrying and failed deliveries for the old route. An already claimed message can complete with the original connection. Pausing skips new events and does not replay them on resume.

Delivery is neither ordered nor exactly once. Creation keys suppress duplicate creation notifications while the corresponding history exists. Recovery of missing orders uses current order values and creates new IDs. Compare ERP receipts independently of HTTP acceptance. See [Merchant operations](Merchant.md) for bounded recovery and retention.

## Transport controls

The worker sends requests through the Magento HTTP client with the default user agent `KramKit-Webhooks/2.0`. It resolves and checks public DNS addresses for each attempt and pins accepted addresses with [libcurl CURLOPT_RESOLVE](https://curl.se/libcurl/c/CURLOPT_RESOLVE.html). TLS certificate and hostname checks remain enabled. Redirects and environment proxy forwarding are disabled. Use an outbound firewall to restrict destinations further, particularly on networks that route public address ranges internally. See the [OWASP guidance on server-side request forgery](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html).

A complete final response header block determines acceptance. The module records status, duration and a fixed error code. It does not store remote response bodies or headers in the delivery log. URLs and credentials are encrypted together using Magento's encryptor. The host remains readable for operators. Queued bodies are encrypted and decrypted when needed for delivery.
