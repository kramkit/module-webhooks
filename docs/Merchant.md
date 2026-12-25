# Merchant setup and operations

To check a cart addition or proposed order before it proceeds, open [Validation Rules](Validation.md). A validation rule has a separate receiver and its own credentials. For notifications after an event, follow the destination setup below.

For an event outside the built-in catalog, [bind a Magento dispatch](NativeEvents.md) and observe it before selecting a destination. To permit a signed proposal during checkout, see [Signed checkout changes](ResponseChanges.md).

## Set up a destination

Open **System → Tools → KramKit Webhooks**. Create a separate endpoint for each receiver or workflow with different credentials or data needs. Select at least one event and choose a store view or all store views. See [Event coverage](Events.md) for triggers and scope.

| Setting | Guidance |
| --- | --- |
| Name | Use an operational label up to 120 characters. Keep secrets and personal information out of names. |
| Status | Enabled captures matching new events. Paused stops new capture and holds existing work. |
| HTTPS URL | Use a public DNS hostname on port 443, with an optional path and query. Credentials, fragments and literal IP addresses are rejected. |
| Signing secret | Generate a unique 32–128 character printable ASCII value without spaces for each receiver. Store it securely on both sides. |
| Authentication | Choose any additional method required by the receiver. HMAC signing is always enabled. See [Authentication](Authentication.md). |
| Request method and format | POST, PUT or PATCH with JSON or URL-encoded form data. Confirm the receiver contract before sending. |
| Request timeout | Set 1–10,000 milliseconds. The default is 10,000. This applies to the queued receiver request. |
| Successful Payload Retention (Hours) | Leave at 0 for immediate erasure. Choose 1–168 only if the receiver may need a second copy. |
| Scope | Website, store view, inventory source and stock filters must all match. Global events require all store views and, when applicable, all websites. A missing inventory field fails an active inventory filter. |

Use the endpoint designer to set conditions, choose a custom JSON payload or control disclosure of fields. Preview each selected event before saving. [Designer](Designer.md) explains groups, mapping, privacy and recipes. A draft preview and the event simulator make no external request and create no delivery.

## Verify a receiver

1. Configure a staging receiver with its own secret and a valid HTTPS certificate.
2. Enable the endpoint and queue a test. The default `webhook.test` bypasses subscription selection. A test of a selected event uses synthetic data and the saved design and must match its conditions.
3. Wait for cron or run `bin/magento kramkit:webhooks run --limit=25`. The worker may process other endpoints first. Append the endpoint ID to process only that endpoint.
4. Open the delivery and compare its ID, HTTP status and UTC time with receiver logs. HTTP 2xx confirms acceptance. Verify downstream business processing separately.
5. Trigger a real matching event in staging, check scope and conditions, and verify duplicate handling.

The standard test envelope includes `test: true`. Custom mappings can omit that flag and the identifiers, so use the request headers and the Admin synthetic indicator when verifying a test. Test delivery IDs are generated independently and are not source entity IDs.

## Change and retire endpoints

Pause the endpoint and let in-flight requests finish before changing routing or credentials. An already claimed request can complete with its original configuration. Pausing skips new events, and resuming does not replay them.

The edit form does not reveal saved secrets or the full URL. Leave replacement fields blank to retain saved values at the same URL. When changing the URL, rotate the signing secret and replace or remove saved credentials and custom header values. Review [Authentication](Authentication.md) before changing a URL or authentication method. Reload the current revision after a stale edit is rejected.

Changing the URL, HTTP method, payload format, store or website/inventory scope, selected events, conditions, payload or privacy design changes the route. Pending, retrying and failed deliveries for the old route are canceled and their bodies erased. Drain the queue first and reconcile affected business records separately. Credential rotation and renaming preserve queued work. New attempts use current credentials.

To retire a destination, pause it, cancel unwanted work and revoke its receiver credentials. A cancellation cannot recall an accepted or in-flight request.

## Monitor and recover

Choose Today or the last 7, 14 or 30 UTC calendar days. The default is seven days including today. The chart includes empty dates. The endpoint selection applies to both the chart and history. Status and pagination affect only the history. The success rate counts attempts that returned HTTP 2xx. The 95th percentile shows the duration at or below which 95% of attempts finished, rounded up to the nearest rank. Check endpoint health and worker heartbeats separately. Open a delivery to inspect its attempts and fixed error codes. Health checks run every five minutes. Enabled Admin inbox alerts are limited to one per endpoint per hour. Check the dispatch, consumer, monitor and reconciliation heartbeats.

