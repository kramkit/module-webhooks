# Authenticate webhook deliveries

Every webhook is signed with the endpoint’s signing secret. Keep that secret in the receiver and validate the timestamp and HMAC signature on the exact request body. See [Receiver integration](Integration.md) for the signing format and an example.

Choose an additional authentication method if your receiver requires one.

| Method | Required configuration |
| --- | --- |
| HMAC signing only | Signing secret. |
| Bearer token | Token without the `Bearer` prefix, up to 1,024 characters. |
| HTTP Basic | Username and password. The username may contain up to 256 bytes and excludes colons. The password may contain up to 1,024 bytes. |
| API key header | Header name such as `X-Api-Key` and its value. |
| OAuth 2.0 client credentials | Public HTTPS token URL, client ID, client secret, optional scope and provider’s client authentication method. |

## OAuth 2.0 token exchange

Configure a client allowed to use the `client_credentials` grant. The token URL must be the provider’s final HTTPS URL on port 443 with a public DNS hostname. Enter scope names separated by single spaces. Choose HTTP Basic authorization (`client_secret_basic`) unless the provider requires the client ID and secret in the form body (`client_secret_post`). The receiver receives the returned bearer token in its `Authorization` header. [OAuth 2.0 client credentials](https://www.rfc-editor.org/rfc/rfc6749#section-4.4)

The token service must return HTTP 200 and JSON with `token_type` set to `Bearer` and an `access_token` of up to 4,096 characters. A valid `expires_in` allows the worker to reuse the token in memory for up to five minutes, ending at least 15 seconds ahead of its stated expiry. The worker requests another token for a later attempt or delivery after a receiver returns HTTP 401. The token exchange has a 32 KiB response body limit and uses the same TLS and public DNS checks as delivery. [Bearer token syntax](https://www.rfc-editor.org/rfc/rfc6750#section-2.1)

## Custom headers and credential changes

You can configure up to five custom headers alongside any method. Use distinct header names with a letter followed by letters, digits or hyphens, up to 64 characters. Use values of up to 1,024 printable ASCII characters with spaces inside the value only. Authorization, cookies, routing and transport headers, and the webhook signature and delivery headers are reserved. Use the dedicated authentication controls for credentials meant for `Authorization`.

The endpoint stores authentication values, token URL and custom headers in its encrypted connection settings. Leave a saved field blank when editing to keep it. Use the removal checkbox on a header row to remove it, or choose another authentication method to replace the current credentials. When changing the delivery URL, set a new signing secret and replace or remove saved authentication credentials and custom header values. Changing the configured API key header or a custom header name requires a new value. Changing the token URL or client ID requires a new client secret.

## Queued request format

Queued requests use HTTPS with POST and JSON by default. Choose PUT or PATCH when the receiver expects that method. Set the receiver timeout from 1 to 10,000 milliseconds. Changing the method or payload format cancels queued and failed deliveries on the previous route. Allow those deliveries to finish before switching a receiver that still expects them.

Use the URL-encoded form format when the receiver expects `application/x-www-form-urlencoded`. Each top-level payload field becomes a form field. Strings are encoded directly. Numbers, booleans, null, objects and arrays use their JSON representation as the field value. A payload such as `{"city":"São Paulo","active":true}` becomes `city=S%C3%A3o+Paulo&active=true`. Verify the signature against the raw form body before decoding the fields.

Synchronous validation uses POST and JSON with its own deadline. OAuth token exchanges use POST with their own form body and timeout. Both continue to use pinned public DNS addresses and TLS verification.

## Delivery diagnostics

Delivery history includes local guidance for recognized failure codes and HTTP statuses. For receiver HTTP 401, check the selected authentication method and credentials. For HTTP 403, also verify the credential’s permissions and scope. For HTTP 429 or a server error, check the receiver’s limits and health. If an error code starts with `oauth_`, check the token service first. Token service responses do not set the receiver’s HTTP status. Delivery history excludes credentials, response bodies, and text returned by the provider.
