# Debian 1.0.35 · Hosted deployment and private installer

18 December 2026. Hosted Main upgraded from 1.0.34 during a quiet calling window. The hosted rollout preceded the [20 December standalone release](release-1.0.35-qualification.md). The signed Debian update remains on 1.0.31.

## Extension Call Log

Use **Admin → Users → select an extension → Call Log**. The tab displays the PBX-local date and time, call direction, caller number, destination, outcome, answer confirmation and talk time. Only saved extensions are eligible. Authorized staff can reach the same tab through People. [Operating instructions](installing-1.0.35.md)

The importer now keeps the voicemail action and bridge timestamp. A switch answering to play a greeting does not establish a conversation. The admin history reader checks the original call detail within the authorized PBX and extension before displaying a result. It recognizes the old missed-call voicemail playback pattern without modifying stored historical records. Restored records use the available source number and answer timestamps. Missing data can produce Unknown. Time on an external answering machine cannot be distinguished from other connected audio.

## Verification

- Isolated PostgreSQL tests passed 34 call-record checks, 191 staff controls and 221 account API checks. The first new reader test needed a signed-in synthetic administrator. The existing account fixture assigned staff by position and omitted a role from its test department after housekeeping was added. Both fixture issues were corrected and the suites passed with normal permission checks.
- The verified encrypted pre-deployment snapshot and private file copies were retained. All 27 protected table comparisons matched. Nine registrations were preserved. FreeSWITCH, nginx, PHP-FPM, PostgreSQL, cron and the mail queue continued running through the 12.74-second handover. The Core and updater started at 1.0.35.
- An authenticated HTTPS browser run checked both extensions on a real missed call to voicemail, which showed No and 00:00:00. An answered 65-second call, busy and cancelled outcomes, both page directions, switching back to forwarding, the staff editor and the new-extension exclusion passed. The HTTPS version endpoint returned software 1.0.35 and API 2.3.1.

## Standalone archive

Source `899bacd62336c00944503f1c74c6609587edbe7e` on `debian-1.0.35-local`. Archive `openwebpbx-1.0.35-debian13-amd64.tar.gz` is 490,832,588 bytes with SHA-256 `754365e3ef3af2443da631c01e9540d44834fa39fbd5fd193066fe2b6c09d71d`. All 12,404 manifest entries and the standalone installation contract were verified. The build checked all 4,915 WAVs. Nine hosted web files and the native runtimes came from this archive.

The [fresh installation of this exact archive](release-1.0.35-qualification.md#complete-installer) passed on 20 December. The signed upgrade, Windows port and physical handset ringing are separate checks.
