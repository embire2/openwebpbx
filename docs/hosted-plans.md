# Hosted PBX plans

OpenWeb PBX 1.0.34 adds hosted signup to API 2.2.0 and the project website. It provisions a dedicated PBX under the customer’s `*.openwebpbx.com` tenant address. New customers verify their email. Paid plans continue to Whop after the carrier inventory has been reserved. A verified payment starts provisioning. The managed address becomes usable after DNS and TLS are ready.

| Plan | Price per 30 days | Extensions | Incoming numbers | South African minutes | Outbound calls at once |
| --- | ---: | ---: | ---: | ---: | ---: |
| Free | R0 | 1 | 1 | 10 at signup | 1 |
| Starter | R399 | 2 | 2 | 100 | 1 |
| Pro | R899 | 5 | 1 | 500 | 1 |
| Unlimited 10 | R1,499 | 10 | 1 | Unlimited | 1 |
| Unlimited 20 | R1,999 | 20 | 1 | Unlimited | 2 |
| Unlimited 50 | R2,999 | 50 | 1 | Unlimited | 3 |
| Unlimited 100 | R3,999 | 100 | 1 | Unlimited | 4 |

All tiers include PBX features. Minutes cover standard South African geographic, mobile and VoIP destinations. Premium, special-service and international numbers are excluded. Call Me Back requires two simultaneous outbound lines when it bridges two outside callers.

## Setup and carrier inventory

1. On the designated Debian hosting instance, apply the 1.0.34 migrations and check the global SMTP queue, managed domain worker and trusted HTTPS. Keep customer signup closed during setup.
2. Run `php /var/www/fusionpbx/app/pbx_commerce/configure.php prepare` as root. It prepares the shared **Default PBX** template. The template holds no carrier credentials. Each PBX gets an active **OpenWeb Porta** trunk from its assigned inventory bundle. Unlimited tiers also get **OpenWeb Uncapped Trunk** backed by Vox. Metered plans use Porta for outbound calls and unlimited plans use their assigned Vox trunk.
3. Import one carrier bundle at a time with `configure.php add-inventory < /root/private/bundle.json`. The private JSON contains `label`, `dids` in +27 format, a `porta` object with `proxy`, `username`, `password`, `transport`, and the same fields under `uncapped` for unlimited tiers. Set `number_format` to `e164`, `international` or `national` according to the carrier. Confirm carrier ownership, inbound routing, outbound caller ID and live registration before admitting customers. Each SIP account and DID must be unassigned and dedicated to one tenant.
4. Store the Whop merchant credential, account ID, webhooks signing secret and six ZAR variant IDs in `/etc/fusionpbx/openweb-whop.json` as `api_key`, `account_id`, `webhook_secret` and a `variants` object keyed by plan code. Restrict it to root and the PHP worker group. Register payment success, refund and dispute deliveries for `/api/v2/commerce/whop/webhook`. Each variant charges the stated recurring price every 30 days, with zero extra initial fee, quantity one and no trial or adaptive pricing. Verify the signing and payment permissions using an approved test payment before enabling paid signups. [Whop checkout](https://docs.whop.com/api-reference/checkout-configurations/create-a-checkout-configuration) · [Whop payment verification](https://docs.whop.com/api-reference/payments/retrieve-payment)
5. Check `configure.php status` and open eligible signup using `configure.php enable` once the email, DNS, provider and Whop paths pass. A plan with no available bundle stays unavailable. The installer leaves signup closed.

Each subscription owns its inventory reservation and fixed caller ID. A signed notification alone never grants service. The service retrieves the matching Whop payment and checks account, checkout or membership, variant, currency, amount and payment status. Confirmed payment renewals advance the period once. Unanswered calls release their allowance, and an answered call debits actual time. Refunded or disputed subscriptions suspend metered calling.

## Recovery

Full encrypted backups include hosted customer, carrier and ledger state. After full restore, the worker holds signup and outbound billing while the operator reconciles payments and post-snapshot call usage. Preserve the private Whop runtime file separately. Tenant download and restore for managed plans is operator-run because those archives include native trunk and dialplan data. Keep abandoned reservations until the corresponding Whop checkout has been reconciled and cannot accept payment.

See [the API reference](https://openwebpbx.com/api-docs) and [scheduled DID destinations](did-scheduled-destinations.md).
