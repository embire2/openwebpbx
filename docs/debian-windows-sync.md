# Debian changes to carry into Windows

The [Windows updater repair](windows-updater-repair-1.0.35.md) applies to the Windows 1.0.29 and 1.0.35 manager, service, upgrade helper and Software Updates page. It leaves the Windows application version and the Debian feature backlog below unchanged.

## Private Debian 1.0.39 · Admin 1.0.24 · API 2.8.0

| ID | Private Debian workflow | Windows acceptance still needed |
| --- | --- | --- |
| D39-01 | [Combined monthly calling minutes](user-calling-minutes.md) on one extension, including Voice 500 in the User Setup Wizard and API. | Verify schema migration, signed upgrade, restored balances, shared provider timers, alerts, scoped HTTP reads and writes and both administration forms under IIS. Keep installation-specific API keys and access grants outside the package. |

## Private Debian 1.0.38 · Admin 1.0.24

| ID | Private Debian workflow | Windows acceptance still needed |
| --- | --- | --- |
| D38-01 | [Voice & Chat trunk diagnostics](trunk-diagnostics.md) show live registration, suggested actions and redacted events for the saved trunk. A separate manual check verifies DNS and eligible TCP or TLS connections. | Verify scoped access and PBX changes in IIS, Windows gateway status and event capture, redaction, network checks and preservation of unsaved edits. Confirm actual carrier calls and two-way audio separately. |

## Debian 1.0.37 · Admin 1.0.24

The [complete Debian installer](release-1.0.37-qualification.md) includes the 1.0.36 work below and the following changes. Windows Server 1.0.35 retains its separate package and signed path. Verify Windows update recovery independently of Debian feature tests.

