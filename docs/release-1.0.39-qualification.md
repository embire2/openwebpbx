# Debian 1.0.39 release verification

**Created by Keoma Wright (OpenWeb.Software)** · 30 December 2026

[Installation](installing-1.0.39.md) · [GitHub release](https://github.com/embire2/openwebpbx/releases/tag/debian-v1.0.39) · [Mirror](https://github.com/embire2/openwebpbx/releases/tag/v1.0.39) · [Checksums](https://github.com/embire2/openwebpbx/releases/download/debian-v1.0.39/SHA256SUMS)

## Complete installer

The [full archive](https://github.com/embire2/openwebpbx/releases/download/debian-v1.0.39/openwebpbx-1.0.39-debian13-amd64.tar.gz) installs OpenWeb PBX 1.0.39, Admin 1.0.24 and API 2.8.0 on clean Debian 13 amd64. It sets up local PostgreSQL, FreeSWITCH, the web console, prompts, workers and updater. No earlier PBX or separate patch is required. Allow internet access for system dependencies and registration.

| Item | Verified value |
| --- | --- |
| File | `openwebpbx-1.0.39-debian13-amd64.tar.gz` |
| Size | 490,932,200 bytes |
| SHA-256 | `14169172f9f2a9cc9a701382cd06f5c1487489d517305c6d723485540d733b80` |
| Source | [`92b91e3b8346484d45bb924da0e91b5e222c9bcd`](https://github.com/embire2/openwebpbx/tree/92b91e3b8346484d45bb924da0e91b5e222c9bcd) |
| Archive | All 12,436 manifest hashes matched, including 6,613 web files checked against source |
| Matching source archive | [8,069 files](https://github.com/embire2/openwebpbx/releases/download/debian-v1.0.39/openwebpbx-1.0.39-debian-source.tar.gz) matched the source tree |

## Clean installation

The [clean installation test](https://github.com/embire2/openwebpbx/actions/runs/52768208648/job/163325941812) downloaded the exact archive from the draft release and checked the hash. The disposable Debian 13 amd64 systemd-nspawn guest ran on an Ubuntu 24.04 GitHub runner. The guest started without PBX files, used preloaded system dependencies and had loopback networking and a trusted local certificate.

Setup created PostgreSQL and the PBX schemas. All six services started, recording maintenance was present and the generated instance administrator signed in over HTTPS. Software Updates reported 1.0.39. All 71 selected installed files, 4,915 WAV files and the prompt pack marker matched. The test reached managed registration and shut down cleanly.

Anonymous HTTPS requests returned the API reference and OpenAPI 2.8.0 with 148 tenant paths. The checks covered the user wizard, the combined minutes constraint and the table for provider registration events.

## Calling and scope

- [Users](installing-1.0.39.md#add-a-user) supports voicemail and phone setup. The PBX with configured Porta Primary can assign an eligible incoming number. Outbound rules remain in effect.
- [Voice 500](user-calling-minutes.md) shares minutes across national and international calls. Separate [isolated call tests](release-1.0.39-local-qualification.md#voice-500) exercised the last six seconds of a combined balance and blocked both redials.
- [SIP trunk diagnostics](trunk-diagnostics.md) and [scheduled incoming destinations](did-scheduled-destinations.md) use the saved trunk and PBX time zone. The [hosted rollout](release-1.0.39-local-qualification.md#hosted-verification) has separate evidence.

Existing installations use [Software Updates](updates.md). The signed Debian channel still offers 1.0.31 from 1.0.27. Public activation, external DNS and certificate issuance, external email and carrier calls were outside the clean installation test.
