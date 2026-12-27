# Porta Primary and incoming 087 numbers

API 2.6.0 adds a shared inbound registration for the Debian operator that owns the BizVoIP account. API 2.7.0 adds [user setup](tenant-admin-api.md#user-setup-wizard) on Debian 1.0.37. Other installations have no supplier credentials or ordering authority.

## How a number reaches a client

1. The operator links one confirmed 087 SIP account to **Porta Primary** at `portasip.bizvoip.co.za`. Setup reuses an exact matching enabled registration and retains its UUID and routes. If none exists, setup creates it with the selected account’s SIP identity. A conflicting account, owner, provider or registration stops setup.
2. Every minute a private worker checks the reserve. It requests the shortfall up to ten. Only unused South African 087 offers with zero activation and periodic prices in ZAR for the pinned customer qualify. A saved intent precedes each request. The number stays unavailable until Porta confirms ownership, the exact master and an inbound alias with independent SIP authentication disabled. This uses the [PortaBilling reseller API](https://docs.portaone.com/API/mr115/ResellerInterface.json) and [account aliases](https://docs.portaone.com/docs/mr128-account-aliases).
3. On a verified Free registration or a paid plan’s inventory reservation, the PBX locks the required numbers and the dedicated outbound bundle together. Starter gets two numbers. The selected 087 number is first. A second applicant cannot take a locked number. An unavailable choice can be replaced before reservation.
4. At service creation each assigned DID gets an exact incoming route to the customer’s first extension, **200**. Incoming calls use the master provider, original SIP To number and trusted source address. The live route must belong to that PBX and subscription. Inactive, expired and unready plans cannot receive those calls. The existing outbound credentials and limits remain separate. No external diversion or additional billed call leg is created.
5. The customer can change the destination in **Voice & Chat → DID Numbers**. The operator can review assigned and reserved numbers under **Voice & Chat → Porta Primary**, including a form for assigning an available number to a local extension. Unassigned stock has no active destination.

## Assign an incoming number to a new user

On the PBX that owns Porta Primary, select **Admin → Users → Add User**. Choose a verified number or automatic assignment. Only numbers for the active gateway verified within the last 24 hours appear. Expired or unconfirmed inventory stays unavailable until verified. The private worker rechecks aliases through the Porta API and replenishes the reserve after allocation. With a remote database it requires hostname verification and a trusted local CA file. Keep provider secrets out of the web application.

Saving creates an exact all-hours route to the extension. Review later changes under **DID Numbers**. The wizard leaves outbound rules, SIP registration and user outbound caller ID defaults intact. On a PBX without its own Porta Primary pool, use the wizard to add an extension without a DID.

## Private setup

On the operator instance only, apply the commerce schema from the same release as the running code. Keep the provider configuration root-owned with mode 0600. Install the worker from a trusted root-owned source checkout with `bash packaging/debian/install-porta-primary.sh`. It copies the worker and dependencies outside the web root, checks database connectivity and installs the one-minute schedule. Without a separate, enabled primary configuration, the schedule exits without contacting Porta.

After confirming the billing customer and master account, run `php app/pbx_commerce/configure.php porta-primary-setup` from the installed application. Pass a private JSON object on standard input with the operator PBX `domain_uuid`, numeric `customer_id`, numeric `account_id` and `confirm_zero_fee_087` set to true. A new registration also requires the active local PBX administrator’s `operator_uuid`. This authorizes ongoing number orders. The resulting file `/etc/fusionpbx/openweb-porta-primary.json` binds those identities to the local gateway UUID. Keep general supplier provisioning paused unless separately authorized. Set the primary file’s `enabled` flag to false to pause replenishment without cancelling numbers.

Run `php app/pbx_commerce/configure.php porta-primary-status` to see counts and the latest error. The private worker verifies stock again after twelve hours. Numbers older than 24 hours without verification are withheld. A failed update retries after 15 minutes. If the carrier response is ambiguous, check the pending number against the same provider ID, customer and master before any manual intervention. A mismatched binding requires operator review. Suspended client numbers stay assigned. Never recycle a number using a direct database edit.

In primary mode the legacy `porta-assign-did` and `porta-prepare-stock` commands are disabled. For each approved dedicated outbound bundle, use `configure.php add-inventory` with `primary_inbound` true and an empty `dids` list, along with the operator-approved, unique outbound credentials and the required uncapped account on unlimited plans. Verify plan allowances, email, DNS, checkout and forwarding before enabling sales. The worker does not enable signup.

## API

All paths below follow `/api/v2`. See the [tenant reference](https://call.openweb.co.za/api-docs#porta-primary) and [hosted registration reference](https://openwebpbx.com/api-docs#porta-primary).

| Path | Authorization and behavior |
| --- | --- |
| GET `/commerce/plans` | The public list includes `available_087` when at least one plan is on sale. |
| POST `/registrations` | Optional `preferred_did` from the list. Omit it for automatic selection. Initial email verification does not hold a number. |
| POST `/registrations/{tenant_uuid}/number` | Verified signup session only. If status includes `choose_another_087`, send `preferred_did` with a new available number or null before reservation. |
| GET `/pbx/{domain_uuid}/porta-primary` | `pbx:read` on the owning PBX. Returns the reserve target, counts, verified choices, allocated numbers and last verification status. No provider credentials or customer identifiers. |
| POST `/pbx/{domain_uuid}/porta-primary` | `pbx:write` on the owning PBX. Send `extension`, `request_uuid` and optional `preferred_did`. Reuse the request UUID after a lost response. |
| POST `/pbx/{domain_uuid}/users` | On the owning PBX, set `assign_087` to true and provide a unique `request_uuid` to create an extension and its DID atomically. Regular extension creation consumes no number. |

## Verification on 23 December 2026

The isolated Commerce run passed 70 original checks. With a mock Porta supplier it passed 140 checks adopting a trunk and 142 creating a new one. Coverage includes a lost reply, two database connections contesting one number, disabled routes, nonzero pricing, extension rollback, free and paid signup, replacement selection, real inbound SQL and replenishment. The XML cache and ingress suite passed 34 checks. Chromium submitted the client’s preferred number with simulated payment flows.

Hosted Main served the authenticated reserve and the new documentation with API 2.6.0. All eight service process identities, eight registered phones and 27 protected configuration comparisons were preserved. The activation record below covers the subsequent provider orders. No public installer or signed channel changed.

## Live activation on 23 December 2026

The operator approved adoption of the existing reseller registration. The registration retained its gateway UUID, authentication settings and digital receptionist route. The first number was held for review when BizVoIP enabled a separate login by default and omitted the master identifier from the scoped alias response. The connector now checks the master in customer inventory and matches the DID and alias IDs to the master-scoped results. It rejects any conflicting master. During initial linking only, the worker turns off independent authentication for that exact new alias, retains the DID and reads back both records. The original order was recovered without duplication.

The live worker filled the reserve to ten. Separate reads verified all ten inbound aliases on the master, zero ZAR activation and periodic charges at both pricing levels, and ten available numbers in API 2.6.0. No number was assigned to a test customer. A subsequent check found no shortfall. Eight prior phone registrations and eight service processes survived. All 27 configuration comparisons matched after allowing for the two display names. Public sales remain paused. Verify delivery and replenishment after the first authorized client assignment.

The isolated commerce tests now pass 177 checks with an existing master and 179 with a fresh registration. They cover missing and conflicting master fields, a lost provider response, login changes limited to new aliases, and a one-number pilot. The connector and inventory fixtures pass 61 checks.
