# Application updates

## New installation or existing server?

**New server:** download the complete installer for your supported operating
system. A clean installation requires no earlier OpenWeb PBX version. The
complete package supplies the application, calling engine, database setup,
registration, background services, system prompts and updater together.
[Debian installation](installing-1.0.37.md) ·
[Windows installation](installing-windows-1.0.35.md).

**Existing server:** use its Updates page to preserve the current configuration
and calling identities. The updater checks the signed release, its supported
starting versions, complete download and recovery snapshot. These existing-data
checks are separate from fresh installation. Do not rewrite version files or
clear trust to skip them.

| Component | Complete new installation | Updating an existing installation |
| --- | --- | --- |
| Debian 13 amd64 | Public **1.0.37**, complete standalone installer. [Install](installing-1.0.37.md) | The signed channel offers **1.0.31** from **1.0.27**. Use **Update Now** on a compatible server. [Qualification](release-1.0.31-local-qualification.md#signed-upgrade) |
| Windows Server 2025 x64 Desktop Experience | Public **1.0.35**, complete standalone installer. [Install](installing-windows-1.0.35.md). | Signed **1.0.35** is available from **1.0.29**. Windows 1.0.27 uses 1.0.29 first. [Signed qualification](release-windows-1.0.35-qualification.md#signed-update-and-recovery) · [Earlier releases](windows-upgrade-path-repair.md) |
| Android | Public **1.0.19** native app | Its own server/API compatibility and app update policy. |

Every future complete Debian or Windows release must include its current
updater and all required server components. A new user must not install an
older PBX or apply a separate PBX repair to complete fresh setup. Historical
patches and earlier qualified transitions remain available for existing users.
[Full-release policy](independent-platform-releases.md#every-server-release-is-a-complete-installer).

## Debian

[Debian 1.0.37](release-1.0.37-qualification.md) is available for clean installations. The signed updater still offers 1.0.31 from 1.0.27. An existing server can correctly report **Up to date** while a newer standalone installer is available. Keep the current installation and its backups until a signed offer supports your version.

Open **Admin → System → Updates** as an instance administrator. **Installed
version** identifies the running server. **Available release** shows a newer,
compatible signed offer reported by the updater. The page shows download
progress and indicates when the complete checksum matches the signed release.

**Update Now** queues the existing signed update transaction. The updater
prepares the download if needed, waits for active calls to finish, backs up the
installation and verifies recovery if installation fails. This manual request
can run outside the automatic window. **Install automatically** remains an
explicit policy choice. Save a daily UTC window and use the displayed browser
time to confirm the next start. [Debian installer](installing-1.0.37.md)

## Windows Server 1.0.35

Use [the signed channel](https://github.com/embire2/openwebpbx/releases/tag/windows-update-v1.0.35) to preserve an existing server. The direct 1.0.29 → 1.0.35 package contains the migration steps for private VC Recordings and the API documentation while preserving existing meeting URLs.

Sign in as an instance administrator and choose **Update Now** on the
Dashboard banner or in **Admin → System → Updates**. The Windows worker
checks every five minutes and downloads a compatible signed release.
Installation waits for approval and active calls to end. The installer uses
its recovery backup if the health check fails. Choosing **Later** dismisses the prompt. A scheduled installation still runs during its approved window. [Windows update instructions](windows-server-updates.md)

If you approve the PowerShell prompt and the version stays unchanged, check **Admin → System → Updates** for the current status. Confirm there is space for the download, staging and recovery copy. Keep recovery files and signed metadata intact. The [Windows repair](windows-updater-repair-1.0.35.md) checks storage before starting work and reports how much free space is needed. If a previous installation is still running, leave its files and services in place while expanding storage. Follow the [Windows update guide](windows-server-updates.md) for your installed version.

The dated records below retain their original versions and acceptance scope.

<!-- WINDOWS22-CURRENT-STATUS-BEGIN -->
## Previous Windows 1.0.22 — 4 November 2026

Windows Server 1.0.22 is frozen at product source
`8f4256e4e3cbce092791eea60d1c053e10810bb6` for **Windows Server 2025 x64
with Desktop Experience**. Its qualified signed-update minimum is **installed
Windows 1.0.21**. The full software suite, actual older-backup restore/reboot,
and distinct managed fresh setup with QR and natural scheduled backup pass.

Signed cases [41752080297](https://github.com/embire2/openwebpbx/actions/runs/41752080297) (original worker enabled) and [41722715796](https://github.com/embire2/openwebpbx/actions/runs/41722715796) (original worker disabled) pass. Published **2026-11-04T01:59:14Z**; public assets/canonical mirror, retained feed bytes and the ordinary installed public-feed Check verify.
Debian 1.0.22 and Android 1.0.19 retain their own artifacts and feeds.

[Windows qualification and limits](release-windows-1.0.22-qualification.md) ·
[Independent Linux/Windows/Android releases](independent-platform-releases.md).
<!-- WINDOWS22-CURRENT-STATUS-END -->

**Windows Server:** five-minute checks, automatic verified downloads, a native required-update modal and a red web-console banner leave services available when installation is postponed. The original packages require administrator approval for each installation. The [Windows updater repair](windows-updater-repair-1.0.35.md) adds an optional daily window with explicit administrator consent for PBX restarts. The Windows 1.0.22 record above describes an earlier signed release. See [Windows Server updates](windows-server-updates.md). The policy options below describe Debian.

Historical 4 November 2026 release table:

| Component | Scope recorded at that release | Existing-data update admission / status |
|---|---|---|
| Debian 13 amd64 server | Published **1.0.22** | Installed Debian **1.0.21 or newer**. |
| Windows Server 2025 x64 Desktop Experience | **1.0.22** | Installed Windows **1.0.21 or newer**; qualified signed route. |
| Android app | Published **1.0.19/code119** | Its own server/API compatibility and app policy. |

The hosted OpenWeb instance requires Android **1.0.19/code119** across every tenant. Independent installations start with an inactive minimum; set it under **Minimum direct Android release for every phone** after upgrading the core. Existing tenant policies are retained. Android confirmation/reopening may still be required; active calls defer replacement.

**Debian 1.0.22:** the signed updater requires installed **1.0.21 or newer**. Earlier installations need a separately validated migration path; the retained 1.0.21 guide describes its historical feed, rather than a current intermediate-upgrade recipe. This release preserves existing phone credentials, routes and tenant settings. Fresh installations complete managed registration through the setup wizard. Enabled managed backup and registration timers resume after maintenance; disabled and custom choices are preserved. See the [Debian guide](installing-1.0.22.md) and [qualification record](release-1.0.22-qualification.md). Windows is promoted separately; the retained Debian22 and Android19 signed envelopes must remain byte-identical through that promotion.

Open **Admin → System → Updates** to check the installed version, review an available release and choose how this instance updates. This setting covers every tenant on the instance; tenants do not install their own server database or application.

- **Let me choose** checks for releases and leaves installation to the instance administrator.
- **Download automatically** also downloads and verifies a complete package in advance.
- **Install automatically** installs the verified package during the chosen daily maintenance window, measured in UTC, once calls have finished. An explicit **Install when calls finish** request can run outside that window and still waits for idle.

Manual installation requests expire after 24 hours if they cannot complete; request installation again when ready. If an automatic installation fails, that exact release file is not retried automatically on every check or worker restart. An instance administrator must explicitly retry it, or a different verified release file must become available.

A separate updater service remains running while the PBX application restarts. Phones reconnect when the update finishes. An interrupted download does not stop calling. The updater checks a pinned RSA signature, expiry, version, platform, complete download size and SHA-256 before an archive can be installed. It also validates every package file and refuses older or conflicting release metadata. No database setting can supply a custom download URL or shell command.

Automatic updates begin with version **1.0.4**. Existing 1.0.3 instances need the one-time manual upgrade below to install the independent updater and its trusted signing key. Updates remain set to notify until an instance administrator changes the policy.

## Debian 13

Only Debian 13 on 64-bit Intel/AMD is supported. Ubuntu is not included. The installer creates PostgreSQL on the PBX computer; all tenants share the instance database.

The service is `openwebpbx-updater`. Its private downloads, logs, signed metadata and recovery state are under `/var/lib/openwebpbx/updates`, accessible only to root. The current trusted installation helper is `/opt/openwebpbx/tools/upgrade.py`. Application upgrades preserve private configuration, encryption keys, recordings and voicemail. Keep the normal media backup: update backups contain application files, database and private configuration, rather than another copy of all media.

For the first upgrade from 1.0.3, download the Debian archive, `update-manifest.json` and `SHA256SUMS` from the same reviewed release. Check the published checksums, extract the archive into a root-owned directory under `/root` and run:

```sh
./upgrade.sh --archive /root/openwebpbx-1.0.6-debian13-amd64.tar.gz \
  --feed-envelope /root/update-manifest.json --target-version 1.0.6 --check
./upgrade.sh --archive /root/openwebpbx-1.0.6-debian13-amd64.tar.gz \
  --feed-envelope /root/update-manifest.json --target-version 1.0.6
```

The check validates the signature, package, idle state and recovery prerequisites without stopping services. The installation command downloads nothing: both files must already be complete. Later releases use the currently installed trusted helper, including when launched from an extracted archive. Root-owned inputs and their parent directories must not be writable by other accounts.

Before shutdown, the helper checks database ownership, creates a private application/configuration/database backup, and records a durable journal. It pauses new calls, rechecks that no call or channel is active, stops the application services, and refreshes the database snapshot while they are quiescent. It applies migrations, verifies the running version and database, then activates the new independent updater slot. Automatic installation rechecks the window before shutdown.

A failed migration or health check restores the prior application and its complete database snapshot, including object ownership and grants. Migration-created tables/functions/schemas are removed. Recovery acts only inside the originally configured PBX database and verifies its database identity. The supported automatic recovery layout is a database owned by the application account, the standard public schema, application-owned objects, and the built-in PL/pgSQL extension. An existing legacy application account that already has PostgreSQL superuser privileges may also recover the standard schema and its original owners; the updater never grants these privileges. Custom schemas, extensions, large objects, or objects owned by another account without that existing privilege need an administrator-managed migration and are refused before shutdown.

The independent `openwebpbx-update-recovery` service runs before PBX services on boot. If power is lost during a migration, it completes rollback from the private journal before allowing the PBX to start. If the snapshot is missing/corrupt or recovery fails, the maintenance latch keeps application services stopped; it does not start a partially updated system. Keep the private backup and review its `upgrade.log` without sharing credentials or customer data. After correcting the external problem, run:

```sh
python3 /opt/openwebpbx/recovery/upgrade.py --recover
```

Do not delete the journal or maintenance latch to bypass recovery. Keep users off the PBX until the updater reports completion. Services briefly reopen during the final health check, before the update is committed; a crash in that interval can restore the saved database and lose changes made during that interval. Review any new calls, messages and settings before resuming normal use. The tested interruption occurred during migration, while application services were stopped; this is not a guarantee of lossless recovery from every possible hardware or storage failure.

A completed update is not automatically reverted after users have resumed work; a deliberate later restore needs an administrator to reconcile new calls, settings and media first.

## Windows Server

Windows Server 2025 x64 with Desktop Experience uses the independent C#
updater and signed **windows-update-manifest.json**. The signed
**windows-upgrade-path.json** retains the supported ordered history for
earlier Windows releases. The Debian 1.0.31 and Android 1.0.19 feeds each
have their own publisher metadata. [Windows Server updates](windows-server-updates.md) ·
[Debian installation](installing-1.0.37.md)

## Android phones

In **Tenant Admin → Updates**, tenant administrators choose a phone-update policy for their users: **Let users choose**, **Download automatically**, or **Require the update**. For direct APK installations, notification, background download and required-update choices use the same signed release feed, then verify the APK's application ID, version and signing certificate. Android system permission/installation confirmation still applies. An active call defers installation. The app reopens after replacement where Android permits it; otherwise a notification provides the reopen action. See [the Android guide](android.md) for actual tested devices and limits.

Starting with server **1.0.11**, an instance administrator can set **Minimum direct Android release for every phone** on the same Updates page. This requirement covers every current and future tenant, newly enrolled phones, and phones whose domain has no tenant assignment or phone policy. It starts inactive. Publish and verify the signed Android release and update the server first, then set its minimum; the server refuses a minimum newer than its own installed release. The 1.0.11 release uses Android version code 111.

An active instance requirement takes precedence over a tenant's notification or download choice while a direct app remains below that release. Tenant preferences are preserved: the 1.0.11 app resumes its tenant's saved choice once it meets the minimum. Older apps receive the compatible **Required** policy and still validate the available signed APK. A blank minimum removes the instance requirement. Only an instance administrator can set or clear it; tenant administrators can see it and change their later-release preference, but cannot lower it.

The minimum does not make an unavailable or unverified package installable. Downloads, supported platform/server checks, active-call deferral, urgent calling access and Android installation confirmation remain in effect. Google Play still needs its own fully published production release before a required update can be offered; a GitHub release alone does not force a Play installation. This setting does not install a Windows calling app.

The 1.0.7 phone UI adds a prominent update card with live download progress and notification navigation. The Google Play edition opens Google Play for installation and contains no APK self-installer. Store updates become required only after signed metadata confirms a fully published production Play version; publishing on GitHub alone cannot trigger that requirement. Google Play controls its own download, installation and reopening. See [Play publication](google-play.md).

This protects OpenWeb PBX application updates. Distribution packages, PostgreSQL and public TLS certificate operations remain administrator tasks. Version 1.0.12 includes a specifically pinned registrar-module correction for preserved phone identities: it is installed only with the engine stopped, after the prior module is atomically added to the recovery snapshot. An incompatible engine library is refused; rollback restores the previous module. Other call-engine replacements are separate tasks.

## Debian verification for 1.0.4

An isolated Debian 13 installation completed a signed 1.0.3-to-1.0.4 upgrade, retained its phone passwords, and passed an answered internal call with two-way audio afterward. The independent updater remained running across a PBX service restart. Verification covered an answered SIP call with two-way audio deferring installation without restarting services, a closed UTC maintenance window, automatic rollback after a failing migration and a failed health check, and abrupt termination of the entire test machine during migration followed by boot recovery. Database checks verified restoration of rows, comments, ownership and grants in the same database, removal of migration-created tables/functions/schemas, and both fresh-instance ownership and the existing legacy privileged-account layout. Signature tests cover tampering, expiry, future timestamps, replay/conflicts, wrong URLs, downgrade/minimum-version rules and unsafe archives. Production fault injection was not used.

A separate fresh-configuration smoke used Debian 13 with distribution prerequisites already installed. It created a new local database, administrator and default users; administrator HTTPS sign-in, an answered two-way internal call, version 1.0.4 health and automatic updater/recovery service setup passed. The installer refused an existing PBX database before changing application configuration.

## Debian Dashboard notice

On the hosted PBX, instance administrators see **Review update** on the
Dashboard when the current worker has a compatible signed Debian release
available. The link opens **Software Updates**, where **Update Now** waits
for active calls to finish. The notice is hidden when the server is current
or the worker's status is unavailable. The 1.0.31 installer includes this Dashboard notice. The current signed feed offers 1.0.31 from 1.0.27.
