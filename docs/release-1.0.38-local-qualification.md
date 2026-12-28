# Debian 1.0.38 private qualification

**Created by Keoma Wright (OpenWeb.Software)** · 28 December 2026

The private Debian 13 amd64 candidate updates the application, Core and updater to **1.0.38**. Admin stays at **1.0.24** and the API stays at **2.7.0**. No public release or update offer accompanies this work. The [public 1.0.37 installer](release-1.0.37-qualification.md) remains available.

## Voice & Chat

[Trunk diagnostics](trunk-diagnostics.md) reads one saved gateway while the editor is open. The log separates recent registration failures and recovery from the first cause that System Health retains. The additive phone health schema keeps up to 30 structured observations per gateway. During an upgrade, apply the schema and load the updated collector in the event guard service. Older incidents have limited history. Do not infer the last response from an earlier cause.

## Checks on isolated data

- PHP passed 130 gateway and log checks, 34 readiness checks and 62 provider DNS and address checks. Fixtures covered malformed responses, wrong gateway identities, failed proxies, registration challenges, retries, recovery and secret exclusion.
- An isolated PostgreSQL 17 cluster passed 23 system health, 13 provider evidence and 10 history checks. Additional tests exercised the actual scoped administrator reader with synthetic departments, revoked staff roles, foreign gateways, disabled trunks and placeholder credentials.
- The browser test used jsdom, the PHP panel and both editor scripts. It covered CSRF renewal, saved-only input, polling, pausing, hidden tabs, access loss and safe log rendering.
- Native checks passed for the updater, installation grants and protocol. The local test harness used a cached dependency patch level with a restore warning. The release binaries use the normal build settings.

## Remaining acceptance

Verify the exact [private installer](installing-1.0.38.md) on a clean Debian 13 guest before public release. Qualify the signed upgrade path separately. The Windows implementation and physical incoming and outgoing calls with two-way audio remain separate checks. The roadmap retains its existing acceptance counts.
