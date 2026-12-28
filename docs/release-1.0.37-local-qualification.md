# Debian 1.0.37 and Admin 1.0.24

[Installation](installing-1.0.37.md) · [DID scheduling](did-scheduled-destinations.md)

This record describes the 27 December hosted deployment and original private builds. See [Debian 1.0.37 release verification](release-1.0.37-qualification.md) for the published wizard revision and clean installation.

## Scheduled DID destinations

The Debian 1.0.37 local branch carries the dated routing changes tested on Debian 1.0.36 source based on `19eff00c6`. The DID and provider screens show the next change. Call Routing uses the saved windows and respects active Call Me Back services. The first build retained API 2.6.0.

A disposable PostgreSQL 17 cluster passed 259 DID checks, including saving and reopening six adjacent destinations, previewing boundaries, rejecting stale edits and preserving unrelated settings. The Lua suite passed 258 synthetic runtime checks. A local DOM test exercised the PHP-rendered wizard, including copying to the next day, overlap feedback, chronological review and removal. Both OpenAPI checks passed. The version bump leaves the routing logic unchanged.

The clean installation, in-place signed upgrade, Windows build and provider calls each require separate qualification. The public Debian download and signed update offer remain unchanged.

## Hosted Main on 27 December 2026

At 15:22 UTC the hosted app, native Core and independent updater moved from 1.0.36 to **1.0.37**. Admin moved from 1.0.23 to **1.0.24**. A verified encrypted database checkpoint, original files, previous Core directory and updater slot were retained. The idle-window handover installed 12 application and switch files and preserved the hosted number-format and recording controls. Native activation took 2.72 seconds. FreeSWITCH and six other independent services kept their process generations. All eight existing registrations remained present and all 27 protected configuration comparisons matched.

An administrator signed in over trusted HTTPS and opened DID Numbers, an existing number’s schedule and a future-date preview. No DID changes were submitted. The API reported 2.6.0 and software 1.0.37. The local API reference matched and anonymous DID access was refused. The follow-up verified 577 installed files, running Core, the active 1.0.37 updater and unchanged protected configuration. Live provider calling and handset ringing remain untested for this change.

## Private full installer

- Local branch `debian-1.0.37-local`, installer source `3e98677beccfb31232f341a787dd3b140b447de9`.
- `openwebpbx-1.0.37-debian13-amd64.tar.gz` contains 490,886,985 bytes. SHA-256 `a8ffa44eafb1083d49d1d7c7d1c84c4b4f36fec1e76f93934d3b9da5a9cf5fa4`.
- The extracted installer passed the full package integrity check for 12,421 files. The builder verified 4,915 voice files. The packaged Core and updater matched the hosted native builds. The standalone wizard includes the standard number-format control.
- The public standalone download remains 1.0.35. The signed offer remains 1.0.31. No GitHub release, tag or feed change was made.

## User Setup Wizard and API 2.7.0

On 27 December 2026 the [Admin wizard](installing-1.0.37.md#add-a-user) and [scoped API](tenant-admin-api.md#user-setup-wizard) reached Hosted Main on app 1.0.37 and Admin 1.0.24. The service creates the enabled extension, voicemail and optional incoming route together. A repeated request can recover the result without assigning another number. Welcome email is opt-in. QR retrieval stays separate from the API creation response.

### Verification

- In an isolated PostgreSQL 17 lab, the existing and newly configured primary scenarios passed 105 and 107 checks respectively. Each also passed 29 authenticated API handler checks with synthetic keys. These used the actual commerce and reseller installation SQL, a reduced native schema, a simulated carrier and a stubbed switch. Cases included conflicting requests, rollback, default outbound routing, voicemail settings, withdrawn permissions and cross-PBX denials.
- PHP-rendered forms and browser DOM simulations covered navigation, validation, optional numbers, submission and protected receipts. The local tenant and reseller contract checks passed for the new API. The unchanged Lua policy passed 241 checks, including caller ID and route selection.
- The private reserve worker now accepts the hosted database with full TLS hostname verification. A read-only carrier check confirmed the existing master and all ten inbound-only aliases. The scheduled worker refreshed all ten, with none pending review. The SIP gateway reported registered and up.
- An encrypted checkpoint verified before the idle-window installation. All 15 deployed files matched the new payload. All nine service processes, eight registrations and 27 protected table comparisons matched at activation. A later comparison found only a change to start and end times for an existing scheduled destination, consistent with a separate incoming editor save after activation. That edit was preserved.
- An administrator signed in over trusted HTTPS and verified the new wizard, its ten DID choices, the classic editor and DID schedule entry. The public API version, session-free documentation, downloadable contract and anonymous request denials passed. No user creation, email, live calls or handset tests were performed in production.

### Revised private installer

- Local source `d5c6c1712d51ee290e2e4a3dca83915af0e5d61e` on `debian-1.0.37-local`. The revision stays separate from the original private archive and public channels.
- The revised `openwebpbx-1.0.37-debian13-amd64.tar.gz` contains 490,887,837 bytes. SHA-256 `c7a66381bb2f399a7088b80f0d40f7252bcd8cf8d383805cfacb79ccfc1d4e9b`.
- The extracted archive passed all 12,425 file checks and the installation contract. All 15 deployed files matched the archive. The build verified 4,915 voices and reused the unchanged 1.0.37 native Core, updater and engine. Clean installation, signed upgrade and real carrier calls remain separate tests.
