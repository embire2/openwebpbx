# BizVoIP PortaBilling and hosted PBX stock

The Debian operator connection uses BizVoIP’s reseller HTTPS API on port 8442. Porta requires the reseller username and API token together. The instance pins the exact existing OpenWeb customer ID and name before allowing account and DID changes. [PortaBilling authentication](https://docs.portaone.com/docs/mr114-retrieving-data-from-portabilling?topic=api-authentication) · [PortaBilling reseller API](https://docs.portaone.com/API/mr133/ResellerInterface.json)

See [Porta Primary](porta-primary.md) for shared 087 numbers, the reserve worker and API 2.6.0. The older single-account assignment and stock preparation commands below stop once the instance has a primary registration.

## Numbers and accounts

Store root-only carrier configuration as `/etc/fusionpbx/openweb-porta.json`. Use `login`, `token`, `customer_id` and `customer_name`. Set `provisioning_enabled` after the owner and account product are confirmed. The connector uses the pinned BizVoIP origin and closes each reseller session after use.

Run the following with `php /var/www/fusionpbx/app/pbx_commerce/configure.php` as root.

| Command | Purpose |
| --- | --- |
| `porta-status` | Verify the current reseller session and exact OpenWeb customer. |
| `porta-inventory` | List the unassigned numbers already owned by that customer. |
| `porta-available-dids` | Inspect idle South African DIDs with zero provider fees and a zero-fee quote for the same verified customer. |
| `porta-assign-did` | Assign an exact quoted DID to that customer. Supply `number` in private JSON over standard input. The connector refuses an occupied number or a different owner. |
| `porta-prepare-stock` | Confirm an owned DID, dedicated SIP account, supported product, and exact Porta minute allowance before adding the bundle to hosted stock. |
| `porta-compare` | Compare simulated charges for a `local` +27 reference number and an international `destination` on a verified Porta `account_id`. |
| `porta-approve-destination` | Add or refresh a 30-minute approval for an exact destination, using the verified account and its hosted PBX `domain_uuid`. |

The stock command also needs a stable `request_uuid`, `plan`, `dids`, `sip_proxy`, `product_id`, `bundle_id` and `minutes`. Use an approved `addon_product_id` when the product uses an add-on. An explicitly approved calendar or one-off bundle can instead use `direct_bundle: true` on the dedicated account. The configured bundle must provide the exact allowance of the plan. A 15-minute carrier bundle has a 900-second threshold. Do not change Free’s ten minutes unless its offer changes. Unlimited plans still require their separately assigned Vox trunk. See [Hosted plans](hosted-plans.md).

Keep each request receipt private. A retry checks the account and DID ownership, quota and previously applied actions. It never transfers a number already used by another account. Assigning a new account to an existing retail customer does not create a reseller or change that customer’s product.

## Calling allowance and rates

Porta’s quota item must apply to the intended destination group and block further calls at exhaustion. Ask the carrier to confirm the compatible bundle, and verify the actual counter plus one controlled call crossing the limit. OpenWeb PBX reserves and debits its own allowance as a second check. Existing bundle IDs and shared product prices stay intact. [Porta service restrictions](https://docs.portaone.com/docs/mr133-service-restrictions-when-service-volume-is-used-up) · [Porta bundle assignment](https://docs.portaone.com/docs/mr133-bundles-overview)

On the BizVoIP reseller account, the standalone 10-, 15-, 100- and 500-minute South African bundles passed threshold and hard-block readback. Keep them unassigned until the billing customer is confirmed. Check the attached quota's reset dates against the hosted billing period before accepting customers. Free’s signup allowance is enforced once by the PBX.

The comparator uses the account’s single verified Porta voice tariff and simulates 1-, 60- and 600-second calls. A destination qualifies only if each charge is at most 120% of the comparable local charge. Use the approved standard local baseline. The approval covers the exact destination and expires. A country code alone cannot authorize its mobile, fixed and premium ranges because prices can differ within a country. Metered Porta plans use one shared minute allowance for eligible international and local numbers. Vox unlimited plans retain their domestic route and line limit.
