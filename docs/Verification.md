# Verification and limits

## 2.4.0 event bindings and signed checkout changes

Two isolated Magento Open Source stores upgraded from Webhooks 2.3.0. Both passed database upgrade and schema checks, dependency injection compilation, en_US Admin asset deployment and the Webhooks status command. The change permissions and event mappings require explicit configuration.

| Magento Open Source | PHP | PHPUnit | Magento integration | Additional Admin checks |
| --- | --- | --- | --- | --- |
| 2.4.7-p10 | 8.3.38 | 247 passed, 1 skipped, 1,328 assertions | 415 passed | 24 passed |
| 2.4.8-p5 | 8.4.18 | 248 passed, 1,330 assertions | 415 passed | 24 passed |

The skipped test requires PHP 8.4 native lazy objects. All 248 tests also passed with PHP 8.5.3 and Magento 2.4.9 dependencies. PHP syntax checks covered 151 PHP files and templates on all three runtimes. PHP_CodeSniffer with the Magento2 standard and `testVersion 8.2-` reported zero errors and warnings across 183 files. PHPStan level 5 passed. Both stores collected the same 747 English phrases. See [dependency review](Dependencies.md) for unresolved store dependencies.

### What the tests exercised

- Each store repeated the 340 existing integration checks. Another 28 covered event bindings, 22 covered signed decisions and 25 exercised the modified guest checkout. The checkout added two units from a request for four, placed a checkmo order with an approved route and checked both the order snapshot and a mapped Magento dispatch. Fixtures rolled back the test order and inventory changes.
- Each store repeated the 25 checkout checks in each of the REST, GraphQL and SOAP area configurations through local Magento service calls. The Admin checks covered registered permissions, form keys, confirmation, stale edits, role restrictions and rendered output, including the order route. These checks used controllers and templates without a browser or external API clients.
- An independent local HTTPS receiver verified a signed mapped event and returned signed decisions for both actions. Each action exercised a valid change, a tampered value, a mismatched request ID, a duplicate key, a forbidden field, a disallowed value and an oversized response. All 15 requests per store produced the expected results. Both stores also accepted the [sample receiver function](ResponseChanges.md) for both changes.
- Two concurrent workers drained 5,000 stock notifications per store with a local success response. Each store verified 5,000 distinct events and deliveries, one successful attempt per delivery and no remaining payload bodies.

The tests used Magento Open Source and local services. Adobe Commerce, live payment providers, production receivers and external chat accounts require separate acceptance testing.

### Event lookup cost

Each run used 100 three-field bindings, half active and half in observation. The benchmark reset the index before each of 100 unrelated dispatches. Compiling mappings on first use reduced median elapsed time over three runs from 93.98 to 20.22 ms on 2.4.7-p10 and from 97.22 to 19.82 ms on 2.4.8-p5. Each reset used one SELECT. With a warm index, another 10,000 unrelated dispatches issued zero extra SELECTs on both stores. These figures measure the local event lookup workload only. They do not predict storefront latency or remote delivery speed.

## 2.3.0 delivery and event checks

Two disposable Magento Open Source stores upgraded from Webhooks 2.2.0. Both passed setup upgrade, dependency injection compilation, en_US Admin asset deployment, platform checks, schema status and Webhooks status. Cart tracking, alert email and successful payload retention stayed disabled on upgrade.

| Magento Open Source | PHP | PHPUnit | Magento integration | Additional Admin checks |
| --- | --- | --- | --- | --- |
| 2.4.7-p10 | 8.3.38 | 175 tests, 1,213 assertions | 340 passed | 44 passed |
| 2.4.8-p5 | 8.4.18 | 175 tests, 1,213 assertions | 340 passed | 44 passed |

The integration checks cover queue (40), operations (42), capture (51), resilience (29), validation (65), storefront checkout (18), email alerts (12), cart tracking (18), newsletter and wishlist (17), transport (18), and redelivery and routing (30). Each installation repeated the 18 checkout checks separately under the REST, GraphQL and SOAP area configurations using Magento service calls. The additional Admin checks used the configuration schema, merged fields, backend validation, ACL registration, rendered endpoint and delivery templates, and the redelivery controller with missing consent, an invalid form key and a valid confirmation.

