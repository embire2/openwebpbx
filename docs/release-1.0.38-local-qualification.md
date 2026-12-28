# Debian 1.0.38 private qualification

**Created by Keoma Wright (OpenWeb.Software)** · 28 December 2026

The private Debian 13 amd64 candidate updates the application, Core and updater to **1.0.38**. Admin stays at **1.0.24** and the API stays at **2.7.0**. No public release or update offer accompanies this work. The [public 1.0.37 installer](release-1.0.37-qualification.md) remains available.

## Voice & Chat

[Trunk diagnostics](trunk-diagnostics.md) reads one saved gateway while the editor is open. The log separates recent registration failures and recovery from the first cause that System Health retains. The additive phone health schema keeps up to 30 structured observations per gateway. During an upgrade, apply the schema and load the updated collector in the event guard service. Older incidents have limited history. Do not infer the last response from an earlier cause.

## Checks on isolated data

- PHP passed 133 gateway and log checks, 34 readiness checks and 62 provider DNS and address checks. Fixtures covered malformed responses, wrong gateway identities, failed proxies, registration challenges, retries, recovery and secret exclusion.
- An isolated PostgreSQL 17 cluster passed 23 system health, 13 provider evidence and 13 history checks. Additional tests exercised the actual scoped administrator reader with synthetic departments, revoked staff roles, foreign gateways, disabled trunks and placeholder credentials.
- The browser test used jsdom, the PHP panel and both editor scripts. It covered CSRF renewal, saved-only input, polling, pausing, hidden tabs, access loss and safe log rendering.
- Native checks passed for the updater, installation grants and protocol. The local test harness used a cached dependency patch level with a restore warning. The release binaries use the normal build settings.

## Hosted verification and revised installer

On 28 December, the idle deployment preserved eight phone registrations and all 27 protected table comparisons. The application, Core and updater reported 1.0.38. The event collector loaded the new observation code separately. The calling engine continued running.

The first live retry exposed an omitted local challenge error. The revised collector records PBX 904 in the event log while preserving the separate System Health incident code. A signed-in HTTPS session showed the countdown reach two seconds, a new log entry with PBX 904 and the timer reset to 269 seconds. A further manual test checked both saved DNS targets. The session rejected a reused token, a different PBX, a stale gateway and an immediate repeat manual check. An anonymous request yielded only the normal sign-in page.

Use the revised private archive from web source `7ac440bb2` with the unchanged native binaries from `3ba493ae3`. The archive has **490,946,216 bytes** and SHA-256 `5a194b540be7c2f359aa93c33b6d32fe4b28dbfdab275bc60be2f6f0dda2da42`. The installation preflight, 12,435 manifest entries and 4,915 WAVs passed. All 14 hosted application inputs and 565 native files matched the revised package. Four web files and two guides differ from the first private archive.

## Remaining acceptance

Verify the exact [private installer](installing-1.0.38.md) on a clean Debian 13 guest before public release. Qualify the signed upgrade path separately. The Windows implementation and physical incoming and outgoing calls with two-way audio remain separate checks. The roadmap retains its existing acceptance counts.
