# Debian 1.0.37 and Admin 1.0.24

[Installation](installing-1.0.37.md) · [DID scheduling](did-scheduled-destinations.md)

## Scheduled DID destinations

The Debian 1.0.37 local branch carries the dated routing changes tested on Debian 1.0.36 source based on `19eff00c6`. The DID and provider screens show the next change. Call Routing uses the saved windows and respects active Call Me Back services. The API remains at 2.6.0.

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