The same unit tests passed on PHP 8.5.3 with Magento 2.4.9 dependencies. Magento collected 657 distinct English phrases per store. PHP_CodeSniffer with the Magento2 standard and `testVersion 8.2-` reported zero errors and zero warnings across 167 files. PHPStan level 5 passed with generated Magento classes. See [dependency review](Dependencies.md) for outstanding audit findings.

### Delivery checks

- A local HTTPS receiver independently verified the raw HMAC, timestamp, test bearer credential, Unicode data, method, content type and stable IDs for POST, PUT and PATCH with JSON and form bodies. Each combination had one original and one confirmed redelivery per store. All 24 requests returned 204. The receiver compared the bytes and checked the redelivery marker. A test-only connection override routed the fixture to loopback.
- From each store, synthetic POST and PUT requests with JSON and PATCH with form data returned 200 at Postman Echo. HTTPBingo returned 429 and 403. The queue scheduled a retry and recorded a terminal failure respectively. No merchant data or real account credentials were used.
- Magento rendered the transactional alert through an intercepted mail transport. A simulated mail failure preserved the Admin inbox alert. No real mailbox, chat channel, licensed Adobe Commerce environment or live payment gateway was used in these checks.

### Routing performance

A local publisher benchmark simulated 500 changes per run with four simultaneous order topics and three destinations. One destination subscribed to all four topics, one to state changes and one to payments. Both paths produced 3,000 delivery rows per run. Results are medians of three runs per path using the same build, data and MySQL connection settings.

| Magento | Four independent publications | Grouped publication | SELECT plus INSERT statements |
| --- | --- | --- | --- |
| 2.4.7-p10 | 489.89 ms | 273.02 ms | 4,000 → 1,000 |
| 2.4.8-p5 | 455.10 ms | 254.75 ms | 4,000 → 1,000 |

Grouping reduced these SQL statements by 75% and elapsed publisher time by about 44%. The measurement excludes the rest of order processing and the network. The two-worker sample separately processed 5,000 deliveries on each store with a local sender. Every delivery had one successful attempt, a distinct ID and an erased body at the default retention setting.

### Large queues and simultaneous operator actions

The packaged module then processed 100,000 stock events per store through two local PHP workers. Verification found 100,000 distinct event IDs, 100,000 distinct delivery IDs, exactly one successful attempt per delivery and zero remaining payloads on each store.

| Magento Open Source | Attempts per worker | Longer worker duration |
| --- | --- | --- |
| 2.4.7-p10 | 50,003 + 49,997 | 98.859 s |
| 2.4.8-p5 | 49,985 + 50,015 | 119.044 s |

Four processes simultaneously confirmed the same retained success on each store. One confirmation succeeded, three were rejected as stale and the database held one extra attempt and one redelivery audit entry. On a paused endpoint the expiry job erased 5,000 copies, then one, then zero, preserving the unexpired copy. A legacy policy, profile and revision without the new fields kept their default transport and immediate erasure.

In separate REST and GraphQL area tests, the management service passed 17 and 18 checks per store respectively. These checks used simulated user roles and covered permissions, settings validation, partial updates, URL rotation, export, import and restore. They exercised the service contracts locally. Verify network endpoints with the intended production roles on staging.

The following sections describe earlier versions and separate test environments.

## 2.2.0 synchronous validation

Two disposable Magento Open Source stores started on module version 2.1.0. Both passed setup upgrade, dependency injection compilation, en_US Admin asset deployment, platform requirements, database status and the Webhooks status command. No validator was active after the upgrade.

| Magento Open Source | PHP | Unit tests | Magento integration checks |
| --- | --- | --- | --- |
| 2.4.7-p10 | 8.3.38 | 162 tests, 1,103 assertions | 245 passed |
| 2.4.8-p5 | 8.4.18 | 162 tests, 1,103 assertions | 245 passed |

