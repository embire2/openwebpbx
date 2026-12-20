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

Existing installations should use [Software Updates](windows-server-updates.md). The signed Windows channel stays at 1.0.29. This publication leaves the Debian and Android feeds unchanged.
