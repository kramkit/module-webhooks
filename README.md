# KramKit Webhooks for Magento 2

> [Guide](https://kramkit.com/extensions/webhooks/#guide-2.4.0) · [Screenshots](https://kramkit.com/extensions/webhooks/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/webhooks/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=webhooks)

Send signed JSON or form notifications from Magento to a warehouse, ERP, CRM, chat channel or automation workflow. Build a payload from order lines, preview which receivers match an order, and recover failed or missing deliveries from Magento Admin.

Check a cart addition or order submission with a trusted HTTPS service before Magento proceeds. Start with a labeled test while the rule is disabled, then observe real decisions before enforcing them. See [Synchronous validation](docs/Validation.md).

**2.4.0** · KramKit_Webhooks · kramkit/module-webhooks · [MIT license](LICENSE)

The module includes 71 built-in topics, 27 editable mappings, five optional KramKit integrations, role-controlled management APIs and an encrypted database outbox. Magento cron works on its own. A Magento message queue consumer can distribute work through RabbitMQ. The standard interface needs no storefront theme changes or hosted subscription. Validation requires a compatible decision service.

Track abandoned carts and their recovery by reference, follow newsletter and wishlist activity, and receive email when a destination needs attention. For a receiver that needs another copy of a successful request, enable time-limited encrypted retention before delivery. Cart tracking, alert email and retention all start disabled.

Bind a Magento or extension event by name in Admin, preview an explicit set of typed fields and observe matching dispatches before queueing any data. Optionally authorize a validator to sign a quantity reduction or select a local fulfillment route. Existing validation rules remain approval and denial only.

## Installation

Start with a backed-up staging store. The Composer manifest targets PHP 8.2 or later in the 8.x series and Magento framework 103.0.7 or later in the 103.x line. Match PHP to your Magento release. The [manifest](composer.json) lists the precise dependencies, including Magento Inventory, Import/Export, Admin Notification, Message Queue, REST and GraphQL. Use a shared Magento database connection for transactional capture. Configure Magento cron, PHP cURL with a trusted CA bundle, and outgoing HTTPS access to approved receivers.

The DNS resolver uses `egulias/email-validator` 4.0.4 or later in the 4.x series. Composer installs it with the module. For manual ZIP installations, first check `composer show egulias/email-validator` in the Magento root. If missing or older, run `composer require "egulias/email-validator:^4.0.4"` on staging and review the dependency changes before deployment.

Run Composer from the Magento root as the filesystem owner.

~~~sh
composer require kramkit/module-webhooks:2.4.0
~~~

For a manual installation, extract the ZIP into an empty `app/code/KramKit/Webhooks` directory. Keep only one installed copy.

After installing through Composer or ZIP, enable the module and apply the Magento setup steps.

~~~sh
bin/magento module:enable KramKit_Webhooks
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f --area adminhtml en_US
bin/magento cache:clean
bin/magento setup:db:status
bin/magento kramkit:webhooks status
~~~

Check [verification and limits](docs/Verification.md) before production rollout.

## First successful delivery

1. Prepare a staging receiver with a public HTTPS URL and a unique shared signing secret. Have the receiver save the delivery ID once before acknowledging the request.
2. Open **System → Tools → KramKit Webhooks**. Add an endpoint for **Order created**, enter its connection details and select a store. Review a sample in the designer and save.
3. Simulate an order and inspect the routing decision and protected JSON. The simulator creates no message. Enable the endpoint and queue a test only when the receiver can safely accept real traffic.
4. Wait for cron or run the worker for the chosen endpoint. Confirm the same delivery ID and HTTP 2xx status in the delivery detail and the receiver log. Check the actual business record separately.

## Auditing a store

The optional [Composer audit helper](docs/Dependencies.md) checks the Magento project lock and can prepare targeted dependency updates on the tested Open Source releases. Installing Webhooks alone does not update the store lock. Several findings remain constrained by Magento. Review the results before rollout.

## Upgrading to 2.4.0

Back up the database and matching encryption key. Pause cron and consumers, enter maintenance mode and replace the module files. Run setup upgrade, recompile dependency injection, deploy en_US Admin assets and clean the cache using the installation commands above. Restart long-running PHP workers. Recompilation refreshes dispatcher plugins and generated proxies.

Setup creates `kramkit_webhook_binding`, adds two policy columns to the validator table and adds the nullable `kramkit_fulfillment_route` column to `sales_order`. Test the schema change on a production-sized staging copy. Keep a backup of order routing data before any rollback that could drop this column. No new event source or writable response field is enabled automatically.

Review the **Map Magento events to webhook topics** and **Configure signed cart and order changes** permissions, including roles with inherited access. Test the receiver and the store's actual checkout before enforcement.

### Additional changes since 2.2.x

Back up the database and matching encryption key. Deploy the files in maintenance mode, run the setup and deployment commands above and restart long-running workers. Setup adds the cart tracking table, delivery acceptance and expiry columns, an expiry index and an attempt marker. Existing destinations keep POST, JSON, a 10-second request timeout and immediate erasure on success. Previously erased requests cannot be redelivered. Changing a destination URL now requires a different signing secret.

Review the new permissions for successful redelivery and for cart and email configuration. Check the optional Magento Newsletter and Wishlist modules before subscribing to their events. Review the [retention policy](docs/Merchant.md) with your data protection team before enabling redelivery.

### Additional changes since 2.1.x

Setup adds separate validator and decision tables. No validation rules are created automatically.

Grant the dedicated validation permission only to operators trusted to choose receivers and control checkout. Start with a staging receiver and a disabled rule. Review the [decision contract and rollback steps](docs/Validation.md) before enabling enforcement.

### Additional changes since 2.0.x

Back up the database and matching encryption key. Stop workers and scheduled dispatch while replacing files. Run `bin/magento setup:upgrade` before starting the new code. It adds a nullable receiver pause deadline to the endpoint table. Existing destinations start without a receiver pause. A positive Retry-After on HTTP 429 or 503 now pauses new sends to that destination for up to one hour. Review limits on staging, recompile, deploy Admin assets, clean caches and restart consumers.

### Additional changes since 2.0.0

Check the DNS dependency before replacing files. Change the GraphQL argument `endpoint_id` to `endpointId` in `kramkitWebhookHistory` and `kramkitWebhookQueueTest`. Input objects and response fields keep their original names. Review custom code that directly instantiates internal models or calls their former static helpers.

## Upgrading from 1.0.0

Drain queued deliveries, stop workers and back up the database and matching Magento encryption key. Replace the old directory with the new package to remove retired observers. Run setup, compilation, Admin asset deployment and cache cleaning. Restart long-running consumers. Existing encrypted connections and queued messages keep their IDs and bodies. Historical rows can lack source and event metadata added by this version.

New captures use expanded snapshots and privacy defaults. Customer and tracking identifiers may be masked. Verify field types, subscriptions, deduplication and receiver behavior against staging samples. Routing changes invalidate outstanding work. Automatic order reconciliation starts disabled. The release history and operations guide describe recovery and rollback.

## Guides

- [Merchant setup, monitoring and recovery](docs/Merchant.md)
- [Cart abandonment and recovery](docs/Carts.md)
- [Newsletter and wishlist events](docs/Engagement.md)
- [Delivery alerts by email](docs/Alerts.md)
- [Magento and extension events by name](docs/NativeEvents.md)
- [Signed quantity and fulfillment changes](docs/ResponseChanges.md)
- [Synchronous cart and order validation](docs/Validation.md)
- [Visual designer, simulator and connector recipes](docs/Designer.md)
- [Event coverage, transaction boundaries and custom publishers](docs/Events.md)
- [Authentication, headers and diagnostics](docs/Authentication.md)
- [Receiver integration and signature verification](docs/Integration.md)
- [REST and GraphQL management](docs/Api.md)
- [Dependency updates and outstanding Composer findings](docs/Dependencies.md)
- [Verification results and repeatable tests](docs/Verification.md)
- [Release history](CHANGELOG.md)
