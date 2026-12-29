# OpenWeb PBX working guide

Updated **29 December 2026**. Start with this guide, then read the part of the [roadmap](3CX.md) that covers your task. The roadmap tracks delivered workflows and open acceptance criteria. [Feature coverage](docs/feature-coverage.md)

## Private Debian 1.0.39

The [local installer](docs/installing-1.0.39.md) adds [Voice 500 shared calling minutes](docs/user-calling-minutes.md) and API 2.8.0. Preserve separate national and international balances unless an administrator explicitly selects a combined allowance. Keep provisioning credentials restricted to authorized PBX targets and outside the published code. No automatic payment activation or GitHub release accompanies this change.

## Current Debian release

**Debian 1.0.37** is the public standalone installer for clean Debian 13 amd64. Hosted Main runs [1.0.39](docs/release-1.0.39-local-qualification.md) with Admin 1.0.24 and API 2.8.0. The [private Debian 1.0.38 candidate](docs/release-1.0.38-local-qualification.md) adds [live trunk diagnostics](docs/trunk-diagnostics.md) with Admin **1.0.24** and API **2.7.0**. Keep the archive and signed channels separate. The signed Debian channel offers 1.0.31 from 1.0.27. [Installation](docs/installing-1.0.37.md) · [Verification](docs/release-1.0.37-qualification.md)

- The exact 1.0.37 archive passed an isolated Debian 13 installation with local TLS, a new database and administrator sign-in. Keep external activation, carrier calls and signed upgrade tests separate.
- Use customer archives only for authorized local inspection and isolated restore qualification. Keep unknown builds gated, imported trunks disabled and unsupported objects visible in Restore Report. Compare credentials and media privately.
- The owner confirmed calling works on the live test PBX on 21 November. Record that pilot substep independently from carrier failover, an independently guided signup and the physical-device matrix. Use the existing caller and tenant boundaries when recording first-call results. [Roadmap](3CX.md)
- The goal is functional 3CX-level workflows in an independent OpenWeb implementation. Proprietary 3CX clients and hosted services require OpenWeb equivalents. Keep each platform's delivered status separate from the broader parity goal.

## Windows Server 1.0.35

The [signed updater repair](docs/windows-updater-repair-1.0.35.md) supports 1.0.29 and 1.0.35. Preserve the original installers, signed manifests and ordered catalogue. The new worker requires explicit Windows restart consent. Reapply the repair after the original 1.0.35 upgrade has finalized.

The complete Windows Server 2025 x64 installer is tagged `windows-v1.0.35` at `fb51617d171d6bc85852866a9975f301248dc9c1`. [Install](docs/installing-windows-1.0.35.md) · [Qualification](docs/release-windows-1.0.35-qualification.md)

