# Scheduled DID destinations

Open **DID Numbers**, select the number, and go to **Destination**. Choose the usual destination and add each temporary route under **Scheduled destinations**. Give each date and time range an enabled extension or an external phone number. Review the start, end, and destination before saving.

The PBX allows up to 20 date ranges per incoming route. The start time is inclusive and the end time is exclusive. Ranges cannot overlap. A range can span more than one day, and adjacent ranges can switch immediately. Enter the times in the PBX timezone shown on the form. For locations with daylight saving, choose times that occur only once on that date.

An active Call Me Back service takes priority. Outside the specified ranges, calls follow the normal destination, office hours, and holiday settings. An extension that has since been disabled also leaves the normal routing in effect. External destinations follow the existing outbound calling rules. **Record All Calls** applies to the incoming route throughout, including scheduled destinations.

The scoped DID API accepts `scheduled_routes` in the existing create and update requests. It returns the corresponding windows in the DID listing and editor. An omitted field keeps the saved windows and an empty array clears them. Send all windows when replacing a schedule. Reads and writes use the PBX timezone and the existing revision check protects edits made while the configuration changes.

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
