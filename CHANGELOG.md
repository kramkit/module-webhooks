# Release history

## 2.4.0 · 2026-12-25

- Added exact-name Magento event bindings with typed field projections, store paths, local synthetic preview, observation, aggregate diagnostics, revision checks and a dedicated permission.
- Integrated bound topics into the designer, simulator, endpoint subscriptions and signed outbox. Parse field declarations only for referenced schemas and matching dispatches.
- Added optional signed quantity reductions on supported cart additions and local fulfillment route selection during checkout. Existing rules retain their previous permissions.
- Added proposal testing, observation, agreement checks for routes and deterministic handling of multiple quantity limits. Display the accepted route on the Admin order page and include it in order snapshots.
- Run setup upgrade, DI compilation and Admin asset deployment before use. Review the new sales order column and role permissions.

## 2.3.0 · 2026-12-25

- Added store-scoped cart abandonment and recovery with an opaque reference, newsletter subscription changes and wishlist item additions and removals.
- Added optional Magento email alerts with a shared Admin inbox cooldown and a separate configuration permission.
- Added signed PUT and PATCH deliveries, URL-encoded forms and per-endpoint request timeouts. URL changes require a new signing secret.
- Added optional encrypted retention for 1–168 hours and a separately authorized, confirmed redelivery of a successful request. Expiry and route changes withdraw queued replays.
- Grouped subscriptions and outbox writes for related events, reused field schemas and skipped rendering for rejected routes.
- Added five integration fixtures. Run setup upgrade and restart workers before using the new release.

## 2.2.0 · 2026-12-25

- Added optional synchronous checks for cart additions and quote submission, with separate permissions, receiver settings, store scopes, priority slots and SKU prefixes.
- Added synthetic tests for disabled rules, observation without blocking, two failure policies and independent emergency controls.
- Added signed requests, request-bound decisions, local shopper messages, scheduled DNS refresh, shared time budgets and automatic pauses on repeated service errors.
- Added seven-day decision diagnostics and a native guest checkout regression fixture. Setup creates two tables. Existing asynchronous subscriptions remain independent.
- Reuse empty scope lookups within each application request and skip unrelated product checks before building cart data.

## 2.1.0 · 2026-12-25

- Pause an endpoint across workers when a receiver returns HTTP 429 or 503 with a positive Retry-After. Show the UTC deadline in endpoint health. Run setup:upgrade to add the nullable retry_after_until column.
- Continue processing ready work after recovering an expired lease or canceling an obsolete route. Check limits again under the endpoint lock.
- Read the winning payload once, skip paused destinations during dispatch and reuse the last connection only while its encrypted configuration matches within a worker run.
- Filter exact subscriptions in the database, reuse routing settings across a batch and limit retention scans per delivery state.
- Select 1, 7, 14 or 30 UTC days of attempt statistics. Preserve endpoint and history filters. Show daily totals and successful attempts in an accessible chart.
- Include mixed-destination regression checks and a 5,000-delivery sample with database session counters in the load fixture.

## 2.0.2 · 2026-12-25

- Added an opt-in Composer audit and lock update helper for isolated Magento compatibility testing. The default mode previews changes. The full audit still reports unresolved issues.
- Documented tested dependency updates, Magento version constraints, abandoned libraries and the access needed for provider acceptance. See [dependency checks](docs/Dependencies.md).
- No runtime code, database schema or package requirements changed in this maintenance build. Review the Magento project lock separately.

## 2.0.1 · 2026-12-25

- Resolved Magento coding-standard findings in PHP, Admin templates and GraphQL. Preserved the translated Admin phrases and added tests for DNS resolution and endpoint selection.
- Send signed HTTPS requests through Magento’s HTTP client. Identify the sender with the default `KramKit-Webhooks/2.0` user agent. Preserve DNS pinning, certificate checks, response limits and retry handling.
- Manual ZIP users must install `egulias/email-validator:^4.0.4` for the DNS lookup service. Composer installations resolve it from the module manifest.
- Change the two GraphQL arguments for delivery history and test delivery to `endpointId`. See [API migration details](docs/Api.md). Existing REST calls, GraphQL input fields and output fields retain their names.
- Verified Magento Open Source 2.4.7-p10 and 2.4.8-p5 on isolated stores. See [verification and limits](docs/Verification.md) for service coverage and remaining edition checks.

## 2.0.0 · 2026-12-25

- Capture eligible Magento events in the source transaction. Added 65 built-in topics in total, native batch imports, MSI reservations, salability and a publisher for custom events.
- Added a visual rule and JSON designer, 27 starter mappings, privacy controls, real-order simulation and topic-specific tests.
- Added optional Magento queue dispatch, per-destination quotas, automatic pauses, health metrics, an attempt chart and Admin inbox alerts.
- Added filtered retry batches, missing-order recovery, ERP receipt comparison and integrations with five KramKit modules.
- Added OAuth client credentials, Basic and API key authentication, custom headers, diagnostic guidance, REST and GraphQL management, revision history and audit records.
- Review the new snapshot fields, privacy defaults and failure behavior before upgrading. A failed transactional outbox write can now abort the source save. Existing deliveries retain their serialized bodies.

## 1.0.0 · 2026-12-24

- Added subscriptions for order, customer, invoice and shipment creation, product updates and stock saves.
- Added an encrypted database queue with independent endpoint deliveries, signed HTTPS requests, optional bearer authentication, bounded retries and interrupted-worker recovery.
- Added the Admin dashboard, synthetic tests, pause and resume, filtered history, per-attempt results, manual retry and cancellation.
- Added CLI queue operations, retention cleanup and a receiver verification guide.
