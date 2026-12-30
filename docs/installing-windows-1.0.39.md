# Install OpenWeb PBX 1.0.39 on Windows Server

**Created by Keoma Wright (OpenWeb.Software)**

**Use one complete installer on a clean Windows Server 2025 x64 machine with
Desktop Experience.** The full ZIP includes the PBX, native server manager,
call engine, database setup, web administration, system prompts, background
workers and updater. Setup installs a local PostgreSQL database for the PBX.
No older PBX, separate repair, Visual Studio, .NET SDK or system Python is
required.

## Prepare Windows

Use an administrator account, internet connectivity, a reachable public IP
and at least 30 GB free for setup and working files. Finish any pending
Windows restart. The installer prepares the required Windows features, IIS,
PHP and Microsoft Visual C++ runtime. If Windows requests a restart for
prerequisites, resume with the same installer.

## Verify and install

1. Compare the complete ZIP with the matching release checksum.

   ```powershell
   Get-FileHash .\openwebpbx-1.0.39-windows-x64.zip -Algorithm SHA256
   ```

2. Extract the entire archive to an empty folder in your Windows administrator
   profile, such as `%USERPROFILE%\PBXSetup39`. Use a folder that only Windows
   administrators and the system can modify. Keep `installation.json`,
   `release-manifest.json` and all component folders together. An optional
   package preflight uses Windows PowerShell 5.1.

   ```powershell
   powershell.exe -NoProfile -File .\Install-OpenWebPBX.ps1 -Check
   ```

3. Run **Start-OpenWebPBX.cmd**, open **Setup**, keep **Managed OpenWeb PBX
   setup** selected, and enter a local administrator email and password.
   Choose **Install OpenWeb PBX** and approve elevation.
4. Choose **Finish registration**, then follow the setup wizard to register
   the tenant address. Sign in to the PBX after trusted HTTPS is ready and
   finish **Create my PBX**. [Managed setup wizard](https://openwebpbx.com/wizard)

The ordinary command-line installer supports the same managed setup from an
administrator PowerShell window and prompts for the local password.

```powershell
.\Install-OpenWebPBX.ps1 -BootstrapRegistration -AdminEmail 'admin@example.com'
```

## Configure calling and updates

Add people in **Users**, connect their phones, and add a provider and numbers
in **Voice & Chat**. Use **First Calls** to verify calling and record any
blocker. Restore Report covers the inspected 3CX V20 Update 9 and Update 10
backup builds. Keep imported trunks disabled until their settings are
confirmed. [Calling guide](core-calling.md) · [3CX restore](v20-restore.md)

## After setup

- **Admin → Users → select an extension → Call Log** shows caller ID, direction, outcome, whether a call connected and talk time. A PBX voicemail greeting has zero talk time. A connection to an external answering service can still look answered.
- **Voice & Chat → DID Numbers** supports scheduled internal and external destinations. Review the PBX time zone and keep a default destination outside those hours.
- **Record All Calls** overrides user recording for that destination. **VC Recordings** lists its audio for seven days. Configure global outgoing mail before enabling emailed playback. Anyone with the emailed link can play the recording until it expires. Only enable recording with appropriate authorization.
- The Windows mail task checks for expired recordings every minute, even before SMTP setup. Short-lived audio stays outside the website and backup media folders in `%ProgramData%\OpenWebPBX\voice-chat`.
- Use **API Keys** and **API Documentation** for the installed tenant API. Keep the dedicated minibar connector key separate from normal administration. **Phone Health** includes the system checks.
- The installed prompts are bundled. Generating new speech requires a configured ElevenLabs account. Hosted checkout and carrier inventory are managed on the hosted platform.

## Check a SIP trunk

Open **Admin → Voice & Chat** and edit the saved trunk. Use the [live trunk diagnostics](trunk-diagnostics.md) to review registration status and recent errors for that trunk. Check the time of the last response before changing provider settings. After registration succeeds, confirm incoming and outgoing calls separately and check two-way audio on each.

## Add a user

Open **Admin → Users → Add User**. Enter a name, leave the extension blank for automatic assignment or enter a free number. Select a department if needed. Only select a welcome email if the user should receive their private setup file and reusable QR code.

The **Incoming DID** step offers verified incoming numbers on the PBX that owns [Porta Primary](porta-primary.md). Choose a verified 087 number, take the next one or continue without a DID. On other PBXs, create the user without a DID and configure your own provider under **Voice & Chat**. Outgoing calls follow the existing outbound rules.

Choose a ring time and voicemail settings. Email notifications and attachments require the user’s email address. **Attach and delete voicemail** removes the local copy. Review the choices and create the user. Follow the **OpenWebPBX provisioning** instructions to connect Free Phone or view desk phone details. Test inbound and outbound calls separately.

## Connect an application

With API 2.8.0, open `/api-docs` on your PBX or a configured tenant domain. The page includes the API address, a changelog, the [User Setup Wizard](tenant-admin-api.md#user-setup-wizard), monthly calling limits, Call Log and a downloadable OpenAPI document. [API guide](tenant-admin-api.md#calling-minutes-and-call-log)

## Choose a user's calling minutes

For Voice 500, enter **500** in **Shared calling minutes per month** in the User Setup Wizard. To change an existing user, open **Admin → Users → Calling Minutes**, choose **One shared allowance** and enter 500. Both national and international calls use the same monthly balance. A positive allowance requires an email for threshold alerts.

When using the API, send `{"combined_minutes":500}` to `POST /api/v2/pbx/{domain_uuid}/extension-minutes/{number}`. The wizard also accepts `combined_minutes`. Use a PBX-scoped key with `pbx:read` and `pbx:write`. Grant `credentials:read` only to trusted provisioning clients that need private phone setup. See [Calling Minutes](user-calling-minutes.md).

To continue using separate limits, choose **Separate national and international limits**. Leave either category on **Default - Unlimited** or choose **Set minutes**. Enter a whole number and save. Enter an email address on **General** for users with a positive allowance. Zero blocks outside calls in that category.

The shared allowance or separate balances reset at midnight on the first of each month in the PBX time zone. Numbers beginning with +27 or 0027 use national minutes. Other + or 00 numbers use international minutes. All other outside numbers use national minutes. Internal calls and configured emergency calls remain available.

Confirm the instance's outgoing mail settings. The PBX emails the user at 80%, 95% and 100% of each allowance. [Calling minutes and limits](user-calling-minutes.md)

## Update an existing PBX

Keep your encrypted backup and its password separately. Sign in as an instance administrator. Choose **Admin → System → Updates → Update Now** when the verified download is ready and confirm installation.

Windows 1.0.29 can install [signed 1.0.35](https://github.com/embire2/openwebpbx/releases/tag/windows-update-v1.0.35) in one step. On 1.0.27, follow the 1.0.29 step first. The updater waits for active calls to finish, keeps a recovery snapshot and checks service health. Choosing **Later** dismisses the prompt. On 1.0.29 or 1.0.35, apply the [Windows updater repair](windows-updater-repair-1.0.35.md) for disk space checks, visible request feedback and optional scheduled restarts. The 1.0.39 installer includes those fixes.

Use the clean ZIP at the top of this guide for a new server. The update worker requests its own [in-place package](release-windows-1.0.35-qualification.md#signed-update-and-recovery) to migrate existing settings. [Earlier versions](windows-upgrade-path-repair.md) · [Windows updates](windows-server-updates.md) · [Recovery](windows-backups.md)
