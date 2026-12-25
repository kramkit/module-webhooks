# Cart abandonment and recovery

Cart tracking is disabled by default. Open **Stores → Configuration → Services → KramKit Webhooks → Abandoned Cart Events**. Choose a store scope and set **Track Cart Activity** to **Yes**. Set the inactivity period to 1–10,080 minutes. The default is 60 minutes. Subscribe an enabled endpoint to `cart.abandoned`, `cart.recovered`, or both. A recovery-only subscription still tracks abandonment so the recovery has a reference.

The store settings are `kramkit_webhooks/cart/enabled` and `kramkit_webhooks/cart/inactivity_minutes`. They follow Magento configuration inheritance.

After a native save of an active, nonempty cart in an eligible store, the module records when the cart was last saved. A later save restarts the inactivity period. The Magento cron job checks tracked carts each minute. It verifies that a due cart is still active, has items, and has no saved order. An empty, inactive, expired, or already converted cart is removed from consideration. Pre-existing carts become eligible when they are next saved. Cron delays and large queues can delay detection after the inactivity period ends.

## Event data

`cart.abandoned` records the first detected abandonment during the tracked lifecycle.

```json
{
  "cart_reference": "52bd0fdd00be62d4d530e0264b00752b",
  "last_activity_at": "2026-12-25T10:00:00Z",
  "abandoned_at": "2026-12-25T11:00:00Z",
  "items_count": 2,
  "currency": "USD",
  "grand_total": "29.9900"
}
```

`cart.recovered` records the creation of a non-canceled order for a previously abandoned cart in the same store. Order totals reflect the order as saved. Later order updates do not emit another recovery.

```json
{
  "cart_reference": "52bd0fdd00be62d4d530e0264b00752b",
  "abandoned_at": "2026-12-25T11:00:00Z",
  "recovered_at": "2026-12-25T11:15:00Z",
  "currency": "USD",
  "grand_total": "29.9900"
}
```

Use `cart_reference` to correlate the events. The module generates it independently of the quote ID and the guest cart token. The payload omits customer, address, coupon, product, quote ID, and order ID fields. Existing endpoint filters and delivery rules apply to both events.

Tracking expires 30 days after the last pending cart activity or detected abandonment. The module retains the reference through ordinary edits after abandonment. Emptying the cart, changing stores, or starting a fresh lifecycle after expiry clears the reference. Delivery history follows the outbox retention settings.
