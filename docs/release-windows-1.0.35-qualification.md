# OpenWeb PBX 1.0.35 for Windows Server 2025

[Download the complete ZIP](https://github.com/embire2/openwebpbx/releases/download/windows-v1.0.35/openwebpbx-1.0.35-windows-x64.zip) · [Installation](installing-windows-1.0.35.md) · [All release files](https://github.com/embire2/openwebpbx/releases/tag/windows-v1.0.35)

Install on a clean Windows Server 2025 x64 system with Desktop Experience.
An earlier PBX, a patch or a database server is unnecessary. Allow internet
access for prerequisite downloads and managed registration. The Windows
executables do not have an Authenticode publisher signature.

## Package integrity

- Release source [`fb51617d1`](https://github.com/embire2/openwebpbx/tree/fb51617d171d6bc85852866a9975f301248dc9c1) at `windows-v1.0.35`.
- `openwebpbx-1.0.35-windows-x64.zip` has 645,890,948 bytes. SHA-256 `daa003e1fafdf8802d709129da12b9475a17915d51454c751ed009d1efa8296f`.
- `openwebpbx-1.0.35-windows-source.tar.gz` has 52,715,233 bytes. SHA-256 `8129faab25a7009b949874c3c4e99feb6cae0fdef05f13dc08634b67c49c9cfc`.
- An independent check verified all 19,493 manifest entries, including 4,915 system WAV files. The installer identifies a full package and sets `previous_installation_required` to `false`.

## Build and regression tests

The [first native run](https://github.com/embire2/openwebpbx/actions/runs/50646153819) found a greeting test that reused a disposed HTTP client. The fixture now creates independent clients for voice lookup and speech synthesis. The [native build](https://github.com/embire2/openwebpbx/actions/runs/50646646626) produced the server, WinUI manager and updater at 1.0.35.0. All 91 native inputs matched the release tree and 1,111 files matched the build inventory.

The Windows tests covered 53 greeting controls, 69 callback controls, 82 updater checks and 14 server update and deferral controls. [Calling regression](https://github.com/embire2/openwebpbx/actions/runs/50650008048) and [Windows upgrade compatibility](https://github.com/embire2/openwebpbx/actions/runs/50647907467) passed. The independent compatibility checks cover recovery and worker behavior. They do not qualify an in-place upgrade to 1.0.35.

## Windows desktop

The designated Windows Server 2025 RDP machine already had a working 1.0.29 PBX and less than 4 GB of free space. The same complete ZIP passed SHA-256 verification and the ordinary `Install-OpenWebPBX.ps1 -Check` inside the interactive RDP session. The native assemblies reported 1.0.35.0. The WinUI manager opened a responsive **OpenWeb PBX 1.0.35** window in that session. The four installed services retained their original process IDs. This was a desktop and package test.

## Clean installation

A [separate clean Windows Server 2025 runner](https://github.com/embire2/openwebpbx/actions/runs/50651579891) downloaded the exact ZIP above and checked its size and SHA-256 before running the installer. The runner checked for earlier PBX files, registry entries and services before and after the read-only package check. IIS was already installed. The runner already had the Visual C++ runtime.

The standard installer ran with a local certificate and a synthetic name, with restore mode off. Extraction, setup and verification took 680.7 seconds. The new local PostgreSQL 18 database responded. FreeSWITCH, the PBX Core, the database service and the independent updater all ran. The test verified native call-engine readiness, private PHP upload storage, normal certificate trust, administrator login and **Software Updates** showing version 1.0.35. The Core reached **Registration required**.

The tenant API reference returned 2.3.1. IIS excluded the recording playback endpoint from access logging. An unknown recording link was refused. The installed PHP application passed synthetic PostgreSQL checks for call history, DID management and VC recording access, mail queuing and retention. The fixtures used an isolated database or schema and synthetic media. No customer data or live provider was used.

## Software Updates regression

The [first clean installation](https://github.com/embire2/openwebpbx/actions/runs/50648305639) started all four services and passed the authenticated page check. Its status endpoint omitted the Windows update controls because the shared code limited them to Linux. The corrected package restores the Windows control logic, including the native worker’s download verification flag, while retaining the Debian Dashboard check. Only two web files and their manifest changed in the ZIP. The new release source includes a regression test. Both the complete clean installation and the RDP desktop test were repeated on the corrected ZIP.

On the test desktop the second scheduled launch returned before the test started. Running the same check directly from the RDP session succeeded. A separate Windows PHP smoke test against the corrected web files passed ten checks with simulated worker status. They covered installed version, verification, stale and busy workers, rejection of an older offer and denial to a non-instance administrator. The test neither queued an install nor accessed the existing PBX database.

## Incoming-number test correction

The [second clean installation](https://github.com/embire2/openwebpbx/actions/runs/50650242971) used the current ZIP and passed installation, HTTPS, update controls, API, call history and recording checks. A separate incoming-number test loaded classes explicitly and omitted the plan policy class used by the number wizard. The application already included the class. Adding it to the test fixture allowed 229 checks to run on a disposable local PostgreSQL cluster. The final Windows run used the corrected fixture with the same installer, application and native components. The current test source in the main branch includes this fixture correction.

## Scope for operators

The tests stop before public tenant activation. Managed DNS and public certificate issuance, physical phones, live provider calls, delivery to an external mailbox and recovery from a customer backup remain separate checks. Hosted checkout and provider inventory remain on the hosted platform.

## Signed update and recovery

The [Windows Software Updates release](https://github.com/embire2/openwebpbx/releases/tag/windows-update-v1.0.35) offers **1.0.29 → 1.0.35** on the stable channel. The 1.0.27 → 1.0.29 step and the four earlier steps remain in the signed sequence. The Debian and Android envelopes are byte-identical to the preceding channel.

| Item | Verified value |
| --- | --- |
| Signed source | [`4a4ed9082`](https://github.com/embire2/openwebpbx/tree/4a4ed908208d496c6ff59f1cd416f82f2cb146ef) |
| Windows sequence | `1797875003` |
| In-place package | 645,893,814 bytes, SHA-256 `e49310c65b1e114b32f21f710c57f3d76824068b6a102890d7f194f9d1bd3ebc` |
| Standalone installer | 645,890,948 bytes, SHA-256 `daa003e1fafdf8802d709129da12b9475a17915d51454c751ed009d1efa8296f` |

The in-place archive updates `Upgrade-OpenWebPBX.ps1` and the inventory hash. All 19,492 other payload files match the standalone release. Existing IIS installations gain the API documentation route, private recording permissions and protection against logging recording share URLs. The upgrade preserves the meeting proxy configuration. The two packages share a filename fixed by the existing updater. Check the hash for the intended use.

The [first run](https://github.com/embire2/openwebpbx/actions/runs/50828648403) completed the upgrade. The process ancestry check rejected the operator rollback before restoration began. The [second run](https://github.com/embire2/openwebpbx/actions/runs/50833828491) used an independent operator but its test launcher omitted PowerShell’s required `-Mta` option. Recovery stopped before making changes.

The [third test](https://github.com/embire2/openwebpbx/actions/runs/50837556372) reached the restore operation and stopped on a native folder copy. A [diagnostic repeat](https://github.com/embire2/openwebpbx/actions/runs/50843477134) passed. Two more runs [reproduced](https://github.com/embire2/openwebpbx/actions/runs/50849365179) the [copy failure](https://github.com/embire2/openwebpbx/actions/runs/50849415194) despite short retries. A [targeted test](https://github.com/embire2/openwebpbx/actions/runs/50855636658) recorded Windows sharing violation 32 in the backup runtime during restoration. Another [diagnostic run](https://github.com/embire2/openwebpbx/actions/runs/50855962648) passed. The failing receipt identified the affected folder. It did not identify the process holding the file.

The corrected helper pauses new launches of the four PBX jobs that use the shared interpreter. It checks ownership, the maintenance lock and the sealed recovery inventory. It then waits up to 75 seconds for existing jobs and their interpreter to exit before replacing files. It never terminates a running backup. Persistent locks still prevent a successful recovery result. The [Windows compatibility test](https://github.com/embire2/openwebpbx/actions/runs/50860689659) covers transient and persistent locks, a delayed worker and child process, disabled settings and refusal to change an unrelated task.

A [disposable worker](https://github.com/embire2/openwebpbx/actions/runs/50862114197) held a synthetic file through every normal copy retry. The test ran the same worker check and copy functions as the signed update. They paused new starts, waited for a normal exit and restored the original content. A second mirror changed nothing. The [first fixture run](https://github.com/embire2/openwebpbx/actions/runs/50861861236) restored the file but propagated the successful copy status of 1 as a failed test. The repeat checked both copy statuses explicitly.

The [verified upgrade and recovery](https://github.com/embire2/openwebpbx/actions/runs/50861200473) exercised the corrected signed archive with both original guards.

The test installed the public 1.0.29 package on a disposable Windows Server 2025 Desktop Experience runner. The installed updater verified the signed catalogue and chose a single step. Its trusted helper performed the preflight and installation with a sealed recovery point. The selected updater restarted. Four PBX services, PostgreSQL 18, local HTTPS administration, API 2.3.1, Call Log, DID routing checks and native VC recording checks passed. Six protected tables, five installation fields and a sample WAV matched across the change.

A [second fresh Windows Server 2025 run](https://github.com/embire2/openwebpbx/actions/runs/50861225210) repeated the upgrade and recovery with the same signed bytes. Both runs preserved all six protected database tables, five installation settings and the test media. After both the upgrade and the recovery, all four worker schedules matched the original choices, including the disabled tenant-domain job on the second machine.

The independent operator then invoked the installed restore helper with that recovery point. The original 1.0.29 worker, services, HTTPS, protected data, media, web configuration, meeting settings and helper were verified after restoration.

This test used local certificates, synthetic data and pinned release bytes. Live carrier calls, active-call deferral on this exact step, an interrupted update, and the full multi-step route from older servers remain separate checks. [Update instructions](windows-server-updates.md)

## Live channel on the existing test server

On 21 December, the test machine's Windows service reported PostgreSQL as running, but the database did not respond to local requests. Its last checkpoint and successful release check were on 18 December. After confirming zero calls, the operator retained the cluster files, restarted the database and its dependent updater, and verified a new logical dump by reading it back. The original FreeSWITCH and Core processes stayed running. The cause of the earlier database stall remains undetermined.

The updater resumed five-minute checks. It detected 1.0.35 at 18:18 UTC, downloaded 645,893,814 bytes and reported ready at 18:23 UTC. There were transient management connection timeouts during verification. The ZIP, manifest and six-step catalogue hashes matched the public release. The web status in PostgreSQL and the desktop status agreed, and no request was pending. On RDP sign-in, the installed 1.0.29 manager opened the 1.0.35 notice with **Update now** enabled. Selecting **Later** left a red banner and all four service processes running.

The test session was logged off. The downloaded update remains staged on 1.0.29. This server had less than 5 GB free after the download. Expand the volume before an in-place installation. The two separate Windows Server 2025 runs above tested actual installation and rollback.
