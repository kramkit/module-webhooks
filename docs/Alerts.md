# Delivery alerts

KramKit Webhooks records endpoint health notices in the Magento Admin inbox by default. To also receive email, open **Stores > Configuration > Services > KramKit Webhooks > Delivery Alerts** in the default configuration scope. Set **Send Email Alerts** to **Yes**, enter a single mailbox in **Recipient Email**, and select a Magento store email identity in **Sender**. The initial sender is **General Contact**. Set the identity name and address in **Stores > Configuration > General > Store Email Addresses** at the default scope.

Email uses Magento's transactional mail transport. The monitor runs every five minutes and sends an alert for each enabled endpoint with **Notify the Admin inbox of failures and backlog** selected and an issue that meets the one-hour cooldown. The Admin inbox and email share that cooldown. Each message includes the endpoint ID, monitor findings and the location of the Webhooks dashboard in Admin.

If the recipient or sender is invalid or mail delivery fails, the Admin inbox retains the notice and Magento records a warning with the endpoint ID. The monitor can attempt email again after the cooldown if the endpoint still needs attention. Open **System > Tools > KramKit Webhooks** to investigate.
