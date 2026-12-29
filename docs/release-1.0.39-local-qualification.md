# Hosted and private Debian 1.0.39

**Created by Keoma Wright (OpenWeb.Software)** · 29 December 2026

Debian 1.0.39 includes API 2.8.0 and Admin 1.0.24. [Installation guide](installing-1.0.39.md) · [Voice 500](user-calling-minutes.md) · [Tenant API](tenant-admin-api.md#calling-minutes-and-call-log)

## Voice 500

An extension can have one monthly balance shared by national and international calls. The user wizard and user editor support it. A positive balance requires a valid user email. Existing limits remain unchanged until configured. An explicit switch between separate and shared allowances preserves the previous mode’s accounting records. A combined allowance permits one external call at a time.

Isolated PostgreSQL tests covered upgrades from the original constraint, cross-category reservations, simultaneous requests, rollover, exhausted balances, setup retries, notification receipts and extension ownership. The 149 checks in the user minutes suite included the real API dispatcher with synthetic users and keys. A key with the credential permission could read the selected extension setup. A key without the permission, a revoked key and a different PBX were denied. The test credentials stayed inside the disposable fixture.

Using the final six seconds of a synthetic Voice 500 balance, a FreeSWITCH call to a national test destination debited the shared balance. An international call to the loopback provider reached the cutoff. Both redials were refused before another provider request. The monthly ledger reached 30,000 seconds and recorded the three thresholds. The separate hosted cap also passed.

## Hosted verification

The deployment used an encrypted database checkpoint, original file copies and an idle calling window. The Lua scripts in both installed locations matched. The global mail dispatcher restarted to load the new allowance label. Seven independent services retained their process generations, all eight phone registrations were present and 29 protected table comparisons matched. The installed application, Core and updater reported 1.0.39.

Both API references and their OpenAPI downloads matched the build over HTTPS. The public reference contained 247 paths and the tenant reference 148. The schema suites passed 415 public and 532 tenant checks. Anonymous writes were denied. An authenticated administrator opened the User Setup Wizard and the classic editor without adding a user. The existing signup page and script matched the original assets after substituting the per-request security nonce. The hosted key permission change was a separate operator action. The installer makes no blanket grant.

## Standalone archive

The private installer is from `92b91e3b8346484d45bb924da0e91b5e222c9bcd`. The file `openwebpbx-1.0.39-debian13-amd64.tar.gz` has 490,932,200 bytes and SHA-256 `14169172f9f2a9cc9a701382cd06f5c1487489d517305c6d723485540d733b80`. The archive checksum, preflight, 12,436 manifest entries, 4,915 WAVs and 565 native files passed. The 192 native checks also passed against the release dependencies.

A clean guest installation, signed upgrade, real carrier calls, external email delivery and paid checkout remain separate checks. Automatic Voice payments were left disabled. No public release, signed offer or GitHub change was made.