The [signed Windows update](https://github.com/embire2/openwebpbx/releases/tag/windows-update-v1.0.35) is sequence `1797875003` with a direct step from 1.0.29. Keep the five earlier signed steps and both independent platform feeds intact. The update ZIP carries the in-place migration helper. Its hash differs from the clean installer of the same name. [Upgrade and recovery checks](docs/release-windows-1.0.35-qualification.md#signed-update-and-recovery) · [Windows ledger](docs/debian-windows-sync.md)

The first operator rollback check refused an unverifiable process chain before making changes. The independent administrator test restored the sealed 1.0.29 baseline on Windows Server 2025. Preserve the ancestry check and the distinction between a controlled operator rollback and automatic recovery from an interrupted upgrade.

The earlier 1.0.29 test confirmed feed detection, the signed download, the Windows manager prompt at sign-in and the **Later** option. Keep recovery copies and expand storage before retrying on a full drive. Two disposable Windows Server 2025 systems passed the complete upgrade and operator rollback.

## Hosted and public Debian 1.0.37

The [User Setup Wizard](docs/installing-1.0.37.md#add-a-user) and [API 2.7.0](docs/tenant-admin-api.md#user-setup-wizard) are live. The published standalone installer is from `d5c6c1712`. Preserve the original 1.0.37 archive. User creation uses the shared Porta Primary SIP identity and verified inbound-only aliases. Leave outgoing calls on the configured outbound rules. The private worker supports verified TLS for the hosted database. Keep its credentials and operator configuration private.

The [DID schedule](docs/did-scheduled-destinations.md) is live on Hosted Main. Start new Debian work from the published release or its successors. Keep the public tags and installer bytes unchanged. The [qualification record](docs/release-1.0.37-local-qualification.md) distinguishes hosted verification and archive integrity from clean installation, signed upgrade and carrier calling. Preserve the hosted wizard’s number-format and recording controls.

## Previous hosted and private Debian 1.0.36

[Hosted speech update](docs/release-1.0.36-local-qualification.md#hosted-speech-update-on-24-december) on 24 December. The restricted ElevenLabs key works with the pinned Keoma voice and eight UK voices. Keep secrets in private configuration. Preserve custom voice verification and all existing recordings. The checked assembly and five PHP files are live. Rebuild and qualify the private installer before publication.

[Porta Primary](docs/porta-primary.md) was introduced in API 2.6.0. The previous 1.0.36 installer carries 2.5.0. The original 1.0.37 installer carries 2.6.0. The owner approved the existing reseller account. Replenishment is active with ten verified 087 aliases. Public sales remain paused. Never duplicate the reseller login or publish the operator files.

[API 2.5.0](docs/tenant-admin-api.md#calling-minutes-and-call-log) adds extension call reports and typed calling limits. Keep /api-docs on every tenant origin. Verify the configured API host, scoped keys and session-free documentation. The first 1.0.36 archive and its clean-install evidence cover API 2.4.0. Revised private build `c5a9f7fad` passed archive and route checks. Requalify a clean installation before release. See the [revision record](docs/release-1.0.36-local-qualification.md#api-250-revision-on-22-december).

[Calling Minutes](docs/user-calling-minutes.md) is live on Hosted Main and part of the 1.0.37 Debian installer. Existing users keep unlimited minutes. The two policies reset monthly in the PBX time zone. +27 and 0027 are national. Test saves on isolated systems. The encrypted recovery check preserved usage and alert IDs. The installed mail worker delivered six alerts to a loopback inbox. Physical calls, external inboxes and a Windows rollout remain separate. [Debian qualification](docs/release-1.0.36-local-qualification.md)

## Hosted Debian 1.0.35

The installer and source tag `debian-v1.0.35` use commit `899bacd62336c00944503f1c74c6609587edbe7e`. Keep the independent signed feeds intact. Private test and publication receipts are indexed by `/srv/openwebpbx/state/active-debian135-public-path.txt`.

Admin → Users → select an extension → Call Log distinguishes an answered connection from PBX voicemail. Keep the staff report boundary and existing historical records. A reachable registration alone cannot establish that the intended handset rang. [Test evidence](docs/release-1.0.35-local-qualification.md) · [Operator guide](docs/installing-1.0.35.md)

## Hosted Debian 1.0.34

- The hosted plans pass adds scoped tenant API keys, dated DID routes and verified-email signup. Managed plans use dedicated carrier inventory and native South African call enforcement. See [Hosted plans](docs/hosted-plans.md) and [scheduled DID routing](docs/did-scheduled-destinations.md).
- API **2.3.0** uses PayPal as the default and Paymento as the alternate. Guest eligibility is decided at checkout. PayPal-saved methods require merchant approval and opt-in. Each customer-initiated top-up extends service by 30 days. Prepare and qualify dedicated carrier stock, payment credentials, prices and signed settlement before opening signup. Keep synthetic test data and live carrier inventory in separate records. [Hosted billing](docs/hosted-plans.md)
- Hosted API **2.3.1** gives newly created dashboard keys no expiry. Replacing a legacy key preserves its deadline. Delegation remains limited by its parent. The minibar connector has its own one-PBX key type. A normal HTTPS administrator sign-in verified creating, using, replacing and revoking an OpenWeb tenant key, including denial for other tenants and instance settings. [Tenant API keys](docs/tenant-admin-api.md)

BizVoIP's Porta connector is on Hosted Main with carrier provisioning paused. The authenticated reseller API lists several OpenWeb billing customers. Match the exact intended owner and confirm a compatible minute bundle before opening signup. The scoped handover preserved eight registrations, 12 configuration comparisons and eight service generations. [Carrier setup and tariff controls](docs/bizvoip-porta.md)

## Live systems and public releases

| Component | Current state | Reference |
| --- | --- | --- |
| Hosted PBX at `call.openweb.co.za` | Application, native Core and updater **1.0.37**. Admin **1.0.24**. Eight existing registrations and 27 protected configuration comparisons passed. | [Verification](docs/release-1.0.37-local-qualification.md) |
| Debian PBX server | Public **1.0.37** standalone installer for Debian 13 amd64. Signed offer **1.0.31** from 1.0.27. | [Install](docs/installing-1.0.37.md) · [Qualification](docs/release-1.0.37-qualification.md) |
| Windows PBX server | Public **1.0.35** standalone for Windows Server 2025 x64 with Desktop Experience. Software Updates offers 1.0.35 from 1.0.29. Older eligible releases follow the ordered path. | [Install](docs/installing-windows-1.0.35.md), [qualification](docs/release-windows-1.0.35-qualification.md) |
| Android Free Phone | Public **1.0.19** APK. Google Play publication is pending. | [Android setup](docs/android.md), [tenant addresses](docs/android-tenant-addresses-1.0.18.md) |
| Windows Free Phone | In development on its own branch. Separate from the working Windows server manager. | [Client plan](docs/windows-client-plan.md) |

The prior Windows 1.0.23 ordered-updater repair remains available as an additive historical asset. Each complete installer includes its own database setup, engine, application, workers and updater. Fresh installation needs no earlier PBX. Upgrades against existing data have a separately tested signed path. [Independent platform releases](docs/independent-platform-releases.md), [Windows ordered-updater repair](docs/windows-upgrade-path-repair.md).

## Production and customer data

- Before deployment, check the supported target, mount layout and free capacity for extraction, verified backups and retained rollback copies. Keep persistent state on its provisioned data volume and account for guest and host storage separately.
- Keep retired recovery systems powered off. When restoring, use a separate target and protect the live database, persistent state, certificate renewal and DNS automation.
- Keep customer calling running. Inspect state without writes where possible. Use a naturally idle window for authorized changes affecting calling. Do not close ports. SSH remains key-only. SIP Fail2Ban jails stay disabled. SSH bans affect TCP 22 and web bans affect TCP 80/443 only. Never remove a ban, relax a security baseline or rotate credentials just to make a check pass.
- Preserve extensions, distinct authentication IDs, exact password bytes, reusable QR identities, call routes, allowances, media and custom recordings. A QR can be retrieved repeatedly through its authorized workflow. Reset it only when specifically requested. Preserve live role, tenant, PBX, department and ownership boundaries. Never initialize an empty workspace or widen a key to hide a target-selection error.
- Use root-private operation directories for archives, credentials, configuration beforeimages, browser logs and diagnostic receipts. Never commit secrets, `.env`, private keys, QR payloads, private provisioning URLs, raw logs/browser data or customer backups. Keep customer archives out of Git and public test runners. Send external messages only with explicit authorization.

## Testing, migration and releases

1. **Identify the target and its role.** A hosted fix, source branch, development package, exact installer qualification and public signed release are separate outcomes. Check the currently running version and the private operation pointer when relevant. Avoid modifying unrelated production services, other tenants, provider accounts or foreign VM resources.
2. **Work on isolated systems for destructive or intrusive cases.** Never restore an archive onto the live hosted PBX for testing. Preserve exact installation state before authorized change, then compare credentials, QR, authorized scopes, recordings, routes and service generations afterward. Use normal product UI and worker paths for acceptance. Never enable imported trunks or start a carrier cutover just to test a parser.
   Run the Debian 13 qualification guest on the dedicated test host with protected storage, scoped services and isolated networking. Keep a privately signed test offer and its trust sequence in a separate disposable upgrade guest. Preserve the host OS and keep access credentials outside Git.
3. **Specify what the evidence shows.** A registered phone is not proof of ringing or two-way audio. Software calls are not physical-device, carrier or camera qualification. Package verification is not Store acceptance or 3CX parity. Keep failed runs and recovered attempts distinct. Record exact release, platform, source and supported starting state. Reuse earlier tests only for explicitly unchanged components, with a reason.
4. **Keep public release history intact.** Preserve existing tags, assets, checksums, signed feeds and ordered upgrade history. Publish each platform separately when authorized and qualified, while retaining the other platforms' exact feed assets. The existing `v1.0.27` tag remains Debian's source tag. Its Windows files were added under distinct names. Track Debian-to-Windows changes in the [catch-up ledger](docs/debian-windows-sync.md).
5. **Keep guidance honest and useful.** Update affected roadmap IDs, release notes and operator guides when evidence changes. Preserve the existing 133 goals and **21 accepted / 72 partial / 40 planned** baseline until a relevant acceptance criterion is met. Add substeps under stable IDs for newly discovered work. Keep failures and sensitive evidence outside public summaries.

## Recent evidence worth carrying forward

### Debian 1.0.33 Voice & Chat recordings

- The destination wizard saves a recording policy per incoming route. VC playback and email settings belong to the selected PBX. Links expire 168 hours after hangup and the cleanup job removes VC audio without affecting ordinary recordings. [Guide](docs/vc-recordings.md)
- Isolated FreeSWITCH checks confirmed that unanswered calls ring without recording and an answered call yields one stereo WAV and its original DID in the CDR. PostgreSQL tests cover tenant isolation, mail enqueueing, revocation and expiry. HTTP tests cover bearer links and audio seeking. Keep hosted deployment, exact standalone qualification and the signed update channel as separate outcomes.


### Debian 1.0.31

- The direct signed 1.0.27 → 1.0.31 upgrade passed in an isolated Debian 13 guest. All six services were active and 11 protected table comparisons matched. [Signed upgrade evidence](docs/release-1.0.31-local-qualification.md#signed-upgrade)

- Dashboard API token creation preselects the PBX. Both hosted API origins passed 15 authenticated feature reads and denied an unauthorized write, another PBX target and a revoked key.
- Team Admin checks plan eligibility and records billing approval. The isolated database recovery fixture preserved approved or cancelled history and cancelled unapproved requests. [1.0.31 qualification](docs/release-1.0.31-local-qualification.md)

### Hosted Debian 1.0.29, deployed 21 November

- The idle handover verified an encrypted pre-update checkpoint, preserved all 17 checked configuration tables and retained all eight registrations. The live web application, Core and updater report 1.0.29. [Hosted rollout](docs/release-1.0.29-local-qualification.md#hosted-rollout)

### Hosted Debian 1.0.28, deployed 20 November

- The frozen local package supplies eight changed web files, VERSION, Core and the updater. The verified encrypted pre-update checkpoint captured the 1.0.26 database and 331 private files, excluding media. The deployment used an idle window, completed in 11.603 seconds and retained the previous runtime and web files for recovery.
- All 14 protected configuration tables matched exactly. All eight registrations survived and FreeSWITCH, nginx, PHP-FPM, PostgreSQL, SSH and Fail2Ban retained their process generations. Trusted HTTPS and API authentication checks passed. [Hosted update](docs/release-1.0.28-local-qualification.md#hosted-deployment)
- The owner-designated test host completed an exact functional fresh install in an isolated Debian 13 guest, with normal local HTTPS administration, six running services and verified hashes for all 4,915 voices. A second guest proved the real automatic signed rollback from the controlled validation failure. Its manual retry exposed the fixed 600-second voice migration limit on slow storage and rolled back with its original services, slot and ten protected tables verified. Keep that result distinct from the hosted update and fresh install. [Test scope and release blocker](docs/release-1.0.28-local-qualification.md#signed-update-and-recovery-on-the-dedicated-test-host)

### Windows 1.0.29 signed upgrade, qualified 22 November

- The ordinary Dashboard **Update Now** action ran the signed 1.0.27 → 1.0.29 upgrade on an existing Windows Server 2025 test PBX. The test used the existing publisher key and exact released ZIP. The application and updater returned at 1.0.29 and synthetic calls had audio both ways after the upgrade. Separate native CI verifies active-call deferral. [Signed qualification](docs/release-windows-1.0.29-qualification.md#signed-upgrade-from-windows-1027)
- The public Windows feed sequence is `1795355947`. Preserve the earlier ordered steps and manual approval. The frozen Windows package source remains `3f89c926ed68dcf3a347c8a2a3db208df8a7fe15`. [Windows updates](docs/windows-server-updates.md)

### Windows 1.0.27, published 19 November

- `windows-v1.0.27` identifies source `ccccfe56ed7012455e1cf00395407389a7226daf`. The complete ZIP is **643,869,682 bytes**, SHA-256 `fd02d054ae21b06ca6be7945e515513d02f1c4989851b83e395e53a8103a88fb`. A real elevated RDP installation on clean Windows Server 2025 finished in **1,577.259 seconds**, with no older PBX or separate repair. Managed registration and default-trusted HTTPS, manager UI, admin/personal API, STUN, UDP capacity and TLS two-way software audio passed.
- Tenant and full encrypted backup, verification and restore passed. Preserve the initial tenant backup busy refusal separately from its successful normal retry. Full restore revokes API keys and clears phone readiness. Use the [documented phone certificate verification](docs/installing-windows-1.0.27.md) after full restore. The original QR payloads were returned unchanged after this step. A normal reboot after full recovery proved four auto-start services and working calls, API and QR again.
- An existing 1.0.23 test machine passed a real signed upgrade through the native manager in RDP. Keep the accepted migration, earlier separately recovered failure and reused automatic rollback evidence distinct. Both test machines observed the public signed feed.
- All twelve anonymous downloads verified. The website, README and release catalogue were updated. The [qualification](docs/release-windows-1.0.27-qualification.md) contains the exact source and test scope.

### Debian 1.0.27, published 17 November

- `debian-v1.0.27` and canonical `v1.0.27` identify source `72bb5406af4c057acb5ee4eddfd9d861d20d345f`. The complete installer is **488,884,221 bytes**, SHA-256 `fa771a66999ec2811212ed452588025c5cbe78b0502b8afd7794588c0e236198`. Clean Debian 13 install, owner/DNS/TLS, admin and personal API, software SIP/RTP, boot recovery behavior and a genuine signed 1.0.26 → 1.0.27 upgrade were qualified within the [release scope](docs/release-1.0.27-qualification.md).
- Distinguish actual last-hop tests from reused historical update and rollback evidence. This release used disposable test guests.

### Hosted work and outstanding operations

- The hosted `/api/v2` and `/api-docs` have scoped instance, tenant and personal/department workflows. The later hosted **Full tenant administration** preset operates on the selected tenant's current and future CloudPBXs, using nine existing scopes. Keep that later overlay separate from frozen Windows 1.0.27. An otherwise valid key can target an unconfigured workspace. Use the configured PBX and respect the descriptive `pbx_not_configured` response instead of widening permission. [Hosted tenant API](docs/tenant-admin-api.md).
- Switchtel2 uses the verified registrar, but observed production REGISTER attempts receive no reply. An independent Windows probe received SIP `401` from both provider addresses. The evidence does not establish the cause of the production path failure. Keep [the permanent report](https://call.openweb.co.za/reportswitchtel) and its nginx include. No external provider message has been sent in this task.
- The scoped Fanvil V62W migration preserved the phone's restored identity and credentials and demonstrated remote registration after reprovisioning. Factory-reset zero-touch discovery and real handset audio remain separate. Keep its private provisioning route and storage private. [Handset migration](docs/desk-phone-handover.md).
- The hosted full-media recovery was proved on a separate Debian system, with encrypted media and database comparison. Hosted backups use the configured nightly schedule and local retention. Remote storage and further disaster recovery qualification remain open. Never restore Main during verification. [Full-media recovery](docs/backup-recovery-2026-11-09.md).

## Reference and history

- [Roadmap and next pass](3CX.md), [carrier cutover](docs/carrier-cutover.md), [3CX V20 restore](docs/v20-restore.md), [update operation](docs/updates.md).
- [Previous working guide, frozen before this rewrite](https://github.com/embire2/openwebpbx/blob/da38c916eb4bb3cfebf9fd7c060f71c8e94a2c02/AGENTS.md). Earlier exact records also remain in [the Windows qualification archive](docs/history/agents-before-windows127-final9-direct-2026-11-19.md) and [the November 12 archive](docs/history/agents-before-access-repair-2026-11-12.md). Read history only when relevant. Dated pending statements do not supersede newer qualified results.
