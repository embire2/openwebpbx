# Windows Server 1.0.39 release verification

**Created by Keoma Wright (OpenWeb.Software)** · 30 December 2026

[Installation](installing-windows-1.0.39.md) · [Full release](https://github.com/embire2/openwebpbx/releases/tag/windows-v1.0.39) · [Checksums](https://github.com/embire2/openwebpbx/releases/download/windows-v1.0.39/SHA256SUMS-windows-1.0.39.txt)

## Complete installer

Use the [complete ZIP](https://github.com/embire2/openwebpbx/releases/download/windows-v1.0.39/openwebpbx-1.0.39-windows-x64.zip) on a clean Windows Server 2025 x64 system with Desktop Experience. Setup provisions local PostgreSQL, the calling engine and Core, the Windows manager, IIS, Admin 1.0.24, API 2.8.0, the background tasks and updater. It requires internet access for prerequisites and registration. No previous PBX or separate repair is needed.

| Item | Verified value |
| --- | --- |
| File | `openwebpbx-1.0.39-windows-x64.zip` |
| Size | 646,023,538 bytes |
| SHA-256 | `c8794154145f6da6efca84adc1bb3dd9388cea6188c695aa32f6acb49e8fa600` |
| Release source | [`81d086c36f2d45334911fcf48dbe779d7decd196`](https://github.com/embire2/openwebpbx/tree/81d086c36f2d45334911fcf48dbe779d7decd196) |
| Package verification | All 19,522 manifest entries matched, including 4,915 system WAV files |
| Application source | All 8,072 files in the [source archive](https://github.com/embire2/openwebpbx/releases/download/windows-v1.0.39/openwebpbx-1.0.39-windows-source.tar.gz) matched the source tree |

The [native build](https://github.com/embire2/openwebpbx/actions/runs/52766964259) used .NET SDK 10.0.401 on Windows and source `6309e9082173f08d6c83a4e222be30090e56b140`. The final packaging revision added Windows event handling, tests and the operator guide. Its native inputs were unchanged. Verification covered all 92 recorded source inputs and 1,111 build file hashes. The OpenWeb server, manager and updater executables have no Authenticode signature. Verify the ZIP before extraction.

## Clean installation

The [Windows Server 2025 test](https://github.com/embire2/openwebpbx/actions/runs/52769236354) downloaded the exact draft ZIP and checked its size and SHA-256. The Windows Server 2025 Datacenter runner (build 26100) had IIS and the Visual C++ runtime already installed. No existing PBX paths or services were present. The installation and checks took 604.825 seconds. Installation of those two prerequisites on an image without them remains a separate check. The package preflight and standard installer ran in a private administrator directory with a synthetic hostname, trusted local HTTPS and restore mode disabled.

Setup created PostgreSQL 18 and started FreeSWITCH, OpenWebPBX, OpenWebPBX-Database and OpenWebPBXUpdater. The native server, manager and selected updater slot matched 1.0.39. The instance reached the registration screen. The test checked 12 installed feature files, all 4,915 prompt hashes and the voice pack marker. The administrator signed in through IIS and saw 1.0.39 in Software Updates. An unknown recording link returned 404. Native SIP and RTP readiness passed locally. All four services were still running after the tests.

## Feature checks

- IIS served the public tenant reference and OpenAPI 2.8.0. The checks covered the wizard and calling allowance schema, the Voice 500 example and separate credential permission.
- Installed PHP tests used synthetic data for [calling minutes](user-calling-minutes.md), [user setup](installing-windows-1.0.39.md#add-a-user), scheduled numbers, call records and recording controls.
- The Windows event listener connected to the local FreeSWITCH service. Synthetic gateway retry, failure and recovery events used session-local PostgreSQL tables. Tests checked redaction and cross-PBX isolation. The gateway tests used a simulated firewall. [Trunk diagnostics](trunk-diagnostics.md)
- [Calling policy](https://github.com/embire2/openwebpbx/actions/runs/52767749935) passed separately. The native build ran 31 Windows updater controls and 13 notice checks. The manager opened a responsive window, required a verified download and retained a pending notice after postponement.
- Both [Debian 1.0.39](release-1.0.39-qualification.md) and Windows ship the same 6,613 web paths. Only the Windows health stream and event guard differ. All 4,918 prompt package files match. Hosted supplier credentials and the private Porta ordering worker remain outside customer installations.

The installed tests passed 34 call record checks, 259 number and routing checks, 149 user minutes and setup checks, 133 SIP diagnostics checks, 30 subscription checks and 12 gateway event checks.

## Existing installations

Keep the existing server and use [Software Updates](windows-server-updates.md). The signed upgrade remains [1.0.29 to 1.0.35](release-windows-1.0.35-qualification.md#signed-update-and-recovery). The [updater repair](windows-updater-repair-1.0.35.md) applies to 1.0.29 and 1.0.35. The 1.0.39 standalone installer includes the fixes.

The clean installation test covers local setup. Public registration, DNS, external certificate issuance, physical phones, carrier calls, two-way audio, external mail delivery, signed migration and rollback to an earlier installation require separate verification.
