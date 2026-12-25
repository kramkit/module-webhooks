# Webhook management API

Use HTTPS and Magento’s standard authentication. REST accepts administrators and authorized Magento integrations. GraphQL accepts Magento administrator bearer tokens and checks the same role permissions as REST. A store header selects the Magento request scope. Endpoint subscriptions and delivery history use the explicit `store_id` and `endpoint_id` fields.

| Magento permission | Operations |
| --- | --- |
| `KramKit_Webhooks::view` | Read endpoints, topics, delivery history and delivery attempts. |
| `KramKit_Webhooks::manage` | Save endpoints and queue synthetic tests. |
| `KramKit_Webhooks::retry` | Retry or cancel eligible deliveries. |

The API exposes the receiver hostname and operational metadata. Keep credentials and full URLs in client-side secret storage and send them only in a write request body. Review the standard [Magento REST authentication](https://developer.adobe.com/commerce/webapi/get-started/authentication/) and [GraphQL authorization](https://developer.adobe.com/commerce/webapi/graphql/usage/authorization-tokens/) flows to obtain tokens.

## REST

The routes below are relative to `/rest/<store_code>/V1/kramkit/webhooks`. The history filters are `endpointId`, `status` and `page`. Pages contain up to 20 deliveries. The `id` path parameter is the decimal history row ID. Use the `delivery_id` response field to match receiver logs and idempotency keys.

| Method | Path | Result |
| --- | --- | --- |
| GET | `/endpoints` | Endpoint summaries and current revisions. |
| GET | `/topics` | Event codes and labels. |
| GET | `/deliveries` | Filtered delivery history and total count. |
| GET | `/deliveries/:id` | Delivery metadata. |
| GET | `/deliveries/:id/attempts` | Attempt status, failure code and duration. |
| POST | `/endpoints` | ID of the saved endpoint. |
| POST | `/endpoints/:endpointId/test` | Stable delivery ID of the queued synthetic test. The optional `topic` defaults to `webhook.test`. |
| POST | `/deliveries/:id/retry` | `true` when the failed delivery is queued again. |
| POST | `/deliveries/:id/cancel` | `true` when the pending, retrying or failed delivery is canceled. |

Create a paused endpoint by posting an `endpoint` object. Replace the example hostname and signing secret with your own values. `configuration_json` is a JSON-encoded string with a 100 KB limit. It accepts `url`, `secret`, authentication fields described in [Authentication](Authentication.md), `settings`, and `design`. Supply `endpoint_id` and the current `revision` when editing. Omit write-only fields to retain their saved values.

```json
{
  "endpoint": {
    "name": "Order events",
    "topics": ["order.created"],
    "store_id": 0,
    "enabled": false,
    "configuration_json": "{\"url\":\"https://receiver.example.org/webhooks\",\"secret\":\"replace-with-your-own-signing-secret\"}"
  }
}
```

For queued delivery, `settings` accepts `http_method` (POST, PUT or PATCH), `payload_format` (`json` or `form`), `timeout_ms` (1–10,000) and `replay_hours` (0–168). The default values are POST, JSON, 10,000 milliseconds and zero retention. Use whole numbers for both intervals. A URL change requires a different signing secret and replacement or removal of saved authentication and custom headers. A method or format change cancels work on the old route. [Redelivery of a successful request](Merchant.md) requires an explicit Admin confirmation and its own permission. The retry API handles failed deliveries only.

Authentication keys include `auth_type` (`none`, `bearer`, `basic`, `api_key` or `oauth2`), `bearer`, `basic_username`, `basic_password`, `api_key_header`, `api_key`, `oauth_token_url`, `oauth_client_id`, `oauth_client_secret`, `oauth_scope`, and `oauth_client_auth` (`client_secret_basic` or `client_secret_post`). `custom_headers` accepts a list of `name` and `value` objects. The edit flags `clear_bearer`, `clear_oauth_scope` and `clear_custom_headers` accept `true`.

The topics list includes registered `magento.*` bindings. Configuration of native sources and signed checkout policies remains in Admin under separate permissions. A disabled binding can still be used for a synthetic test on an enabled endpoint.

## GraphQL

Send operations to `/graphql` using the native admin bearer token. Send `kramkitWebhookSaveEndpoint` using variables and keep `configuration_json` out of operation text and client logs. Fields on `KramKitWebhookEndpointInput` match the REST `endpoint` object. This query reads endpoint revisions and the first page of failed deliveries.

```graphql
query WebhookOverview {
  kramkitWebhookEndpoints {
    endpoint_id
    host
    revision
  }
  kramkitWebhookHistory(status: "failed", page: 1) {
    total
    items {
      id
      delivery_id
      status
      error_code
    }
  }
}
```

Use `kramkitWebhookTopics` for the topic list, `kramkitWebhookDelivery(id: ID!)` for one delivery, and `kramkitWebhookAttempts(id: ID!)` for its attempts. Save with `kramkitWebhookSaveEndpoint(input: KramKitWebhookEndpointInput!)`. Queue a synthetic test with `kramkitWebhookQueueTest(endpointId: Int!, topic: String)`. Use `kramkitWebhookRetryDelivery(id: ID!)` or `kramkitWebhookCancelDelivery(id: ID!)` to manage an eligible delivery. Management queries are marked as uncacheable.

For the history filter and test mutation, pass the endpoint ID as the argument `endpointId`. Clients using the earlier `endpoint_id` argument must change those two calls. The endpoint input object and response fields retain `endpoint_id`.

## Verification on an isolated store

1. Use an administrator token with the corresponding Webhooks permissions. Call REST `GET /topics` and POST GraphQL `{ kramkitWebhookTopics { code label } }`. Confirm both return the catalog. Repeat without credentials, with a customer token, and with an administrator who lacks Webhooks view access. Confirm each request is denied.
2. With credentials that have manage access, POST an endpoint using the example. Confirm only its ID is returned and a subsequent read includes its revision and hostname. Edit with the same revision, then repeat the edit with the now-stale revision and confirm rejection. Repeat a save attempt using an administrator with view access only and confirm rejection.
3. Enable a disposable endpoint and queue a synthetic test. With the worker stopped, confirm history reports a pending delivery and that cancellation succeeds using the `id` field. To verify attempts and retry, use an isolated worker and an authorized HTTPS fixture receiver configured to return a permanent error. Capture the resulting failed delivery and attempt, then retry it with a role that has retry access. No customer or order data is needed for these checks.
