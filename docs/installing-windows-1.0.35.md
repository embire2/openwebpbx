# Install OpenWeb PBX 1.0.35 on Windows Server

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
   Get-FileHash .\openwebpbx-1.0.35-windows-x64.zip -Algorithm SHA256
   ```

2. Extract the entire archive to an empty folder in your Windows administrator
   profile, such as `%USERPROFILE%\PBXSetup35`. Use a folder that only Windows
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

## Update an existing PBX

Keep your encrypted backup and its password separately. Sign in as an instance administrator. Choose **Admin → System → Updates → Update Now** when the verified download is ready and confirm installation.

Windows 1.0.29 can install [signed 1.0.35](https://github.com/embire2/openwebpbx/releases/tag/windows-update-v1.0.35) in one step. On 1.0.27, follow the 1.0.29 step first. The updater waits for active calls to finish, keeps a recovery snapshot and checks service health. Choosing **Later** dismisses the prompt. Apply the [Windows updater repair](windows-updater-repair-1.0.35.md) for disk space checks, visible request feedback and optional scheduled restarts.

Use the clean ZIP at the top of this guide for a new server. The update worker requests its own [in-place package](release-windows-1.0.35-qualification.md#signed-update-and-recovery) to migrate existing settings. [Earlier versions](windows-upgrade-path-repair.md) · [Windows updates](windows-server-updates.md) · [Recovery](windows-backups.md)