| ID | Debian scope | Windows acceptance still needed |
| --- | --- | --- |
| D37-01 | [Scheduled DID destinations](did-scheduled-destinations.md) add more targets, next-day copies and date-aware previews. | Verify the Windows wizard, API choices, callback priority and native boundary calls before shipping the expanded destination list. |
| D37-02 | [User Setup Wizard](installing-1.0.37.md#add-a-user) and [API 2.7.0](tenant-admin-api.md#user-setup-wizard) create users with voicemail and optional inbound DIDs. | Verify the Windows Admin flow, scoped API, default outbound rules and phone setup. The private Porta worker remains a Debian operator component. |

## Debian 1.0.36 · Calling Minutes

[Hosted and build scope](release-1.0.36-local-qualification.md) · [Guide](user-calling-minutes.md)

| ID | Delivered in Debian 1.0.36 | Windows acceptance still needed |
| --- | --- | --- |
| D36-01 | Per-user national and international limits in Users and scoped API 2.4.0, with used and remaining time. | Verify create, edit, zero, unlimited, monthly reset and role isolation in IIS. |
| D36-02 | PostgreSQL reservations and answered-leg timers apply to direct and forwarded calls. Internal and configured emergency routes remain available. | Exercise both South African prefixes, international calls, busy release, concurrent attempts, native timers, hold, failover and exhaustion on Windows Server. |
| D36-03 | The global mail worker handles 80%, 95% and 100% threshold receipts. | Verify the Windows mail dispatcher, six messages, duplicates and retry with an isolated SMTP server. |
| D36-04 | Full-install schema and restore support preserve accounting independently of user templates. | Qualify fresh installation, extension identity on restore, signed upgrade from 1.0.35 and rollback on Windows before publication. |
| D36-05 | API 2.5.0 adds a scoped extension Call Log, typed calling allowances and a tenant-local OpenAPI download. | Verify both reports on IIS, tenant aliases at /api-docs with and without the trailing slash, the configured API address and scoped denials. |
| D36-06 | [Porta Primary](porta-primary.md) and API 2.6.0 in hosted Debian source. The privileged reserve worker belongs only on the designated operator instance. | Carry the schema, scoped APIs and inbound route checks to Windows. Keep the shared billing identity and ordering job off customer installations. Verify that a normal PBX operates without supplier configuration. |
| D36-07 | [Eleven v4 narration](greetings.md) with a speech-only key for built-in Keoma and managed narration across classic forms. | Verify restricted-key voicemail, call handling and callback scripts in the Windows service. Confirm invalid keys and unverified overrides fail without changing existing audio. Keep customer keys outside the installer. |

The initial Debian 1.0.36 source was `f7849b459`. The Debian 1.0.37 package uses `d5c6c1712`, including the later API and provider changes.

## Windows Server 1.0.35

The [standalone package](installing-windows-1.0.35.md) brings the shared administration and calling workflows through Debian 1.0.35 to Windows. [Qualification](release-windows-1.0.35-qualification.md) records the exact clean-install checks. Provider accounts, hosted signup and payment processing remain hosted services. The [signed step from 1.0.29](release-windows-1.0.35-qualification.md#signed-update-and-recovery) preserved the test database, protected settings, meeting proxy and sample media. The independent operator restored the original version. Retest active-call deferral and interrupted-update recovery on this build.

## Debian 1.0.35

Windows now includes the scoped Call Log, voicemail classification and bridge timestamps. Verify the live Windows CDR
spool, busy, cancelled and answered calls, zero talk time for PBX voicemail,
hold time, paging and department restrictions. [Debian evidence](release-1.0.35-local-qualification.md)

The 20 December [compatibility run on the Debian tag](https://github.com/embire2/openwebpbx/actions/runs/50643656155) stopped at a whole-file comparison with an older shared recovery script. The original comparison also failed against the preceding public Debian branch. The test now verifies the current worker and reconstructs the historical reference for the original checks. The three reviewed differences cover greetings, recording retention and hosted recovery. An initial [follow-up run](https://github.com/embire2/openwebpbx/actions/runs/50644291237) exposed a missing fixture import in an isolated Python child. The [corrected run](https://github.com/embire2/openwebpbx/actions/runs/50644554657) passed the native Windows checks, including recovery locks and service startup checks. These test-only changes leave both the Debian package and Windows release unchanged. The Windows 1.0.35 release evidence above supersedes that compatibility-only result.

## Debian 1.0.34 changes included in 1.0.35

Windows includes scheduled DID routes and API 2.3.1. Use live provider calls to qualify dated incoming destinations, overlapping schedules, fallback and caller IDs on Windows. Verify API 2.3.1 dashboard key lifetime, inherited scope and dedicated minibar keys. Keep hosted carrier inventory, usage limits, checkout and saved payment methods disabled until the independent Windows service integration is verified.

## Debian 1.0.33

Windows includes destination recording, administrator playback, emailed links and seven-day cleanup. Verify live call audio, mail delivery and long-running worker scheduling.
[VC Recordings](vc-recordings.md)


Updated **28 December 2026**. This is the change ledger for Windows catch-up,
alongside the [release process](independent-platform-releases.md). Add a row
for every Debian feature, calling fix, migration or deployment change. Keep
the originating version and source commit even when Windows ships it later.
Update the Windows result only after checking the actual Windows package.

## Current versions

| Component | Current status |
|---|---|
| Hosted Debian at call.openweb.co.za | **1.0.37** application, native Core and updater, Admin **1.0.24** and API **2.7.0**. [Rollout](release-1.0.37-qualification.md#hosted-deployment) |
| Public Debian installer | **1.0.37** standalone for Debian 13 amd64. The signed Debian channel offers 1.0.31 from 1.0.27. [Installation](installing-1.0.37.md) · [Qualification](release-1.0.37-qualification.md) |
| Public Windows installer | **1.0.35**, complete standalone Windows Server 2025 x64 Desktop Experience installer. The signed channel offers 1.0.35 from 1.0.29. The previous 1.0.27 → 1.0.29 step remains available. [Qualification](release-windows-1.0.35-qualification.md). |
| Android | **1.0.19**. Server fixes do not imply an Android release. |

A hosted deployment, source commit and downloadable installer are separate
statuses. Debian 1.0.26 contains the Debian 24–26 features below. Windows1.0.27 now has its independent actual clean-install, signed23 update,
software calling, encrypted recovery and reboot qualification. Historical rows
retain their original source/version scope; later hosted overlays are separate.

## Windows 1.0.29 installation and signed update

The Windows package carries the shared Update 10 parser, clearer Software Updates page, restore upload diagnostics and First Calls controls. Native build checks and a clean Windows Server 2025 installation passed. An existing Windows 1.0.27 test PBX completed the signed 1.0.29 upgrade from the Dashboard. Full Windows 3CX restore and opt-in unattended Windows updates remain open. [Windows qualification](release-windows-1.0.29-qualification.md)

## Debian 1.0.31 — 29 November 2026

| ID | Debian change | Windows follow-up |
| --- | --- | --- |
| D31-01 | Dashboard token creation links to the selected PBX. Tenant-wide and PBX-scoped presets are available. | Qualify the Dashboard entry and scope selection using Windows authentication and routing. |
| D31-02 | Dedicated forwarding, voicemail, office routing, recording and routing-destination APIs. Meetings enforce host ownership. Contacts, history and personal recording reads have scoped endpoints. | Run the extension and authorization fixtures using Windows database, calling engine and media paths. |
| D31-03 | Hosted Team Admin add-on eligibility, enrollment and manual approval. Debian migration and full-backup compatibility are included. | Verify shared API and documentation behavior, including clear unavailability of hosted billing on an ordinary self-hosted instance. |

## Local Debian 1.0.30 — 27 November 2026

| ID | Debian change | Windows follow-up |
| --- | --- | --- |
| D30-01 | Eleven v4 prompt authoring and tenant-scoped WAV preview in Call Handling and Voicemail. Keoma defaults alongside six UK male and two UK female voices. Call Me Back supports a voice per prompt. Long text is generated in sections and saved as one recording. [Greetings](greetings.md) | Qualify the new native worker, private voice configuration, schema migration, long WAV playback and active-greeting preservation on Windows. |

## Debian 1.0.29 — 21 November 2026

| ID | Debian change | Windows follow-up |
| --- | --- | --- |
| D29-01 | Voice installation skips verified unchanged prompts and journals owned staging files for rollback. | Check for equivalent redundant Windows audio writes, interruption cleanup and slow-disk behavior through the signed Windows path. |
| D29-02 | Large backup imports use private disk-backed PHP upload storage on managed Debian installs, with clearer interruption and write errors. | Reuse cross-platform upload diagnostics and verify Windows temporary storage and restore behavior through its own installer. |
| D29-03 | First Calls records a result even when no call completed, shows the next test and indicates whether a backup route is configured. | Check the same tenant boundaries, call evidence and UI on a clean Windows instance. |

## Local Debian 1.0.28 — 20 November 2026

Debian 1.0.28 received a hosted deployment and isolated qualification. Debian
1.0.29 carries these changes in the next full public installer.

| ID | Local Debian change | Windows follow-up |
| --- | --- | --- |
| D28-01 | Shared version checks support the inspected V20 Update 10 build `20.0.10.1801` and retain `20.0.9.995`. The restore report covers unmapped service numbers and missing indexed voicemail audio. | Qualify preview, restore, preservation, software calling and media from the exact two archives on an isolated Windows installation. Repeat the unknown-build and tenant-isolation checks. |
| D28-02 | Updates shows the installed version, compatible offer, download verification and **Update Now**. The existing automatic mode shows the saved UTC schedule in browser time. | [Repair 1.0.35-3](windows-updater-repair-1.0.35.md#verification) verified explicit restart consent and separate manual and scheduled 1.0.29 → 1.0.35 upgrades. Reapply it after the original signed step. Verify unattended multi-step progression, active-call deferral, live withdrawal of consent and interrupted recovery with existing data. |

The hosted 1.0.28 overlay and test-host fresh installation passed. The
dedicated Debian signed test verified automatic recovery from a planned
startup fault and from the storage-limited voice migration timeout on
manual retry. Debian 1.0.29 later passed a signed upgrade on that test host.
[1.0.28 evidence](release-1.0.28-local-qualification.md) · [1.0.29 evidence](release-1.0.29-local-qualification.md#signed-upgrade-on-the-test-host)

[Local installation guide](installing-1.0.28.md) · [Roadmap](../3CX.md)

## Hosted outgoing-call repair — 18 November 2026

| ID | Hosted acceptance | Windows follow-up |
| --- | --- | --- |
| H26-CALL-01 | `d2a7a9a4c`: configured script-root loading avoids a Lua logging-global collision before provider selection.494 regressions pass; owner confirms Android1000 outgoing call and sound both ways. No routing/credential change. | Included in frozen `230545f817`; actual installed Windows27 configured mod_lua3 and SIP/RTP8 pass on the final signed original23 upgrade. Actual final9 fresh calling and signed normal16 mod_lua/SIP pass. Windows27 is independently published; immutable Debian27 archives remain unchanged. Carry into the next independently qualified Debian package. |
| H26-CALL-02 | [Calling release safeguards](calling-release-safeguards.md) and automatic 494-control push/PR workflow. Original policy fails the new regression; corrected policy passes. | Source-level check is shared. Real-engine call/media gates, required branch rules, live alerts and automated code rollback remain separate follow-up work; not claimed complete. |

## Hosted tenant API — 18 November 2026

Hosted PHP/UI source `2120ab3b073ce529cdc5fb4ee1fe8e6625de412b` adds the
installation-local tenant reference at `/api-docs` and a **Full tenant
administration** key preset. Nine existing scopes cover a tenant's current and
future CloudPBXs without instance, reseller or cross-tenant authority. Native
Main stays26; public Debian27 and Android19 artifacts/feeds remain unchanged.

| ID | Hosted acceptance | Windows follow-up |
| --- | --- | --- |
| H26-API-01 | Local123-path/153-operation reference/OpenAPI; tenant/PBX menus and key preset.26+117 PostgreSQL,29 DOM,334 reference,308 existing contract controls and actual UI key creation/revocation/isolation pass. [Guide](tenant-admin-api.md). | **Not in frozen Windows80526 package.** Carry the local reference/router/menu/preset and relevant isolation checks into a later independent Windows build. Do not describe the current Windows27 candidate as including this later overlay. |

## Debian 1.0.27 standalone release — 17 November 2026

One complete archive installs directly on clean Debian13 with no earlier PBX
or separate PBX patch. Package metadata and read-only preflight make this
explicit; existing-data updater admission remains a separate contract. Hosted
Main stays26. Public Windows23 and Android19 retain their own qualified bytes.

| ID | Debian change | Debian acceptance | Windows follow-up |
| --- | --- | --- | --- |
| D27-01 | Full-package installation metadata; no previous PBX required | Published27, source `72bb5406af4c057acb5ee4eddfd9d861d20d345f`; exact clean-machine/full-suite checks in the qualification record | Include and enforce full-release metadata in the next complete Windows package; qualify clean Server2025 setup |
| D27-02 | Help/check and full payload/old-data refusal before PBX/data writers | Published27; ordinary no-write/preflight and full installation checked separately from existing-data updates | Integrate the current ordered updater and required components; new full-package users must not apply the legacy repair |

[Installation](installing-1.0.27.md) · [Actual and reused evidence](release-1.0.27-qualification.md).
Existing D24–D26 Windows catch-up rows remain open until the relevant Windows
package passes; a newer Debian version does not claim Windows parity.

## Debian 1.0.26 public release — 16 November 2026

Debian 1.0.26 is independently published with signed minimum 1.0.22, immutable
`debian-v1.0.26` source and matching canonical `v1.0.26` assets. The earlier
Nov11 candidate retains its separate evidence. Windows remains 1.0.23 plus its
additive updater repair; Android remains 1.0.19.

[Installation](installing-1.0.26.md) · [Actual qualification](release-1.0.26-qualification.md).
Rows D24–D26 remain Windows catch-up requirements; shared source does not accept
a port. Existing dated evidence retains its original scope.

## Changes since the Windows 1.0.22 baseline

| ID | Debian version | Feature or fix | Debian status and source | Windows catch-up status / required checks |
|---|---|---|---|---|
| D23-01 | 1.0.23 | One add/edit DID wizard and one incoming destination; trunk and number pages show the same route. | Hosted and public; `d27583e7`. | **Published Windows 23.** Actual PostgreSQL/browser checks and final signed update/data preservation pass. |
| D23-02 | 1.0.23 | Preserve leading zeros on external forwarding; explicitly match local/international DID forms and prevent a disabled number falling through to another trunk destination. | Hosted and public; `d27583e7`. | **Published Windows 23.** Route/number-format controls and original-data restore/reapply pass. |
| D23-03 | 1.0.23 | Select Call Me Back as a DID destination; guide service setup without replacing the old route before it is ready. | Hosted and public; `d27583e7`. | **Published Windows 23.** Actual browser handover checks pass. |
| D23-04 | 1.0.23 | Saved per-PBX number format, including supported restore mapping, without guessing a country for an existing PBX. | Hosted and public; `d27583e7`. | **Published Windows 23.** Per-PBX controls and original configuration preservation pass. |
| D23-05 | 1.0.23 | Complete Debian package includes stable reusable QR credentials and their additive migration. Viewing, emailing or scanning does not rotate a code. | Public 23 and hosted; [QR behavior](../readme.md#connect-android-with-a-qr-code). | Included in Windows 22 and 23. Final signed update and original-data restore/reapply preserve QR setup. Recheck future migration changes. |
| D23-06 | 1.0.23 | Shared RTP timestamp policy and ordinary provider routing retained through the DID changes. | Debian fresh and signed-upgrade UDP/TLS software calls pass. | **Published Windows 23** retains its Windows-only receive buffer policy. Four registrations/four two-way calls and all 16 audio streams pass. Preserve that policy during later ports. |
| D24-01 | 1.0.24 | Select a SIP trunk for the callback-to-client leg only. Preserve onward provider selection, normal routing and incoming destinations. | Live and committed `6471988d0`. | **To port.** Test selected-provider auth/caller ID/availability, no silent fallback, and unchanged onward/default routes. |
| D24-02 | 1.0.24 | Nine named speed dials, slots 1–9, managed by administrators and an explicitly linked user's My PBX page. | Live and committed `6471988d0`. | **To port.** Apply additive schema; test tenant/user isolation, unique account links and clear/save validation. |
| D24-03 | 1.0.24 | Authenticated callback DTMF can save, clear and call speed dials. Linked PBX phones can use `**1` through `**9`. | Live and committed `6471988d0`. | **To port.** Test production Lua, permissions, prefix checks, quota/time limits and ordinary provider choice for direct shortcuts. |
| D24-04 | 1.0.24 | Administrators edit nine Keoma script stages, including callback prompts; display requested, recorded and default text. | Live and committed `6471988d0`. | **To port.** Check all stages, `{companyname}` substitution, length limits and Windows audio paths. |
| D24-05 | 1.0.24 | Generate narration through the existing Greetings worker. Keep the previous ready recording during generation or provider failure. | Live; one ordinary Keoma job and HTTPS playback verified. | **To port.** Exercise actual worker/audio generation, immutable versions and failure fallback. Preserve custom recordings. |
| D24-06 | 1.0.24 | Confirmed **Reset Default Scripts** removes assignments/text overrides without deleting recordings. | Live and committed `6471988d0`. | **To port.** Verify default selection, active-recording archive guards and unchanged custom audio. |
| D24-07 | 1.0.24 | Additive callback schema and matching native Core/updater version metadata. | Live; existing rows, QR/private configuration and calling-engine generation preserved. Native build defaults match checkout VERSION24; the deployed binaries already use explicit Version24. | **To port.** Include schema in fresh install and upgrade; test restore from older schemas, native version coherence and signed update/recovery. Keep the frozen Windows23 checkout at Version23. |
| D24-08 | 1.0.24 | Restore extension 1000's original provider selection after the replacement provider rejects calls with 403 Auth Failed. | **Live; user confirms Android connects with sound both ways.** The original-credential software call also returns 200 through the existing OpenWeb Porta provider; its configured G.729 is preserved. New reseller account still needs provider-side correction. [Details](outgoing-calls-1.0.24.md). | **Hosted configuration only.** Do not copy this customer's route into Windows or other tenants. Test their own permitted provider and caller ID. |
| D24-09 | 1.0.24 | Honour imported provider SRTPDisabled on its outgoing leg and display that effective setting when editing provider options. | **Live**, `06f139229`. Explicit options override the imported default; native mandatory-SRTP caller/plain-provider check passes. | **To port.** Preserve the phone's encryption and configured codec order. Test restored plain providers, explicit overrides and native media negotiation. |
| D24-10 | 1.0.24 | Distinguish 183 early media from an actual answer in outgoing/queue callback attempts; preserve final rejection and existing safe fallback policy. | **Live**, `06f139229`. Actual-answer hooks and final bridge cause control results; answered calls never duplicate, and no backup is invented. | **To port.** Run 183→403/503, genuine-answer→later-error, cancellation, unknown-success and last-provider-failure regressions plus native calls. |

The full 1.0.24 feature scope, scripts and verification are in
[Call Me Back and Speed Dial](call-me-back-1.0.24.md). Actual carrier/handset
acceptance remains separate from isolated provider and software-phone checks.

## Windows-specific changes to preserve

| Change | Source / status | Keep when carrying Debian changes forward |
|---|---|---|
| Recover permissions after the normal importer has consumed a transient call-record XML file. | `03050db58823dc5c5c014cadede83296fb00a620`; corrected Windows source `e1aaad63f9`. Native 89 controls, actual corrected recovery and genuine normal 22-to-23 update pass; unchanged late rollback is explicitly reused from Windows 22. [Scope](release-windows-1.0.23-qualification.md). | Only the narrowly validated absent default-spool UUID file is admitted. Keep all other ACL, link and I/O denials. |
| Windows receive buffer while bridging. | Published Windows 23; [actual scope](windows-local-1.0.23.md). | Preserve explicit administrator choices and the separate POSIX behavior. |
| Native manager and five-minute update notice. | Public Windows 22 baseline retained in 23; automatic updater/manager restart verified on the final 23 package. | Keep desktop modal, web notice, service continuity before installation, verified predownload, call-aware installation and restart. |
| Signed ordered Windows upgrades and legacy bootstrap. | Updater component `1.0.23+upgrade-path.1`; [scope and qualification](windows-upgrade-path-repair.md). **Published repair, 16 November:** actual 21→22→23 transactions, preserved customer identities and final launcher pass. Full 23 installers/feeds retain their original bytes. | Retain separate catalogue trust, exact historical envelopes, current installed-version admission, one bounded approval, call-aware backups/recovery and catalogue publication guards. Do not infer Debian26 feature parity. |
| Windows API verbs and upload admission. | Frozen Windows source `06d651d49`; actual company/admin/personal controls and isolated API/UI/upload controls pass. Retained failures include IIS401.3 before PHP. | Preserve scoped PHP method mapping, native file permissions and explicit upload-module preconditions. Exact final7 current-installed API and restore acceptance is still required. |
| PowerShell5.1 protection-worker entrypoint. | `fcf21dd48` retains the one-line native argument correction;23 actual Windows controls prove old failure, corrected argv/body-once/exit codes and isolated Python paths. | Keep single-quoted Python literals inside the PowerShell native command. Actual tenant and full backup/restore remain release gates; source tests alone are insufficient. |
| Windows background onboarding admission. | `5b264a7f0`;28 portable and15 native controls accept a30-second background acquisition while foreground5/Linux behavior and authority remain intact. | Propagate explicit background context to image helpers and scheduled ticks; preserve fail-closed I/O, restore holds and one execution of the business body. New full installation/registration must pass. |
| Bootstrap IIS object lifecycle. | `61325afe1`; unforced old/current native reproduction proves cached-object HRESULT0x800710D8 and corrected HTTP200, with original IIS/runtime/services restored exactly. | Reacquire the site/pool through a new manager after commit. Exact-source CI has five source controls; native IIS is separate. Actual final6 clean native installation passes0/2272.403899s; its unchanged initial writers are explicitly reused for7. |
| Windows tenant certificate callback budget. | `230545f817`; actual callback normal exit242.362s exceeds old240-second outer limit. Native245-second control: old times out, corrected operation completes once.30 portable+13 native CI controls pass. | Only Certify gets900 seconds; other operations remain240. Keep online-chain/default TLS/ACLs/arguments/guards exact. Final7 complete manual application/current UI/API/software calls pass; tenant creation times out, so restoration/reboot remain unqualified; no installed leaf patch or certificate replay. |
| Windows protection preclaim admission. | `07c55aae58` preserves product `6a4a228a3d`; actual34portable+7native controls and full8 signed normal15 pass. The original one tenant request completes naturally after full8 installation; tenant verification/restoration and preserved QR/API/calls pass. | Preserve native32/33-only contention, post-wait holds, fatal errors, body-once and Linux/foreground behavior. Original7 timeouts stay failed; final8 full-verification sharing failures and unexecuted restore remain distinct. |
| Scheduled Windows full-recovery admission. | Final9 `7c5fa6da02`, qualified child `ccccfe56ed`: compound three-lock sharing acquisition retries for30seconds, releases every handle before waiting, rechecks holds and executes the body once. Actual88 controls/six native groups/nine certificate controls plus exact-source CI pass. | Keep default CLI/import/Linux behavior and fatal path/ACL errors. Actual final9 direct clean RDP installation, original23 signed normal16, encrypted tenant/full recovery and warm reboot pass. Public download/readback is recorded separately. |
| Same-instance full-restore phone TLS. | Final9 validates exact current/archive master32, JSON/PEM, keypair/SAN/time/thumbprint and read-only current machine-store identity before retaining valid same-instance TLS. Mismatches keep replacement Pending. Final8 source concern is not a runtime restore failure. | Require a positive actual same-instance proof against the exact encrypted archive before normal full restore. Never skip Pending merely because the target is populated; no trust/store/key mutation to make acceptance pass. |

Windows27 also retains dedicated legacy terminal handoff (`ced796783`) and
pre-claim registration snapshot coordination (`138c5cef2`). These Windows-specific
source corrections have native controls; Windows27 has actual fresh RDP,
signed23 update, tenant/full recovery and reboot acceptance. Earlier AUTO6 is
reused only under the explicit unchanged-closure/native/data proof.
Source-assisted manual recovery of the earlier failed candidate remains separate.
Current qualified candidate source is `ccccfe56ed7012455e1cf00395407389a7226daf`
(packaged input `7c5fa6da02607df65d082ca3147901875a6faef3`);
[qualification](release-windows-1.0.27-qualification.md) distinguishes actual, reused
and failed results. Public Windows is27. Port later hosted API presets/local
docs independently; a version cannot prove parity.

## Before promoting a Windows catch-up release

1. Freeze a Windows source commit; include each applicable row above and
   record deliberate platform differences. Never infer parity from `VERSION`.
2. Check Windows paths, service accounts, audio access and native dependencies.
   Exercise the additive migration in fresh install, upgrade and old-backup
   restore. Preserve phone passwords, reusable QR codes and custom recordings.
3. Run the affected browser, PostgreSQL and production-Lua controls plus
   software calls. Qualify signed installation/recovery using the complete
   Windows package. Reuse explicitly unchanged evidence instead of rebuilding
   unrelated native dependencies.
4. Record the tested package/source hashes, update this ledger and the Windows
   qualification document, then publish Windows independently. Retain Debian
   and Android signed feeds byte-for-byte and update the README/download site.

## Hosted Debian 1.0.25 — 6 November 2026

| ID | Feature | Debian status | Windows acceptance required |
|---|---|---|---|
| D25-01 | Full-instance backup from Dashboard; verified and confirmed web restore | Live; encrypted engine retained, browser access and disposable-tenant worker round trip pass. Full production media backup/download and isolated replacement recovery now pass; see the [9 November record](backup-recovery-2026-11-09.md). | Port root recovery queue to SYSTEM and qualify populated-target rollback, private identity/media and service restart. |
| D25-02 | Tenant-scoped encrypted backup/download/check/restore | Live; same-instance recovery, current credentials/usage/history/ownership/keys/billing preserved. | Port worker paths/ACLs, tenant media isolation, authentication/tamper checks and failure recovery. |
| D25-03 | Reseller packages, extension allowances and simultaneous-call admission | Live; 47 PostgreSQL and 21 native admission controls pass. Legacy allocations remain unchanged. | Port schema and atomic calling admission; test concurrent registrations/calls and Windows audio policy unchanged. |
| D25-04 | Templates with provider presets, package binding and working modern administration | Live; modern template provisioning and starter package verified. | Test fresh template services, isolated provider credentials, defaults and restored legacy tenants. |
| D25-05 | Hosted resource pricing, repeat-safe orders and explicit approval | Live; priced requests and approvals. Payment collection remains external. | Test owner/reseller/operator roles, no self-service quota escalation, approvals and self-hosting exemption. |
| D25-06 | Scoped API v2 and API key creation/expiry/rotation/revocation | Live; v1 preserved, 140 v2 paths/75 actions, fresh permissions and key ancestry checks. | Port front-controller hosting and fresh permission/scoping checks; qualify every supported operation and secret redaction. |
| D25-07 | Debian installer worker/API integration and matching native25 metadata | Live matching Core/updater25, isolated upload pool and root recovery timer; no new public installer claim | Independently build and qualify Windows package after the feature ports. Do not reuse Linux worker units. |
| D25-08 | Long-backup heartbeats, automatic progress/session handling, balanced compression and correct restored status | Hosted 1.0.25 maintenance; 21 backup and 54 tenant checks pass. Actual full archive/download and replacement restore verified; results are in the [recovery record](backup-recovery-2026-11-09.md). | Port worker liveness/restored status to SYSTEM; bundle shared web changes and independently qualify large archives, service holds and recovery. Windows compression remains a separate implementation. |

[Hosted25 verification, storage and distribution limits](reseller-1.0.25.md). Windows catch-up must preserve current app/QR revocations, callback usage and history during tenant recovery; port the body-free upload admission and isolated worker behavior.

Windows upload ports must isolate body-reading settings from ordinary web and phone XML handlers; Debian uses a separate PHP pool and body-free server admission. Qualify ordinary sign-in, registrations, header CSRF, early rejection and populated restore.

## Hosted Debian 1.0.26 — 11 November 2026

| ID | Feature | Debian status | Windows acceptance required |
|---|---|---|---|
| D26-01 | Personal API keys and `/me` workflows | Live; current extension identity, own calls/voicemail/status/devices/password/QR/contacts/speed dials/conferences. Role withdrawal tested through both public API addresses. | Port web navigation and current-role validation; test ownership, expiry, delegation, QR stability and app/desk-phone credential separation. |
| D26-02 | Explicit department API authority | Live; `/staff` applies existing roles to configuration, reports, media, calls and staff delegation even for broadly privileged issuers. | Verify injected access scope on Windows; no inherited owner bypass; cross-department and cross-tenant denial. |
| D26-03 | Company/personal contact CRUD | Live; ownership and validation, transactional updates, stable imported contact IDs. | Exercise imported contacts, concurrent writes and no changes to unrelated entries. |
| D26-04 | Public API gateway, comprehensive docs and panel links | Live; 197 paths/250 operations; API Keys and API Documentation in both admin panels and My PBX; v1 preserved. | Port installation front-controller hosting, API auth/body admission, public links and all supported routes. Public hosted gateway is nginx-specific, not an IIS configuration to copy. |
| D26-05 | Matching26 native metadata and complete Debian bundle | Public 26 with matching Core/updater, source `5b60f57458ab336cc5c9e928128054b8d9491bba`; 488851358B/SHA256`3f951c94b2454e4f232f07126d3782ae8a2fa6e9d51fed270f2c27112963cfb5`. Fresh/upgrade/recovery acceptance is recorded separately; the old local candidate retains its own evidence. | Build Windows independently; qualify complete package, service-account file access, signed upgrade/rollback and backup recovery. Never set a version to claim parity. |
| D26-06 | Web personal API stable QR/reset uses live staff-key authority; native app password-generation guard stays separate | Published Debian 1.0.26, source5b60;18focused controls, diagnostic16controls and15actual personal API controls on the corrected unmodified fresh package pass. Original QR identities and role-withdrawal boundaries are verified. | Port exact PHP dispatches; verify me:credentials/write/confirmation, current own binding, stable reuse and role withdrawal without resetting unrelated QR identities. |
| D26-07 | Accept exact stock Debian22 root-plus-index nginx syntax when installing reseller/API support | Published Debian 1.0.26, source5b60;17installer controls and actual original22/23 signed upgrades plus original22 late-failure automatic recovery pass. | Linux nginx integration only; preserve Windows IIS guards. Do not copy this parser into Windows or infer Windows26 parity. |

[Actual API scope and tests](api-1.0.26.md). These historical follow-ups are now
covered by the separately qualified Windows27 scope above where included; later
hosted2120 API presets/local reference remain excluded.
