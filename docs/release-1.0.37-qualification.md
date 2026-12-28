# Debian 1.0.37 release verification

**Created by Keoma Wright (OpenWeb.Software)**

[Installation guide](installing-1.0.37.md) · [Debian release](https://github.com/embire2/openwebpbx/releases/tag/debian-v1.0.37) · [Download mirror](https://github.com/embire2/openwebpbx/releases/tag/v1.0.37)

## Complete installer

The full package installs OpenWeb PBX 1.0.37, Admin 1.0.24 and API 2.7.0 on a clean Debian 13 amd64 server. It includes local PostgreSQL setup, FreeSWITCH, the independent updater, background services and 4,915 system prompts.

| Item | Verified value |
| --- | --- |
| Archive | `openwebpbx-1.0.37-debian13-amd64.tar.gz` |
| Size | 490,887,837 bytes |
| SHA-256 | `c7a66381bb2f399a7088b80f0d40f7252bcd8cf8d383805cfacb79ccfc1d4e9b` |
| Runtime source | `d5c6c1712d51ee290e2e4a3dca83915af0e5d61e` |
| Package checks | Installation contract and all 12,425 file hashes passed |

## Clean installation

The [Debian 13 amd64 installation](https://github.com/embire2/openwebpbx/actions/runs/52293553527/job/161722741356) used the exact release archive in a fresh systemd-nspawn guest on a GitHub-hosted Ubuntu runner. The guest had loopback networking, cached Debian packages and locally trusted HTTPS. An earlier attempt stopped during guest identification before the installer started. The retry changed only the lab harness.

The installer initialized PostgreSQL and the required schemas. All six services ran, recording maintenance was present, and the generated administrator signed in through the ordinary registration gate. Software Updates showed 1.0.37. The check confirmed Admin 1.0.24, the API 2.7.0 wizard contract, 61 installed file hashes, all 4,915 voice hashes and the pack marker. The guest shut down cleanly. Managed activation, public DNS and carrier calls remain separate checks.

## Feature checks

- The [User Setup Wizard](installing-1.0.37.md#add-a-user) and [scoped API](tenant-admin-api.md#user-setup-wizard) passed isolated checks for user creation, voicemail, optional inbound numbers, duplicate submissions, rollback and access controls. The PostgreSQL lab simulated the carrier and switch. The tests confirmed that outbound rules stayed unchanged.
- [Scheduled destinations](did-scheduled-destinations.md) passed 259 database checks and 258 synthetic Lua checks. Cases included adjacent time ranges, unavailable destinations, stale edits and preservation of unrelated rules.
- The API contract checks covered 148 tenant paths and 247 paths in the complete reference. The offline suites passed 21 standalone installer checks, 17 upgrade checks, 18 platform release checks and 12 update feed checks.

## Public downloads

On 28 December 2026 the [Debian source tag](https://github.com/embire2/openwebpbx/tree/debian-v1.0.37) and [mirror tag](https://github.com/embire2/openwebpbx/tree/v1.0.37) both resolved to the tested runtime commit above. All seven GitHub assets were downloaded without authentication and verified. The two installer downloads matched the exact 490,887,837-byte archive tested in the clean guest.

The [source archive](https://github.com/embire2/openwebpbx/releases/download/debian-v1.0.37/openwebpbx-1.0.37-debian-source.tar.gz) matched all 8,048 tracked files. Its SHA-256 is `0d3297bb91cdddfa277234131c04223b42d953fa2919eaf3d87a7804d74a8b71`. The signed Windows, Debian and Android offers and their existing download assets retained their original identities.

## Hosted deployment

The [hosted checks](release-1.0.37-local-qualification.md#user-setup-wizard-and-api-270) confirmed that the wizard displayed ten verified inbound-only 087 numbers on the PBX that owns Porta Primary. The scheduled worker refreshed the reserve. The hosted API documentation matched the contract and anonymous access to the wizard was refused. The deployment preserved all eight existing registrations. No production user was created for this test.

## Boundaries and upgrades

[Software Updates](updates.md) continues to offer the separately qualified [1.0.27 → 1.0.31 signed upgrade](release-1.0.31-local-qualification.md#signed-upgrade). An in-place upgrade to 1.0.37 still needs migration and rollback testing. Keep the standalone installer for new servers. Windows and Android retain their independent release histories.

Public registration, DNS and certificate issuance, external mail delivery, physical handset setup and carrier calls require separate tests. Provider credentials and ordering authority remain with the operator.
