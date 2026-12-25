# Newsletter and wishlist events

Subscribe an enabled endpoint to an engagement topic to receive events when the corresponding Magento module is active. Magento's normal save and delete transactions also write the webhook outbox. The store ID in the envelope comes from the saved record. Engagement events require a storefront store ID.

| Topic | When Magento queues it | Event data |
| --- | --- | --- |
| `newsletter.subscribed` | A newsletter subscription becomes active through direct opt-in or successful confirmation. | `{"status":"subscribed"}` |
| `newsletter.unsubscribed` | An active subscription changes to unsubscribed. | `{"status":"unsubscribed"}` |
| `wishlist.item_added` | Magento creates a wishlist item row. | `{"product_id":42,"qty":2}` |
| `wishlist.item_removed` | Magento deletes a wishlist item through its native item model. | `{"product_id":42,"qty":2}` |

Pending newsletter confirmation and re-saving the existing status produce no event. Updating the quantity or comment on an existing wishlist item also produces no event. A wishlist removal reports the last stored quantity. Database cascades that delete wishlist items bypass the native item event.

The payloads contain the listed fields only. Newsletter webhooks support aggregate activity reporting. Wishlist webhooks identify the catalog product, which supports product-level reporting.
