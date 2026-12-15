# Debian 1.0.34 hosted release and installer verification

Hosted Main at `call.openweb.co.za` runs 1.0.34. The handover preserved eight phone registrations and 27 configuration table comparisons. FreeSWITCH, nginx, PHP-FPM, PostgreSQL, cron and the email queue kept their running service generations. An encrypted PostgreSQL checkpoint was decrypted and compared byte for byte before activation.

The [public API reference](https://openwebpbx.com/api-docs), [hosted API reference](https://call.openweb.co.za/api-docs) and [OpenWeb tenant reference](https://openweb.openwebpbx.com/api-docs) serve API 2.2.0. Trusted HTTPS confirmed the version header, 239 documented paths, all seven plan limits and prices, rejection of an unauthorized browser origin, the account-key requirement and signed webhook verification. The [signup page](https://openwebpbx.com/signup) is live and reports unavailable inventory. Six hidden Whop variants use the configured ZAR prices and have zero stock. The configured Whop webhook remains disabled pending the carrier and settlement pilot.

Isolated acceptance covered 229 PostgreSQL DID-editor controls, 233 call-routing controls, 40 signup/payment/provisioning checks, Chromium signup and payment navigation, and a native timed call with loopback SIP and PostgreSQL. Eight concurrent outbound requests against the four-line plan produced four admissions. The provider delivery, assigned caller ID, and real payment settlement still need a controlled end-to-end test.

The local full standalone installer for clean Debian 13 amd64 has 12,395 verified files. Source commit `c3ac98424569095377c3bdcb1141afdd046459a5` added the final tenant documentation route. Archive SHA-256 `588b99b88f65d1071d42a0703763888800980547b3f04a7461b7e5c1b43f99b3`. Fresh installation of this exact archive and public signed distribution are separate checks.

The hosting deployment retains the existing simplified DID controls and CallBunny sitemap entries. Its source payload was built from `bd0845d3c59e8b53309be59e2ad16a1b32fcff7e`, with the final API documentation route applied to the active tenant vhosts and their regeneration template. The private operation location is recorded at `/var/lib/openwebpbx/active-debian134-local-path.txt`.

## BizVoIP Porta follow-up

The Porta connector and expiry-bound exact-destination tariff gate were added to Hosted Main with signup closed and no rate approvals. All eight service generations and registered phones were preserved. The reseller login, owner lookup, zero-fee stock lookup and pricing simulations passed with live read-only requests. The new provider account, DID and minute bundle writes passed isolated fixtures. They still need confirmation against the selected customer's actual Porta product and allowance package.

On the OpenWeb Reseller rate card the sampled local mobile charge was R1.15 per minute with tax, and the tested UK, US, Australia and Romania destinations were R1.38. The OpenWeb Geographic rate card produced a different ratio. The system evaluates each exact destination against the assigned account’s confirmed tariff and declines calls without a current approval. [Carrier setup](bizvoip-porta.md)

The final standalone archive includes the Porta follow-up from `29126c456ea93e7b8ce54917e487611f329cbb07`. All 12,399 payload hashes matched. Archive SHA-256 `aa29a55620fd3243ba9182700ec01b433bfba770ce1e0301666091a86fdb4e5b`.

BizVoIP reports PortaBilling MR115-6-8. The hosted operator login checked 92 distinct zero-fee idle DID offers for the read-only OpenWeb Reseller record. Supplier writes stay paused until the intended billing customer is confirmed. Confirm DID and call delivery on a newly provisioned SIP identity before opening signup. [MR115 reseller API](https://docs.portaone.com/API/mr115/ResellerInterface.json)

Porta also accepted four new standalone South African minute bundles for 10, 15, 100 and 500 minutes. Readback verified each threshold in seconds and an explicit block after exhaustion. The provider bills the included quota at a 100% discount and the block prevents post-quota calls in that destination group. All four remain unassigned. The 15-minute example has a 900-second cap. The commercial Free offer remains ten minutes at signup. Metered international approvals use the PBX's shared minute balance. A new carrier account still needs verification of its attached counter and live calling before signup opens.
