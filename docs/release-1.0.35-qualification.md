# Debian 1.0.35 release verification

20 December 2026 · [Installation guide](installing-1.0.35.md) · [Release](https://github.com/embire2/openwebpbx/releases/tag/debian-v1.0.35)

## Complete installer

The full `openwebpbx-1.0.35-debian13-amd64.tar.gz` package is 490,832,588 bytes. Its SHA-256 is `754365e3ef3af2443da631c01e9540d44834fa39fbd5fd193066fe2b6c09d71d`. The release tag `debian-v1.0.35` identifies commit `899bacd62336c00944503f1c74c6609587edbe7e`. All 12,404 installer payload hashes and 8,012 application source files matched their respective manifests or Git objects.

We installed the exact archive in an isolated Debian 13.7 amd64 guest on Webhotel. The guest inherited distribution prerequisites and PostgreSQL 17. Six PBX paths were absent at the start. The server had no prior PBX installation. We supplied the Debian cron packages from an offline cache and used a volatile filesystem overlay with loopback networking. This test covered application setup, not disk recovery after power loss.

The archive checksum passed after transfer. The read-only `./install.sh --check` preflight passed. We stopped the old test wrapper before it could select the restore-only option and ran the standard `--bootstrap-registration` installer with generated local credentials. It finished in 1,679 seconds on this test machine.

- The installer created the local PBX database, default tenant and PBX service. The checks confirmed the call history, hotel, VC Recordings, hosted service, Team Admin and greeting schemas.
- The native Core, FreeSWITCH, updater, nginx, PHP-FPM and PostgreSQL were active. Cron was active and the VC Recordings job matched the installer.
- The new administrator signed in using trusted local HTTPS. Software Updates reported 1.0.35 and displayed the manual and automatic update controls. The native service returned 1.0.35 and the registration requirement remained in place.
- All 39 selected application and native file hashes matched. All 4,915 installed system WAVs and the voice pack marker matched. The guest shut down cleanly.
- All 46 standalone, packaging and platform catalogue tests passed, along with 30 release and update-feed tests. The three calling policy suites passed 513 synthetic checks. The API key interface passed 29 checks. The tenant API reference passed 406 checks across 144 paths.

## Public downloads

All six attached files from the [release](https://github.com/embire2/openwebpbx/releases/tag/debian-v1.0.35) and [download mirror](https://github.com/embire2/openwebpbx/releases/tag/v1.0.35) were retrieved anonymously and matched the pre-upload SHA-256 values. Both tags identify the tested runtime source. The [calling regression](https://github.com/embire2/openwebpbx/actions/runs/50643656111) passed on GitHub. The separate [Windows checks on the tag](debian-windows-sync.md#debian-1035) stopped at a stale test checksum. The [follow-up run](https://github.com/embire2/openwebpbx/actions/runs/50644554657) passed after two test corrections. The Debian installer bytes are unchanged.

## Hosted deployment

Hosted Main runs 1.0.35 with API 2.3.1. The authenticated [hosted checks](release-1.0.35-local-qualification.md#verification) covered Call Log, correct voicemail classification and preserved phone registrations. [Scheduled incoming calls](did-scheduled-destinations.md) and [API access](reseller-api-v2.md) are documented separately.

## Boundaries and upgrades

The guest had no external network route. Live email verification, public DNS, public certificate issuance, external STUN and carrier calling were outside this installation test. Hosted checkout, new carrier inventory and payment activation require operator configuration and separate verification.

The existing Debian signed channel offers 1.0.31 from 1.0.27. A signed 1.0.35 upgrade needs separate qualification for existing data, playback protection, recording maintenance and rollback. Use [Software Updates](updates.md) for installed servers. Windows and Android retain their own releases.
