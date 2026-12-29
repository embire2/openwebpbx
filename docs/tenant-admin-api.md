# Tenant administration API

The hosted tenant API is available at
`https://call.openweb.co.za/api/v2`, with its own searchable reference at
[call.openweb.co.za/api-docs](https://call.openweb.co.za/api-docs).
The page also downloads an OpenAPI document using the installation's configured
API address. Documentation does not require an API key or expose customer data.

## User Setup Wizard

Use `GET /pbx/{domain_uuid}/user-wizard` with `pbx:read` for a fresh request UUID, suggested extension, departments and verified DID choices. Use `POST` on the same path with `pbx:write`. Replace the example UUID with the one from GET.

```json
{
  "name": "Sam Example",
  "request_uuid": "10000000-0000-4000-8000-000000000027",
  "did_mode": "auto",
  "timeout": 25,
  "combined_minutes": 500,
  "voicemail_enabled": true,
  "voicemail_email": "Notification",
  "email": "sam@example.com"
}
```

This example creates an extension with one shared monthly allowance of 500 minutes and an incoming 087 number on the PBX that owns Porta Primary. Omit `combined_minutes` for unlimited calling minutes. A positive allowance requires an email. Use `select` with a `preferred_did` from `available_087` for a specific number. Omit both fields for an internal extension. The number list is advisory. If a selection becomes unavailable, the transaction rolls back and returns HTTP 409. Refresh the choices. After a lost response, repeat the exact request with its original UUID. A successful retry returns `replayed: true` while the user remains enabled and the original route still points to that extension. A conflicting payload is refused.

Show the user the steps under `data.provisioning.steps`. Keep phone setup credentials private. To retrieve a reusable QR payload, send the returned extension in the `number` field to `POST` at `data.provisioning.qr_path` under the API base. This separate action requires `credentials:read`. For a welcome email, explicitly opt in with `send_welcome`. Check Phone Provisioning for delivery status.

For private setup, first check `data.scopes` and `data.boundary` from `GET /capabilities`. The owner must still administer the selected PBX. Send `{"number":"1000"}` with the returned extension to `POST /pbx/{domain_uuid}/actions/phone-qr` for the reusable app payload or `POST /pbx/{domain_uuid}/actions/credentials` for the desk phone. Both require `credentials:read`. The SIP authentication ID in `data.account` may differ from the extension number. Keep credentials and QR payloads out of logs.

## Incoming 087 numbers

On the PBX that owns [Porta Primary](porta-primary.md), use `GET /pbx/{domain_uuid}/porta-primary` with `pbx:read`. With `pbx:write`, POST an active extension and a unique request UUID to the same path. The optional `preferred_did` selects one of the verified numbers. View or edit the new route under Voice & Chat → DID Numbers. A hosted client can manage its assigned destination without receiving the operator’s trunk credentials.

## Calling minutes and Call Log

On any configured tenant domain, open `/api-docs` for the searchable reference or download `/api-docs?format=openapi`. Neither requires a key. Use the installation HTTPS address in the downloaded document for authenticated API requests. Keep bearer tokens on the server. Never put them in links, scripts delivered to browsers, request logs or source control.

API 2.8.0 uses the existing `/api/v2` prefix. For a PBX key, read `data.boundary.domain_uuid` from `GET /capabilities`. For a tenant-wide key with `templates:read`, select a configured service from `GET /services`.

| Method and path | Scope | Result |
| --- | --- | --- |
| GET `/pbx/{domain_uuid}/extension-minutes/{number}` | `pbx:read` | Shared or separate limits, connected and remaining seconds, reserved calls and next reset date. |
| POST `/pbx/{domain_uuid}/extension-minutes/{number}` | `pbx:write` | Set a shared allowance or one or both separate limits. The response includes the updated balances. |
| GET `/pbx/{domain_uuid}/extension-call-log/{number}?page=0` | `pbx:read` | Up to 100 calls, newest first. Increase the page by one while `data.more` is true. |

For Voice 500, POST `{"combined_minutes":500}` to the minutes endpoint. Read `data.combined_minutes` and `data.usage.combined`. A fresh allowance starts with 30,000 seconds. A 100-minute national call followed by 25 international minutes leaves `remaining_seconds` of 22,500 for either category. The separate limits are null while the combined limit applies.

For separate balances, `{"national_minutes":120,"international_minutes":null}` sets 120 national minutes and unlimited international calls. Numeric limits replace the other mode, including zero. A request mixing numbers in both modes is rejected. Send null to remove only the named limit, or omit a field in the same mode to keep it. A zero combined limit blocks both categories. Positive limits require an email address. Users receive an alert at 80%, 95% and 100% of each allowance. Limits reset on the first of the month in the PBX time zone. Both +27 and 0027 count as national. [Full counting rules](user-calling-minutes.md)

Read `data.rows[].party_number` for caller or destination, `end_status` for outcome and `talk_seconds` for conversation length. An answered voicemail greeting is distinct from a connected conversation. Historical `answered` or duration values may be null when evidence is incomplete.

## Create a tenant administrator key

1. Sign in and choose **API Keys** from Tenant Admin, PBX Admin or the desktop.
2. Choose the tenant to manage and select **Full tenant administration**.
3. Leave **PBX service** as **All services in the selected tenant**, or select a
   service for a PBX-specific key. Name the key and create it. The secret appears
   once, so save it immediately.
4. Send `Authorization: Bearer YOUR_API_KEY` to the API. Use `GET /capabilities` for a PBX key or `GET /services` for a full tenant key. Supply the selected service’s `domain_uuid` in `/pbx/{domain_uuid}/...`.

That key covers the selected tenant's existing and future CloudPBXs. Choosing
one PBX instead restricts it to that service and prevents tenant-wide service
creation or template administration. The platform login workspace is not a
configured PBX: its configuration endpoints return `409 pbx_not_configured`.
Select the configured service; do not initialise or overwrite the workspace.

The preset selects these nine permissions:

| Scope | Access |
| --- | --- |
| `pbx:read` | Users, trunks, routing, reports and operational status |
| `pbx:write` | PBX users, providers, numbers, routing and supported settings |
| `calls:control` | Authorised call and queue controls |
| `credentials:read` | Explicit private phone setup and QR reads |
| `backups:read` | Permitted backup listings and downloads |
| `backups:write` | Create, verify and explicitly restore permitted backups |
| `templates:read` | Tenant services, available templates and approved packages |
| `templates:write` | Tenant templates and new services within approved allowances |
| `keys:manage` | Same-boundary key delegation, replacement and revocation |

Use **Hotel Services → Minibar → Create connector key** for an integration that
only delivers minibar charges from one PBX. It uses the separate `hotel:minibar`
permission. Full tenant administration excludes that connector, `system:manage`,
`reseller:manage` and personal/staff scopes. Global
SMTP, instance backups, server settings and unrelated tenants are outside this
profile. A tenant key does not become an instance key because its owner is an
instance administrator. PBX-only administrators cannot use the preset to create
a tenant-wide key.

Dashboard-created keys have no time limit. Use **Revoke** when an integration
no longer needs access, or **Replace key** to rotate its secret. Existing keys
with a deadline keep that deadline. Every request checks the live account,
role, tenant, PBX and ownership. Delegated keys inherit their parent's tenant,
PBX and lifetime by default and may contain only a subset of its scopes. Parent
rotation or revocation also withdraws descendants.

## Reference and scope

The API 2.8.0 tenant reference contains **148 paths / 186 operations**, derived from the
implemented administration API's contract. It covers tenant services/templates,
PBX configuration, users, providers, DID routing, queues, greetings, Call Me Back,
phone health, conferences, tenant backups and scoped key management. The complete
public reference retains its separate instance, reseller and personal/staff
operations. Local documentation excludes those operations; it does not remove
them from the separately authorised API.

Regenerate the bundled local contract after an administration-contract change:

```sh
php tests/export_reseller_openapi.php
python3 tests/export_tenant_openapi.py
python3 packaging/generate-api-docs.py
python3 tests/tenant_api_reference.py
python3 tests/reseller_openapi_contracts.py
```

The page makes no authenticated API requests and stores no credentials. Search
works locally. It supports keyboard navigation, narrow screens and an OpenAPI
download for client generation. Use server-to-server HTTPS requests; the
administration API continues to reject browser `Origin` headers. Its normal
rate, payload, job-confirmation and resource limits remain in force.

## Verification on 22 December 2026

The hosted installation and both active aliases served the same 182 tenant operations using the configured installation address. The public catalogue contains 244 paths and 304 operations across all roles. Desktop and mobile browser checks covered filtering and direct links to responses. Opening the reference and downloading the specification created no session cookies. A scoped PBX key read both reports without changing any customer settings.

The Debian lab exercised the two nginx templates with isolated HTTPS and a fixture configuration. Separate PostgreSQL tests covered partial limits, repeated pages, caller ID, voicemail, missing scope, revocation and PBX isolation. Preserve the existing login and alias checks when changing the documentation route.

## Verification on 18 November 2026

- **26** actual PostgreSQL controls in an isolated schema cover multiple current
  services, a service added after key creation, foreign tenants, moved/disabled
  services, full-tenant versus PBX-only administrators, delegation, suspension,
  revocation and role withdrawal. No customer rows or calls are changed.
- **117** existing PostgreSQL API controls, **29** selector/preset DOM controls,
  **334** local-reference controls and **308** original OpenAPI controls pass.
- Actual hosted HTTPS serves the local page, assets and OpenAPI. A real browser
  checks desktop/mobile layout and search. Normal administrator login and UI key
  creation produce a nine-scope tenant-wide key; its own service/configuration
  reads succeed and instance/foreign-PBX reads refuse. A subsequent GET no
  longer displays its secret. Normal UI revocation makes the key return403.

The temporary test key remains revoked for audit. Its secret, browser state,
raw responses and operation evidence remain private. The first browser launch
found no Chrome distribution; the existing Chromium runtime is used instead.
A test-only row-name assumption and a selector-fixture expectation are retained
as distinct failed observations, corrected without changing product authority.

This is a hosted PHP/UI/reference update. It does not change native Core26,
immutable public Debian27, Windows packages, Android19 or signed feeds, and it is
not evidence of physical-phone, carrier, Store or complete3CX feature parity.