| Observation | Action |
| --- | --- |
| Pending or retrying | Check endpoint status, the eligible time, rate and concurrency limits, automatic pause and worker heartbeats. |
| Sending | A worker holds a three-minute lease. Workers recover expired leases even during a pause. After cleanup, a worker rechecks the current limits before taking another ready delivery. Confirm receiver deduplication. |
| HTTP 401 or 403 | Check the receiver credentials, signing secret and clock. Correct the cause before retrying a failed delivery. |
| HTTP 429 or 503 | Check the receiver pause deadline in endpoint health. A manual retry still waits for that deadline. Check the destination’s quota or service status. |
| HTTP 3xx | Enter the final approved URL. Redirects are disabled. A URL change cancels the old route's outstanding work. |
| DNS, TLS or blocked address | Check the full DNS answer, certificate chain and trust store. Keep private destinations blocked. |
| Broker fallback | Check the broker connection and consumer process. Cron can process due work directly when dispatch fails or the consumer is stale and work is overdue. |
| Failed | Inspect attempts, fix the cause and retry. Manual retry starts a fresh cycle with the original delivery ID and body. |

The first attempt is due immediately. Retryable failures include timeouts, network and DNS errors, interrupted leases, unavailable transport, and HTTP 408, 425, 429 and 5xx. Base delays are 1, 5, 15 and 60 minutes, with a small random delay. A valid Retry-After may extend the base delay up to one hour. The default is five attempts per cycle. Other failures stop the cycle. Consecutive failures can automatically pause an endpoint for its configured cooldown. A successful attempt resets the failure count.

A positive `Retry-After` on a receiver HTTP 429 or 503 pauses new sends to that endpoint across all workers. The pause lasts for the requested interval up to one hour, even if the triggering delivery has exhausted its retries. Requests already in flight may still complete. A later success or shorter delay cannot shorten this pause. A replacement route starts with its own deadline. Other destinations continue to send. The per-message retry schedule and automatic failure cooldown can delay a delivery beyond the requested interval.

Use **Recovery** to preview and confirm a bounded batch of failed deliveries. Select an endpoint, UTC dates within the last 30 days, and optional topic, store or row IDs. A batch contains up to 1,000 failed rows. Use the last scanned ID to continue. A changed selection requires another preview. Cancel pending, retrying or failed deliveries individually when they should no longer be sent.

For missing order notifications, an authorized operator can scan up to 100 orders per batch for an enabled `order.created` endpoint. The scan uses current order values and current routing rules. Previously recorded deliveries, including canceled ones, are excluded. Preview before queuing and use the last scanned order entity ID to continue. A new backfill has new event and delivery IDs. Review the receiver's business deduplication before sending.

The read-only ERP comparison accepts received order numbers and identifies matching Magento orders absent from that list, including deliveries already accepted over HTTP. HTTP success does not establish ERP processing. Review the discrepancies and receipt list before taking action. When KramKit Order Export is installed and the operator has its required permissions, the reviewed selection can be queued for a separately selected export profile and revision. This can repeat external processing. Verify the export outcome separately.

Optional automatic reconciliation runs every five minutes for enabled endpoints subscribed to `order.created`. It starts after activation or the latest routing change, scans the last seven UTC calendar days in groups of up to 100 candidate orders per endpoint per run and uses current order values. It cannot recreate the original state at order creation. Check the reconciliation heartbeat and audit entries for failures.

## Profiles and revisions

Open **Profiles and versions** to inspect saved revisions and the last 50 audit actions. Download a JSON profile or duplicate a revision as a draft. Profiles contain the design, literals and delivery settings, but exclude the URL, authentication, signing secret and enabled status. Review literals and filters for sensitive values before sharing. Import a profile to review a new endpoint and provide its connection details separately.

Restoring a revision creates a new revision and pauses the endpoint while keeping its current connection. A routing change cancels outstanding and failed deliveries. Review the restored settings and queue before enabling it.

## Worker operation

Magento's default cron runs `kramkit_webhooks_deliver` every minute. Direct cron processing is bounded to 250 attempts and 40 seconds, checked between messages. Optional Magento queue dispatch sends endpoint IDs to the consumer. The encrypted delivery remains in Magento. A consumer processes up to 100 attempts or 25 seconds per message. Configure and supervise the Magento queue consumer when using broker dispatch. Workers can finish an in-flight request after their budget.

Endpoint settings control requests per UTC minute, concurrent attempts, attempts per cycle and the failure threshold and cooldown. Defaults are unlimited rate, four concurrent attempts, five attempts per cycle, eight failures and a 300-second cooldown. A threshold of zero disables automatic pause. Workers can complete out of order.

### Using RabbitMQ

Configure the Magento AMQP connection under `queue/amqp` in `app/etc/env.php` and select `amqp` as Magento's default queue connection. Coordinate that setting with the other consumers in the store. Merge this top-level setting into the deployment configuration.

~~~php
'kramkit_webhooks' => ['queue' => 'magento'],
~~~

Run Magento setup and clean configuration cache. Confirm that the consumer is listed and start it under a process supervisor or the Magento consumer runner.

~~~sh
bin/magento queue:consumers:list
bin/magento queue:consumers:start kramkit.webhooks.dispatch --max-messages=1000
~~~