The integration totals include queue (40), capture (51), operations (42), resilience (29), validation (65) and storefront checkout (18). Each store repeated the 18 checkout checks with the REST, GraphQL and SOAP area configurations. SOAP coverage used Magento service calls with its area loaded. It did not use a SOAP client.

The same unit suite passed on PHP 8.5.3 with Magento 2.4.9 dependencies. PHP_CodeSniffer with the Magento2 standard reported zero errors and zero warnings across 147 files. PHPStan level 5 passed using Magento’s generated order extension interface and resource connection factory. On each store, Magento collected 616 distinct translation phrases with identical English keys and values.

### Shopper and operator checks

- With a controlled receiver, a rejection preserved the existing cart line and the active quote. Magento created no order and did not start native payment. Approval created one virtual guest order and one offline Check / Money Order payment. The transaction rolled back the fixtures.
- Both stores also ran REST and GraphQL guest checkout against an isolated HTTPS decision service with test-only network routing. It verified all 16 signed requests, including their timestamps, IDs, Bearer credentials, product quantities and order totals where applicable. An explicit stock denial blocked a cart addition even in Fail Open. An order denial in Fail Closed preserved the active cart. Both APIs returned the local stock message. Each subsequent approval succeeded exactly once.
- Separate loopback HTTP clients added a product and submitted guest orders over both REST and GraphQL. Postman Echo returned HTTP 200 with an invalid decision. Fail Closed left the cart empty after a rejected addition. A rejected submission left the quote active with no order or payment. Observe allowed each step, creating one line, then one order with one offline payment. Each rejection remained visible in the journal, including after a REST rollback.
- Three consecutive service failures survived three rolled-back cart transactions. The fourth attempt skipped the receiver and recorded the pause. The emergency deployment setting stopped both active validators and manual tests.
- Magento Admin controller and rendering checks covered form keys, creation, synthetic testing, enabling, stale edits, escaping, hidden credentials, history and immediate disabling. A real test POST to the echo service kept the rule disabled. HTTPBingo responses 429 and 403 produced observed service errors.

### Timing and delivery checks

With no matching scope, 1,000 validation calls within one request used one SELECT on each store. Clearing the scope lookup before every call used 1,000 SELECTs. This measures the lookup path only. It does not predict storefront latency.

An isolated TLS receiver checked the exact signed Unicode request, event, request ID, Bearer header and both valid decisions. Stale IDs, truncated or oversized replies, redirects, HTTP 503 with Retry-After and a slow response exercised failure handling. Both a three-rule cart check and three additions in one request shared the 1,500 ms budget. The first call succeeded, the second timed out and the third skipped the network.

The same sequence held for three order validators sharing 2,500 ms. In the final controlled run, the cart scenarios took 1,503–1,504 ms and each order scenario took 2,503 ms, including local processing. These measurements cover the validation call only.

Two asynchronous workers per store drained 5,000 synthetic deliveries to a local sender. Each had one successful attempt and no remaining body. Separate HTTPS worker deliveries to Postman Echo and HTTPBingo produced the expected success, retry and terminal failure for 200, 429 and 403 respectively.

The public echo and status services exercise error handling. A merchant decision service, live card payments, authenticated chat destinations and Adobe Commerce still require separate acceptance. Review the [store dependency findings](Dependencies.md) and the [validation rollout procedure](Validation.md) before enabling enforcement.

## 2.1.0 queue and dashboard verification

Both isolated Magento Open Source stores started with 2.0.2 and used the updated historical dependency sets described in [Composer dependency review](Dependencies.md). Each passed schema upgrade, DI compilation, Admin asset generation, platform checks, database status and the Webhooks status command. Each passed 124 unit tests with 890 assertions and 162 Magento integration checks across queue (40), capture (51), operations (42) and resilience (29). The unit suite also passed on PHP 8.5.3 with Magento 2.4.9 dependencies.

### Local worker comparison

