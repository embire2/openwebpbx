# Hotel minibar

Hotel Minibar links room consumption to an occupied hotel stay. It records a room, a folio from the hotel system, a catalog item and a quantity. A connected hotel system can then post that entry against its own folio. The hotel system supplies prices, tax and payment rules.

## Record an item

1. Open **Hotel Services → Minibar**. A PBX administrator manages the item catalog. Use each item's code in the hotel system.
2. Check in the guest under **Hotel Services**. Select the room in **Minibar**, then enter the matching hotel folio reference on its first entry. Later entries reuse the reference. A room move carries the reference to the destination room with the existing stay.
3. Choose the item and enter a quantity of 1–99. **Record item** saves it for delivery. A receptionist can record items only for rooms in their departments. Each entry preserves its original room, stay, item and quantity.
4. Review **Recent minibar entries**. **Waiting for hotel system** means the hotel system has yet to acknowledge the entry. **Posted** shows its posting reference.

Checkout leaves recorded entries available to the hotel system. A subsequent guest receives a new stay identity. Corrections to posted charges belong in the hotel system's ledger.

## Record an item from a housekeeping phone

A PBX administrator enables the housekeeping dial code and authorizes its phones in **Hotel Services → Phone menus**.

1. Use a 1–4 digit catalog item code for phone entry. In Minibar select the checked-in room, enter the matching hotel folio and select **Link folio for phone entry**.
2. From an approved housekeeping phone, dial the housekeeping code. Enter the room extension. Press 5 for Minibar when offered.
3. Enter the item code, quantity and a 1–8 digit receipt number. Press the pound key after each entry. Choose a different receipt for each new item posting within this stay. Keep the same receipt if you need to retry an interrupted entry.
4. Listen to the readback and press 1 to confirm. Minibar shows the receipt beside the resulting charge. A receipt replay with altered details is refused.

## Connect a hotel system

A PBX administrator can select **Create connector key** on the Minibar page. Create a key for one PBX with **Post minibar entries from one PBX to a hotel system** as the only permission. The server displays the complete key once. Save it privately in the connector configuration. The key uses the normal expiration, rotation and revocation controls. Replacing a key preserves pending entries.

The **Hotel Minibar** page displays the endpoint address. Its path is `/app/pbx_hotel_minibar/pms.php`. The connector calls this endpoint over HTTPS with the key in the `Authorization: Bearer` header. The endpoint requires a current key limited to one active PBX. Its request format is versioned using the `schema` field.

| Request | Result |
| --- | --- |
| `GET` | Returns `{"schema":1,"pending":[…]}` with up to 100 oldest pending items. Poll again after acknowledging them. |
| `POST` with `Content-Type: application/json` | Acknowledges one entry and returns `schema` and the `posted` record. The body must contain only `event_uuid` and `posting_reference`. |

Each pending item has a permanent `event_uuid`, stable `stay_uuid`, `stay_started_at`, `room_number`, `folio_reference`, `item_code`, `item_name`, `quantity` and `created_at`. Send the charge to the matching hotel folio using its item code and quantity. Example acknowledgement:

```json
{
  "event_uuid": "d6efc8c0-d47f-4926-8080-79ba845cd7ee",
  "posting_reference": "PMS-52473"
}
```

Persist `event_uuid` as an idempotency key in the hotel posting transaction or use the hotel's native idempotent posting API. A connector must be able to recover the posting reference for an event already applied to the ledger. This makes it safe for the connector to retrieve the same event after an interruption and send the same acknowledgement. Acknowledging a saved event again returns its original posting time. A different reference for a posted event returns `409`. Another PBX's event returns `404`. Retry temporary failures with backoff and respect `Retry-After` on `429`. Operators can rotate an invalid or expired key in **API Keys**.

The supported interface is this authenticated pull-and-acknowledge contract. Vendor-specific Fidelio/FIAS and Mitel connectors have separate roadmap items. Test posting, interrupted acknowledgements and ledger reconciliation with the connected hotel system before using live folios.

## Recovery

A full-server backup includes the minibar tables. Tenant setting restores preserve the current minibar ledger, current room stays and current connector keys. Full-server restore revokes API keys. When reconnecting a replacement server, keep the original hotel ledger and its recorded event IDs so replayed charges keep their original posting references. Reconcile any gap between the recovery point and the hotel ledger before re-entering charges.

## Announcements

The handset prompts use FFmpeg Flite and the slt voice in mono 8 kHz PCM.

| File stem | Text |
| --- | --- |
| minibar-item | Enter the minibar item code, then press the pound key. |
| minibar-quantity | Enter the quantity, then press the pound key. |
| minibar-receipt | Enter a receipt number from one to eight digits, then press the pound key. Reuse this receipt number if you retry the same entry. |
| minibar-review-item | Item code. |
| minibar-review-quantity | Quantity. |
| minibar-review-receipt | Receipt number. |
