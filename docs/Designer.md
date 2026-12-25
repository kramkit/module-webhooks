# Endpoint designer and event simulator

Select at least one event in the endpoint subscription to populate the field pickers. Each event has its own field allowlist. The list includes event metadata, permitted snapshot fields, and fields from registered custom topic definitions. Check the sample for each subscribed event before saving.

## Conditions

The endpoint accepts all events within its subscription when the designer has no condition group. Choose **All conditions (AND)** to require every child condition, or **Any condition (OR)** to require one. Groups can contain conditions and other groups.

For example, choose **All conditions (AND)** and add a grand total of at least 100 and a currency code equal to EUR. Add an **Any condition (OR)** group with country code equal to NL and country code equal to DE. The result selects orders of at least EUR 100 shipping to either country. Orders without a shipping address use the billing country when available.

Text comparisons are exact and case sensitive. Use a period as the decimal separator and add an explicit currency condition when comparing monetary values across stores. For list comparisons, enter one value per line. A positive line-item comparison succeeds when any line satisfies it. A negative comparison requires at least one value and succeeds only when none satisfy the underlying positive comparison. Two line-item conditions in the same group may match different lines. Category IDs reflect current catalog membership when the snapshot is taken. A field unavailable on the current event fails the condition. **Has no value** matches a declared event field when its value is absent, null, or an empty list.

## Payload and privacy

The standard event envelope includes event and delivery identifiers, topic, occurrence time, store view, and the protected source data. Choose **Build Custom Payload** to replace that structure with a JSON object. Each named JSON field can contain an event value, a fixed number, text, boolean or null, a nested object, an array, or a message built from text segments and event fields. Choose **Repeat for each item** to build an array that follows an event collection. Choose line fields inside the repeated item, and use the line and parent line IDs when mapping bundles or configurable products. For other events, unavailable values render as null and unavailable collections render as empty arrays.

**Mask** replaces a populated source value with `[redacted]` before the output is built. **Omit** removes the field from the standard envelope and removes direct references to it from custom objects or arrays. An omitted field contributes no text to a composed message. Empty objects remain JSON objects. Type-sensitive receivers may require omission or a different field when a value is masked. Private source fields such as the order customer identifier and shipment tracking number are masked by default. Built-in snapshots exclude contact details, payment credentials and addresses. Declared custom topic fields are also subject to privacy handling. Use destination authentication settings for secrets and review any fixed text before saving.

## Preview and verification

Use **Preview Draft** for a synthetic sample of a subscribed event with the unsaved conditions, payload and privacy settings. The standalone **Webhook Event Simulator** uses saved endpoint subscriptions and scope settings to show which endpoints would match and why others are excluded. Open **Condition results** to see the pass or fail result for every rule and nested group without exposing comparison values. Open a result’s **JSON payload** to inspect the protected body. The simulator can use any available synthetic event and store view, or use a current Magento order as an **Order created** sample. Enter the numeric entity ID from the admin order URL. Existing-order sampling also requires the Magento permission to view sales orders.

Simulation makes no external request and creates no queue entry. The event and delivery identifiers shown belong to the simulation. A configured delivery test from the dashboard sends a synthetic event to the selected receiver. Review receiver credentials, workflow actions, destination data handling and the sample payload before using a delivery test.

## Connector recipes

Choose a recipe and click **Apply Recipe** to replace the draft’s JSON mapping and select its sample event if needed. Review the other selected events because a recipe can rely on fields from its sample topic. Enter the receiver URL and authentication details separately. Each recipe is an editable mapping with setup guidance.

| Direct receiver | Setup |
| --- | --- |
| Slack | Use your Slack app’s Incoming Webhook URL. The payload sets `text` and uses plain text formatting. [Slack Incoming Webhooks](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/) |
| Telegram | Use the bot’s `sendMessage` URL, grant it chat/channel permission, and replace the placeholder `chat_id`. [Telegram Bot API](https://core.telegram.org/bots/api#sendmessage) |
| Discord | Use your channel webhook URL. The payload fills `content` and disables automatic mentions. [Discord Execute Webhook](https://docs.discord.com/developers/resources/webhook#execute-webhook) |
| Microsoft Teams | Use a Teams Workflows webhook set up for external requests. The payload supplies an Adaptive Card attachment. Choose the permitted webhook authentication mode in Teams. [Microsoft Teams connector](https://learn.microsoft.com/en-us/connectors/teams/#when-a-teams-webhook-request-is-received) |
| Google Chat | Use your Chat space’s incoming webhook URL. The body supplies the message `text`. [Google Chat incoming webhooks](https://developers.google.com/workspace/chat/quickstart/webhooks) |

For live testing, provide a Slack incoming webhook bound to a test channel, a Discord channel webhook, a Google Chat space webhook permitted by the Workspace administrator, or a Teams Workflows trigger with an active channel posting step. Verify the Teams trigger’s authentication mode. An organization-restricted trigger needs an accepted Microsoft identity and token. A Telegram test requires a dedicated bot token and chat ID. Start a private bot chat first, or grant the bot posting rights in the target group or channel. Confirm delivery in each destination. Use a secret manager or the encrypted endpoint form for credentials.

The other recipes send deliberately simple staging data to your HTTPS workflow trigger or relay. Configure authentication, existing record lookups, currency and taxes, identifier mappings, and the downstream action in that workflow. The recipe names identify their intended outcome and the form shows the destination setup.

| Workflow area | Included recipes |
| --- | --- |
| Automation | Make fulfillment, Zapier invoices, n8n order routing, Power Automate billing, Pipedream inventory, Workato refunds |
| Spreadsheet and catalog | Google Sheets order register, Airtable catalog review |
| CRM and ERP | HubSpot order activity, Salesforce order intake, Dynamics 365 handoff, NetSuite order staging, Odoo order staging, SAP Business One fulfillment |
| Accounting and operations | QuickBooks invoice staging, Xero credit notes, Jira payment review, warehouse pick list, ShipStation shipment reconciliation, product feed operations |
| Data ingestion | Snowflake stock events, BigQuery order lifecycle |

Use the production webhook URL in active workflows. Google Sheets, CRM, ERP and accounting recipes expect a workflow or relay that handles the downstream API, its authentication and any required domain values. Reference setup guides for [Make custom webhooks](https://help.make.com/webhooks), [Zapier Webhook triggers](https://help.zapier.com/hc/en-us/articles/8496288690317-Trigger-Classic-Zaps-from-webhooks), [n8n POST Webhooks](https://docs.n8n.io/integrations/builtin/core-nodes/n8n-nodes-base.webhook/) and [Google Sheets authenticated append requests](https://developers.google.com/workspace/sheets/api/reference/rest/v4/spreadsheets.values/append).