The same Magento Open Source 2.4.8-p5 database, PHP 8.4.18, MySQL 8.0.45 and sample harness ran both worker versions. The upgraded database included the nullable receiver deadline column for both. Each run used one worker, one endpoint and 5,000 encrypted stock deliveries. The six runs used versions 2.0.2, 2.1.0, 2.1.0, 2.0.2, 2.0.2 and 2.1.0 in that order. The timer covers draining the queue, excluding fixture creation and verification. Session counters include the final empty claim.

| Metric per 5,000 deliveries | 2.0.2 | 2.1.0 |
| --- | --- | --- |
| Drain times in seconds | 7.514, 7.611, 8.036 | 5.195, 5.904, 6.914 |
| Median seconds | 7.611 | 5.904 |
| MySQL SELECT statements | 35,005 | 20,002 |
| MySQL bytes sent to the client | 74,485,945 | 24,420,281 |

In this sample the median drain time fell by 22.4%. MySQL returned 67.2% fewer bytes and executed 42.9% fewer SELECT statements. The test sender acknowledges locally. The sample does not measure receiver processing, internet latency or sustained production throughput.

A separate Magento Open Source 2.4.7-p10 global scheduling test used ten destinations paused by the circuit breaker and two ready destinations. Both versions split 200 deliveries evenly between the two ready destinations. All ten paused deliveries remained pending. MySQL SELECT counts fell from 5,600 to 1,000. A broker stand-in confirmed that a failed publish leaves the dispatch timestamp untouched and a successful publish applies the 55-second dispatch interval.

On both stores, retention removed 4,000 expired records in the first pass and 280 in the second. The third removed none. All 14 active or recent records remained. A paused destination with ten-minute-old work no longer triggered broker fallback. An expired in-flight lease still counted as overdue.

### Two-worker load checks

| Magento Open Source | PHP | Attempts by worker | Longest worker time |
| --- | --- | --- | --- |
| 2.4.7-p10 | 8.3.38 | 50,003 + 49,997 | 81.607 s |
| 2.4.8-p5 | 8.4.18 | 50,009 + 49,991 | 119.923 s |

Each store produced 100,000 distinct event IDs and 100,000 distinct delivery IDs. Every row had exactly one successful first attempt and zero retained payloads after delivery. Production receivers still need idempotency checks.

### Delivery and reporting checks

Magento rendered the dashboard for Today and 7, 14 and 30 days. An unsupported window fell back to seven days. Checks covered the selected link, empty dates, UTC boundaries, exact 95th percentile, endpoint and history filters, the receiver pause deadline and the absence of private URL paths. Queue tests covered overlapping HTTP 429 and 503 responses, late completions, interrupted sends, an obsolete route, recovery and isolation across destinations. Worker tests covered credential rotation, unchanged payload bytes and malformed JSON.

Each store sent a synthetic test through its HTTPS worker to Postman Echo (HTTP 200) and HTTPBingo (429 and 403). Magento marked the respective deliveries as delivered, scheduled for retry and failed. The receiver pause header and concurrent completion cases used controlled responses. Two independent PHP processes on 2.4.8-p5 claimed the two allowed concurrent requests. One reported HTTP 429 with a requested pause before the other reported HTTP 204. A new process confirmed that the pause still applied and another destination could send. Adobe Commerce and authenticated chat delivery remain unverified. See the access requirements below.

## 2.0.2 dependency checks

See [Composer dependency review](Dependencies.md) for the updated stores, test results and outstanding upstream findings. The earlier checks below retain their original scope.

## 2.0.1 verification

Two isolated Magento Open Source installations used separate databases on MySQL 8.0.45, OpenSearch 2.12.0, en_US and synthetic records. Both ran without the optional KramKit integrations. These were compatibility tests with historical package locks. Composer audit reported advisories in both stores’ dependency sets. Do not reuse those locks for deployment. Assess and patch the target installation independently.

| Environment | Unit suite | Magento integration | Installation checks |
| --- | --- | --- | --- |
| 2.4.7-p10 with PHP 8.3.38 | 122 tests, 871 assertions | 40 queue, 51 capture, 34 operations | Enable, upgrade, DI compile, Admin assets, schema status and Webhooks CLI passed |
| 2.4.8-p5 with PHP 8.4.18 | 122 tests, 871 assertions | 40 queue, 51 capture, 34 operations | Enable, upgrade, DI compile, Admin assets, schema status and Webhooks CLI passed |

