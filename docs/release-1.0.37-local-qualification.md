# Debian 1.0.37 and Admin 1.0.24

[Installation](installing-1.0.37.md) · [DID scheduling](did-scheduled-destinations.md)

## Scheduled DID destinations

The Debian 1.0.37 local branch carries the dated routing changes tested on Debian 1.0.36 source based on `19eff00c6`. The DID and provider screens show the next change. Call Routing uses the saved windows and respects active Call Me Back services. The API remains at 2.6.0.

A disposable PostgreSQL 17 cluster passed 259 DID checks, including saving and reopening six adjacent destinations, previewing boundaries, rejecting stale edits and preserving unrelated settings. The Lua suite passed 258 synthetic runtime checks. A local DOM test exercised the PHP-rendered wizard, including copying to the next day, overlap feedback, chronological review and removal. Both OpenAPI checks passed. The version bump leaves the routing logic unchanged.

The clean installation, in-place signed upgrade, Windows build and provider calls each require separate qualification. The public Debian download and signed update offer remain unchanged.
