# Scheduled DID destinations

## Plan incoming calls in advance

In Admin 1.0.24 on Debian or Windows Server 1.0.39, open **Admin → Voice & Chat → DID Numbers**. Choose **Schedule routes** beside the number. The same link appears under the SIP trunk’s incoming numbers. For an earlier build with dated routing, edit the number and continue to **Destination**. The original choices are an enabled extension or an external number.

1. Leave the usual destination and office hours in place for calls outside the planned times.
2. Choose **Add scheduled destination**. Set the start and end on the calendar in the displayed PBX timezone. Choose an extension, voicemail, queue, ring group, digital receptionist, supported PIN menu, external number or **End Call**.
3. Add another range or use **Copy to next day**. Each copy is a separate entry that you can edit or remove. Remove past entries to free up space.
4. Choose **Review** to check the routes in time order, then **Save Incoming Number**. To cancel a planned route later, remove that row and save again.
5. Look for the next change in **DID Numbers**. Under **Call Routing → Where Will This Call Go?**, choose the incoming number and a date and time to check the saved destination. This previews the first destination. Forwarding, queue hours and availability can affect the final answer.

For example, schedule reception on 4 January from 08:00 to 12:00 and the support queue from 12:00 to 16:30. A new call at 12:00 reaches the queue. At 16:30 the usual routing resumes. Calls already connected stay connected.

The PBX allows up to 20 date ranges per incoming route. The start time is inclusive and the end time is exclusive. Ranges cannot overlap. A range can span more than one day, and adjacent ranges can switch immediately. Enter the times in the PBX timezone shown on the form. For locations with daylight saving, choose times that occur only once on that date.

An active Call Me Back service takes priority. Outside the specified ranges, calls follow the normal destination, office hours, and holiday settings. If a target is removed or disabled before its turn, calls follow the usual routing. External destinations follow the existing outbound calling rules. **Record All Calls** applies to the incoming route throughout, including scheduled destinations.

## Scoped API

Read `schedule_destinations` from `actions/did-editor` for the available destination keys on this PBX. The scoped DID API accepts `scheduled_routes` in the existing create and update requests. It returns the corresponding windows in the DID listing and editor. An omitted field keeps the saved windows and an empty array clears them. Send all windows when replacing a schedule. Reads and writes use the PBX timezone and the existing revision check protects edits made while the configuration changes.

```json
{
  "scheduled_routes": [
    {
      "start_at": "2027-01-04T07:00",
      "end_at": "2027-01-04T10:00",
      "destination": "Extension:1000"
    },
    {
      "start_at": "2027-01-04T10:00",
      "end_at": "2027-01-04T16:30",
      "destination": "External:",
      "external": "+27110000000"
    }
  ]
}
```