The same unit suite passed on PHP 8.5.3 with Magento 2.4.9 dependencies. On both older stores, Magento rendered the dashboard, editor with authentication and delivery settings, simulator, profiles, recovery and delivery details. This check included output escaping and HTTP 429 guidance. Loopback REST and GraphQL requests with the secure server flag exercised anonymous denial, the 65-topic catalog, endpoint creation and revision checks, a scoped test mutation, history filtering, zero attempts, cancellation and readback.

Each store completed a two-worker load test with 100,000 unique events, 100,000 unique deliveries, exactly one successful attempt per delivery and no remaining payloads. The receiver was local. Seeding and concurrent processing took 4.229 and 100.859 seconds on 2.4.7-p10 and 5.692 and 136.633 seconds on 2.4.8-p5. The procedure appears below.

### HTTPS delivery

Both stores used their actual queue worker and a synthetic `webhook.test` event with one-time signing material. [Postman Echo](https://postman-echo.com/get), [Hookdeck](https://hookdeck.com/docs/use-cases/receive-webhooks/quickstart), [HTTPBingo](https://httpbingo.org/) and [httpbin](https://httpbin.org/) returned HTTP 200. HTTPBingo initially refused requests missing a user agent. After the fix its status endpoints returned 429 and 403, which the worker recorded as retryable and terminal respectively.

A [Webhook.site](https://docs.webhook.site/api/tokens.html) test receiver returned 204 for both stores. The received POST body matched the decrypted queued bytes. Independent checks confirmed the timestamp signature, event, delivery ID, idempotency key and user agent. Deleting the temporary receiver returned 204 and a follow-up lookup returned 404.

The five direct chat recipes used a synthetic order and Postman Echo. The test checked their JSON shapes and HTTP delivery. A second temporary Webhook.site receiver could not be created (HTTP 403). The tests did not post to Slack, Telegram, Discord, Teams or Google Chat accounts. Provider credentials, channel permissions and downstream processing still require sandbox acceptance.

A separate loopback TLS receiver checked all five authentication modes, the exact signed Unicode body, OAuth token reuse and replacement after 401, oversized token and header rejection, Retry-After, a redirect without forwarding, an untrusted certificate, hostname mismatch and a timeout. These tests used controlled DNS routing for the local receiver only.

### Adobe Commerce verification pending

The available Composer repository returned no package for `magento/project-enterprise-edition` or `magento/product-enterprise-edition`. The Commerce project install could not start. No licensed local instance was available. Resume on an authorized disposable Adobe Commerce installation or with repository access to the licensed packages. Repeat the installation, integration, management API and HTTPS cases above with Commerce modules enabled before claiming support for that edition.

### Access for a live acceptance test

Use a dedicated, disposable store with synthetic data. Provide either a licensed Commerce staging installation and its CLI, or [Adobe Commerce Composer keys](https://experienceleague.adobe.com/en/docs/commerce-operations/installation-guide/prerequisites/authentication-keys) entitled to download the required patch level. Configure keys in the test account’s private Composer authentication store. A Cloud environment also needs scoped project and environment access. The test operator needs deployment and setup access, a fixture database, a storefront, Admin Webhooks permissions, an API test identity, worker control and outgoing HTTPS. Use a separate restricted role for access denial checks.

Use dedicated test destinations for [direct chat recipes](Designer.md). Provide permission to send a labeled synthetic order and verify receipt in the destination. A one-way webhook URL grants no general access to the chat history. For independent confirmation, use a test viewer or a redacted message receipt. Keep secrets outside source control, request logs, reports and shared conversations. Revoke test credentials after verification.

## Earlier 2.0.0 checks on Magento Open Source 2.4.9

The 2.0.0 checks used an isolated Magento Open Source 2.4.9 installation with PHP 8.4.18, MySQL 8.4.8 and en_US. The test installation used a separate database, encrypted fixture credentials and synthetic business records. Regular cron and outbound email were stopped. Tests invoked workers and scheduled service methods explicitly. No merchant destination received test data.

The module also compiled and the queue status command ran on a separate code copy without the other KramKit modules. The setup upgrade from 1.0.0 retained an encrypted Bearer configuration and an existing delivery with its original identifier and body.

| Check | Observed result |
| --- | --- |
| PHPUnit | 119 tests and 855 assertions passed on PHP 8.4.18 and PHP 8.5.3, including samples for 65 topics and all 27 recipes. |
| Native Magento integration | 125 checks passed on each of PHP 8.4.18 and PHP 8.5.3 across the queue, capture and operations fixtures. They exercise real tables and services. |
| Transaction boundaries | A native order and outbox entry were visible together inside the source transaction and both disappeared on rollback. Commit, resave, invoice, shipment, customer and product captures passed. |
| Gaps and ERP receipts | Removing a fixture delivery triggered one automatic replacement. A second scan skipped it. Manual recovery revalidated the preview. A delivered row absent from ERP receipts appeared in the comparison until its number was supplied. |
| Inventory and imports | Native mass attribute updates, physical source writes, negative and positive reservations and an indexed salability change passed. Magento appended and deleted 102 CSV products. Both paths emitted all 102 distinct IDs in batches within the 100-product cap, plus completion summaries. |
| Queue controls | Concurrency, fixed-minute rate limits, automatic pause, successful recovery, endpoint isolation, lease recovery, stale confirmation rejection, stable identities and route fencing passed. Admin inbox cooldown produced a single alert. |
| RabbitMQ 4.1 | The native dispatcher published a destination ID. The Magento CLI consumer drained the message, updated its heartbeat and respected an intervening pause. Controlled broker failure and stale consumer tests used a local response double and confirmed direct fallback. |
| Signed HTTPS | A loopback TLS receiver verified the exact body, timestamp signature and Bearer header. HTTP 429 with Retry-After led to a later HTTP 204 with an identical body and ID. OAuth client credentials and token reuse passed. A redirect was not followed and an untrusted certificate was rejected. |
| Management APIs | The authenticated REST and GraphQL scenario covered topic lists, save, update, stale revision, test enqueue, history and cancellation. Separate anonymous, customer, restricted administrator and view-only checks confirmed access boundaries. |
| Magento Admin | Created a receiver, edited a condition, previewed a masked payload, simulated an event, queued and canceled a test with zero attempts, opened a paused copy with blank credentials and paused the original. A second scenario used a real fixture order, checked each rule, reviewed one missing delivery, queued and canceled it, and confirmed the ERP receipt difference disappeared. |
| Optional modules | Verified selected Order Export job creation, Checkout Fields counts without answers, EU VAT decision metadata without registration numbers, Store Health findings and scan events, plus published and blocked Product Feed run events. No external export or feed publication was performed. |
| Extension contract | Loaded the documented topic through Magento DI. A typed custom publication succeeded and a field outside its declared shape was rejected. |

## Build and static checks

For 2.0.1, PHP_CodeSniffer 3.13.6 with the Magento2 standard and `testVersion 8.2-` reported zero errors and zero warnings, both on the 103 PHP and PHTML files and on all 124 files selected by the full standard. The original PHP and template baseline had 711 warnings. The complete scan also identified two GraphQL argument names, now corrected. No additional rule exclusions or warning suppressions were used. The coding standard itself prints deprecation notices for legacy sniffs.

~~~sh
vendor/bin/phpcs --standard=Magento2 --runtime-set testVersion 8.2- --extensions=php,phtml app/code/KramKit/Webhooks
vendor/bin/phpcs --standard=Magento2 --runtime-set testVersion 8.2- app/code/KramKit/Webhooks
~~~

All 465 per-file translation phrases compiled to their original keys on both Magento versions. PHPStan level 5 used Magento’s generated order extension interface. The release checks also cover Composer validation, PHP and JavaScript syntax, English source text, internal guide links, ZIP integrity and extraction into the isolated stores.

## Repeatable tests

Use a disposable Magento root, an empty Webhooks installation and a working storefront. Stop cron, consumers and custom webhook workers first. These tests create data, exercise real Magento observers, and can invoke other installed modules. Never use a production store.

~~~sh
module=app/code/KramKit/Webhooks
vendor/bin/phpunit --do-not-cache-result --bootstrap "$module/Test/bootstrap.php" "$module/Test/Unit"
export WEBHOOKS_TEST_STORE=disposable
php "$module/Test/Integration/Queue.php"
php "$module/Test/Integration/Capture.php"
php "$module/Test/Integration/Operations.php"
php "$module/Test/Integration/Resilience.php"
php "$module/Test/Integration/Validation.php"
php "$module/Test/Integration/Checkout.php"
php "$module/Test/Integration/Alerts.php"
php "$module/Test/Integration/Carts.php"
php "$module/Test/Integration/Engagement.php"
php "$module/Test/Integration/Transport.php"
php "$module/Test/Integration/Redelivery.php"
php "$module/Test/Integration/NativeEvents.php"
php "$module/Test/Integration/Changes.php"
php "$module/Test/Integration/Checkout.php" changes
~~~

The engagement fixture requires Magento Newsletter and Wishlist. Disable external email delivery for the entire disposable store. The transport and redelivery fixtures use controlled senders. The queue fixture uses a sender double. The capture fixture saves and rolls back real domain models and cleans up its committed test order. The operations and resilience fixtures roll back their test data. The validation fixture uses controlled DNS and responses, commits one temporary rule to test transaction isolation, and removes its records. The checkout fixture needs the default storefront, working stock indexes, a shared database and the offline Check / Money Order method. It submits a native guest order and rolls back its transaction. Sequence numbers can advance. The separate HTTPS, broker, API, Admin and optional-module scenarios above require their respective services and test identities.

## Throughput experiment

The included load fixture writes 100 batches of 1,000 physical stock snapshots. Two independent PHP processes share the same destination. Each claims, decrypts, validates and completes jobs through the Magento queue. The test sender returns HTTP 204 locally. The verification step checks database counts, distinct IDs, individual attempt records and body erasure, then removes the fixture endpoint.

~~~sh
export WEBHOOKS_TEST_STORE=disposable
fixture=app/code/KramKit/Webhooks/Test/Integration/Load.php
php "$fixture" seed
php "$fixture" drain &
first=$!
php "$fixture" drain &
second=$!
wait "$first"
wait "$second"
php "$fixture" verify
~~~

For a single-worker sample with 5,000 deliveries, use the following commands on an empty test installation. Each drain reports the changes in MySQL session counters. Verify the fixture before starting the next run.

~~~sh
export WEBHOOKS_TEST_STORE=disposable
fixture=app/code/KramKit/Webhooks/Test/Integration/Load.php
php "$fixture" seed sample
php "$fixture" drain sample
php "$fixture" verify sample
~~~

The first large run revealed a queue selection query that scanned increasing amounts of history. After changing selection, a complete run drained 100,000 deliveries in 117.03 seconds. A repeat using the included harness queued 100,000 rows in 4.354 seconds and the two workers completed 49,998 and 50,002 attempts in 85.857 seconds. Both complete runs had 100,000 unique events and deliveries, one successful attempt each and no remaining bodies. Local timings depend on the database and machine. They exclude remote HTTP, production network latency and provider limits.

## Deployment-specific checks

- Test the target Magento patch level, edition, installed extensions, database topology, PHP version, certificate trust and network egress. The Open Source matrix covers only the patch levels listed above. Adobe Commerce verification is pending.
- Run the selected connector against a sanctioned test tenant. The 27 mappings comprise five direct formats and 22 workflow or relay starting points. The local tests validate payload generation. Real provider accounts, receiver permissions and downstream field requirements vary.
- Confirm actual cron schedules, consumer supervision, backlog thresholds, backup restoration and business deduplication. DNS and loopback routing were controlled in the TLS test.
- Check the event coverage guide before relying on direct SQL, custom imports or post-processing hooks. The default envelope does not guarantee ordered, exactly-once processing. Reconcile business records independently of HTTP responses.
