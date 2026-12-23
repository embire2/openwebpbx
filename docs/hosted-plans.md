# Hosted PBX plans

OpenWeb PBX 1.0.34 provisions a dedicated PBX at the customer’s `*.openwebpbx.com` address after email verification and number reservation. Paid plans default to PayPal and can also offer Paymento. A verified payment starts provisioning. The managed address becomes usable after DNS and TLS are ready. [Hosted account panel](https://openwebpbx.com/signup)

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
3. For [Porta Primary](porta-primary.md) use dedicated outbound stock with `primary_inbound` true and an empty number list. On installations with individual inbound trunks, import one carrier bundle at a time with `configure.php add-inventory < /root/private/bundle.json`. The private JSON contains `label`, `dids` in +27 format, a `porta` object with `proxy`, `username`, `password`, `transport`, and the same fields under `uncapped` for unlimited tiers. Set `number_format` to `e164`, `international` or `national` according to the carrier. Confirm carrier ownership, inbound routing, outbound caller ID and live registration before admitting customers. Each SIP account and DID must be unassigned and dedicated to one tenant.
4. Configure the payment providers below and test approved payments, refunds and reconciliation in isolation.
5. Check `configure.php status` and open eligible signup using `configure.php enable` once email, DNS, carrier and checkout checks pass. A plan with no available bundle stays unavailable. The installer leaves signup closed.

## Payments and top-ups

- PayPal uses `/etc/fusionpbx/openweb-paypal.json` with `environment` (`sandbox` or `live`), `merchant_email` (`ceo@openweb.co.za`), `merchant_id`, `client_id`, `client_secret`, `webhook_id`, and `prices_usd_cents` keyed by plan code. Register `/api/v2/commerce/paypal/webhook` for `CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.REFUNDED`, and `PAYMENT.CAPTURE.REVERSED`. For an eligible merchant using saved methods, also register `VAULT.PAYMENT-TOKEN.CREATED` and `VAULT.PAYMENT-TOKEN.DELETED`. Set `card_fields_enabled` only after Advanced Card Payments and saving payment methods are approved. An approved PayPal wallet integration also needs `wallet_vault_enabled` and its assigned `fraudnet_source`. Enable **PayPal account optional** for guest card checkout when PayPal offers it. PayPal's public saving-payment-methods country list omits South Africa. Confirm capability for the actual merchant before enabling it. [PayPal guest checkout](https://www.paypal.com/za/cshelp/article/how-do-i-accept-credit-cards-using-guest-checkout-with-paypal-express-checkout-ts1623) · [Saved method eligibility](https://developer.paypal.com/v5/save-payment-methods/overview)
- Paymento uses `/etc/fusionpbx/openweb-paymento.json` with `api_key`, `webhook_secret`, and `usd_cents` keyed by plan code. Register `/api/v2/commerce/paymento/webhook` in the merchant's integration. The customer opens a Paymento cryptocurrency invoice and chooses a supported settlement asset there. [Paymento callbacks](https://docs.paymento.io/api-documentation/payment-callback) · [Paymento verification](https://docs.paymento.io/api-documentation/payment-verify)
- Keep both runtime files root-owned, mode `0640`, group `www-data`. The catalogue displays ZAR list prices. Both integrations require approved USD charges as integer cents. The signed-in panel shows the exact USD charge before checkout. [PayPal currencies](https://developer.paypal.com/api/rest/reference/currency-codes/)
- Customers can opt to save a payment method in PayPal when their card and the merchant qualify. The billing panel stores an encrypted PayPal token and a masked label. Customers can remove it. A **Top up 30 days** click starts one payment and may require bank approval. An early top-up extends the end date and preserves current call minutes until the new period starts. Charges require a customer action on each occasion.

Each subscription owns its inventory reservation and fixed caller ID. The reconciler verifies the provider order, recipient, exact amount and final payment status before applying a payment. Duplicate confirmations grant one period. Unanswered calls release their allowance and answered calls debit actual time. Full reversals of credited payments pause metered calling for review.

On 16 December 2026, Hosted Main adopted API 2.3.0 and retired the Whop checkout. Public HTTPS checks confirmed the new contract at both API origins and documentation at three origins. The billing regression suite passed 70 isolated PostgreSQL checks, including tenant isolation, idempotent top-ups and refund handling. The browser fixture covered both checkout providers and saved-payment consent. Eight phone registrations, 14 protected table comparisons and eight service generations survived deployment. Live charging and signup await approved credentials, exact USD prices and the remaining carrier qualification.

## Recovery

Full encrypted backups include hosted customer, carrier and ledger state. After full restore, the worker holds signup and outbound billing while the operator reconciles payments and post-snapshot call usage. Customers must opt in again to save a payment method. Preserve the private provider runtime files separately. Tenant download and restore for managed plans is operator-run because those archives include native trunk and dialplan data. Keep abandoned reservations until the corresponding checkout has been reconciled and cannot accept payment.

See [the API reference](https://openwebpbx.com/api-docs) and [scheduled DID destinations](did-scheduled-destinations.md).
