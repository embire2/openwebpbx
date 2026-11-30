# Extension calling settings API

Use the configured PBX's domain UUID and a token scoped to that PBX or its tenant. Read settings with `pbx:read` and save with `pbx:write`. Each save changes only the supplied fields and validates referenced numbers and greetings in the selected PBX. See [API keys and scopes](reseller-api-v2.md).

## Routing destinations and phone system setup

`GET /api/v2/pbx/{domain_uuid}/actions/routing-destinations` returns destination keys and display names from the PBX. The list includes eligible voicemail boxes, extensions, ring groups, queues, receptionists and the external number option. Use these choices when preparing a route.

| Setting | API path under `/api/v2/pbx/{domain_uuid}` |
| --- | --- |
| Extensions | `/users` and `/users/{number}` |
| Digital Receptionists | `/receptionists` and `/receptionists/{number}` |
| Call queues | `/queues` and `/queues/{number}` |
| Ring groups | `/ring-groups` and `/ring-groups/{number}` |
| Company hours, breaks and holidays | `/office-hours/{department}` |
| Temporary company opening override | `POST /actions/hours-override` |
| Test where an incoming call will go | `POST /actions/route-preview` |
| Recordings and voicemail audio | `GET /actions/media?category=recordings` or `category=voicemails`, then `GET /audio/{media_uuid}` |

## Forwarding

Use `GET` or `POST /api/v2/pbx/{domain_uuid}/extension-forwarding/{number}`. The default profile is the extension's active profile. To work on a different profile, pass `profile` in the query for `GET` or in the request body for `POST`. Editing a profile leaves the extension's current availability in place.

For a profile that rings, the route reasons are `NoAnswer`, `Busy` and `NotRegistered`. Each has an `all` destination and can have an `internal` exception. For an away profile the reasons are `Internal` and `External`, with an `outside` exception for closed hours. Pass `null` for an exception to use the `all` destination again.

Configure `timeout` in seconds from 1 to 600 for ringing profiles and use a JSON boolean for `ring_mobile`. Use `auto_status` for automatic status changes based on the company's schedule and `internal_after_hours` to keep direct internal calls ringing after hours.

```json
{
  "profile": "Available",
  "timeout": 25,
  "routes": {
    "NoAnswer": { "all": { "type": "VoiceMail", "number": "1000" } },
    "Busy": { "internal": { "type": "Extension", "number": "1001" } }
  }
}
```

A destination uses `type` and, when it targets a PBX object, its `number`. To dial a telephone number using the PBX outgoing rules, send `{"type":"External","external":"+27110000000"}`. To end the call, send `{"type":"None"}`.

## Voicemail

Use `GET` or `POST /api/v2/pbx/{domain_uuid}/extension-voicemail/{number}`. The response includes the mailbox status, current delivery address, enabled delivery mode, selected greeting and saved greetings for this extension.

Write any combination of `enabled`, `email_mode` and `greeting_id`. Delivery modes are `None`, `Notification`, `Attachment` and `AttachmentAndDelete`. A mail mode uses the mailbox's existing delivery address or the email on the extension. Send the greeting ID as a string, or an empty string to use the default. Disabling voicemail or choosing the default keeps saved greetings and messages.

```json
{"enabled":true,"email_mode":"Attachment"}
```

To record or generate a new greeting, use the reusable greeting operations. [Greetings API](reseller-api-v2.md#features-and-endpoint-families).

## Company hours routing

Use `GET` or `POST /api/v2/pbx/{domain_uuid}/extension-office-routing/{number}`. Set `enabled` to true to use the extension's primary company group. Use `in_office` and `out_of_office` to select destinations. A `null` destination continues with the normal extension call rules. Office hours, holidays and breaks are saved on the group.

```json
{
  "enabled": true,
  "in_office": null,
  "out_of_office": { "type": "VoiceMail", "number": "1000" }
}
```

## Call recording

Use `GET` or `POST /api/v2/pbx/{domain_uuid}/extension-recording/{number}`. Choose `off`, `external` for outside calls or `all` for internal and outside calls. Existing recordings stay available through the media API.

```json
{"mode":"external"}
```