Cron publishes a wake-up for each ready destination at most once per 55 seconds in normal operation. Parallel consumers can work on separate destinations. For dedicated capacity, run workers with a specific endpoint ID. An unavailable broker or a missing consumer heartbeat together with work overdue by three minutes activates the direct worker. Remove the module's queue setting to return to direct cron. Supervise cron independently of the broker.

## Redeliver a successful request

1. Check the receiver for the original delivery ID. A duplicate can repeat a charge, notification or fulfillment if the receiver lacks deduplication. Agree on how to recover an accepted message before proceeding.
2. An operator with **Redeliver successful requests** can open a delivered entry in **Delivery History** while the endpoint is enabled and the encrypted body is available. Review the expiry time in UTC and check the confirmation box.
3. Select **Queue One Redelivery**. Check the new entry in **Attempt Log**. The request uses the original ID and payload, current credentials, a new signature and `X-KramKit-Redelivery: 1`. A stale revision or attempt count requires a fresh review.

Each confirmation permits one extra attempt. A failed redelivery updates the latest HTTP result and endpoint health. The row returns to Delivered, preserving the original success, and the worker schedules no automatic retry. Canceling an unsent redelivery erases the retained body and preserves the original success.

The window begins at first acceptance and never restarts. Increasing it applies to future claims. Shortening it also shortens existing windows. Setting it to zero or changing the route deletes retained bodies and withdraws pending redeliveries. An in-flight request may still complete. Expiry is checked both on confirmation and before the worker claims the request. Cron clears up to 5,000 expired copies per minute, including paused destinations. Physical cleanup can lag behind expiry if cron stops or a backlog forms.

## Permissions and retention

Assign Webhooks view, manage and retry permissions under **System → Permissions → User Roles**. View permits monitoring, manage permits endpoint and profile changes and test requests, and retry permits recovery and cancellation. Order recovery and real-order preview also require the relevant sales permissions. Restrict access to operators trusted with business data.

Grant **Configure cart tracking and alert recipients** to trusted configuration operators. Use **Cart and Alert Settings** to open [cart tracking](Carts.md) and [email alerts](Alerts.md). Keep **Redeliver successful requests** restricted to operators responsible for duplicate handling.

Canceled payloads are erased immediately. Delivered payloads are erased immediately unless successful payload retention was enabled. Failed payloads remain encrypted for retry. Hourly cleanup at minute 17 removes up to 2,000 delivered or canceled rows older than 30 days and up to 2,000 failed rows older than 90 days per pass, together with their attempts. Pending and retrying payloads remain encrypted. Monitor cleanup on high-volume installations. Protect database backups and the Magento encryption key.

## Command line

Run commands as the Magento filesystem owner. IDs below are examples. Delivery row IDs differ from the 32-character IDs sent to receivers.

```sh
bin/magento kramkit:webhooks status
bin/magento kramkit:webhooks endpoints
bin/magento kramkit:webhooks history 3 --status=failed --page=1
bin/magento kramkit:webhooks attempts 42
bin/magento kramkit:webhooks health
bin/magento kramkit:webhooks analytics 3
bin/magento kramkit:webhooks audit 3
bin/magento kramkit:webhooks test 3
bin/magento kramkit:webhooks run 3 --limit=25
bin/magento kramkit:webhooks retry 42
bin/magento kramkit:webhooks cancel 43
bin/magento kramkit:webhooks clean
```

Successful commands return JSON. The run limit is 1–500, with a five-minute budget checked between messages. The processed count includes unsuccessful attempts. Use history and attempts for individual results.

Preview recovery before applying it. Use the returned confirmation digest with exactly the same filters. The selection is revalidated before queuing. ERP comparison is read-only through the CLI.

```sh
bin/magento kramkit:webhooks recover 3 --mode=failed --from=2026-12-20 --to=2026-12-24
bin/magento kramkit:webhooks recover 3 --mode=missing --topic=order.created --from=2026-12-20 --to=2026-12-24
bin/magento kramkit:webhooks recover 3 --mode=erp --received=000000814,000000815 --from=2026-12-20 --to=2026-12-24
```

Use `--after` for the returned cursor, `--store` for a store ID, and `--ids` for selected row or order entity IDs. After reviewing a mutable batch, repeat the preview command with `--confirm=<digest>`. Endpoint creation and credential changes use Admin to keep secrets out of shell history.

## Upgrade and rollback

Back up the database and matching Magento encryption key. Pause endpoints and allow active requests to finish before changing the module. Install one reviewed copy and follow the README setup steps. Verify schema status, worker heartbeats, Admin access and a synthetic delivery before resuming. Disabling a declarative-schema module and running setup can remove its tables. Plan retention before uninstalling. Restore matching code, database and keys together when rolling back, and reconcile receiver IDs before processing restored rows.
