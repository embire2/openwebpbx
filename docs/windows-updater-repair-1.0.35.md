# Repair Windows updates on OpenWeb PBX 1.0.29 and 1.0.35

**Created by Keoma Wright (OpenWeb.Software)**

Use this component repair on Windows Server 2025 x64 with Desktop Experience if the version stays the same after approving PowerShell, or to schedule future installations. The original Windows manager can clear the result of a request while the service still reports a ready download. The original service downloads automatically but waits for manual installation approval.

[Download the repair ZIP](https://github.com/embire2/openwebpbx/releases/download/windows-updater-repair-v1.0.35-3/openwebpbx-windows-updater-repair-1.0.35-3.zip) · [Checksums](https://github.com/embire2/openwebpbx/releases/download/windows-updater-repair-v1.0.35-3/SHA256SUMS) · [Windows release history](https://github.com/embire2/openwebpbx/blob/customization/docs/windows-server-updates.md)

## Before starting

1. Open **Admin → System → Updates**. Review the installed version, service status and recent requests. Let an active update or recovery finish. If the update already completed, follow the steps for the installed version.
2. Keep a current encrypted backup and all existing recovery points. Confirm that the PBX is idle and that the Windows updater service is running. Wait for pending and running updater requests to finish. Close the Windows PBX manager in all sessions. Replacing the updater components requires at least 128 MiB of free space. The full upgrade needs considerably more.
3. Check storage on C. For an upgrade from 1.0.29, allow space for the download, two expanded copies of the release, a full copy of the PBX data and a database backup. The repaired worker checks free space before downloading, before extraction and again when installation is about to start. It requires at least 10 GiB free after the download. For larger installations it estimates the space for three expanded release copies, current application files, media, the database and 2 GiB of additional space. Software Updates reports the required capacity if it refuses to proceed.
4. Download the ZIP from the link above into a folder controlled by your Windows administrator. Open **Windows PowerShell** as administrator and change to that folder.

### If the disk is already full

If the server still says **Saving a backup and installing the verified update**, allow the current operation to finish. A full drive can prevent the worker from recording newer status. Expand the volume before trying another update. Preserve the private installation journal, backups, and signed downloads. Do not kill a copy process, force a restart, or run the repair during an active upgrade. After space is available, verify the services, recovery status and installed version before continuing.

## Apply the repair

Run the following in 64-bit Windows PowerShell. Use a new extraction folder for each copy of the package.

```powershell
$zip = '.\openwebpbx-windows-updater-repair-1.0.35-3.zip'
$expected = '61fa4e327d94f069fe4f27799565891807169ff11ca8ea415f2bfb4dee07373c'
if ((Get-FileHash -Algorithm SHA256 -LiteralPath $zip).Hash -ne $expected) {
    throw 'The repair download does not match. Stop and download it again.'
}
$folder = Join-Path $PWD ('pbx-repair-' + [guid]::NewGuid().ToString('N'))
Expand-Archive -LiteralPath $zip -DestinationPath $folder
powershell.exe -NoProfile -Mta -ExecutionPolicy Bypass -File (Join-Path $folder 'Repair-WindowsUpdates.ps1')
if ($LASTEXITCODE) { throw 'Review the repair message before retrying.' }
```

The command checks the signed inventory, the installed version, the service owner and the original file hashes. It verifies the permissions of all nine files it manages. It keeps previous files in a private directory under the PBX update state, adds the consent field with a default of false and restarts only the independent updater. The displayed application version stays the same during this step. Check that the server clock is correct. The signed inventory expires on 28 December 2027 at 13:18 UTC.

- **On 1.0.29**, reopen the manager. Once the release is ready, choose **Update now** once and approve Windows elevation. You can also use **Admin → System → Updates → Update Now** with your instance administrator account. Keep the server running while it verifies the signed release, waits for calls, takes a backup and installs 1.0.35.
- **After the upgrade**, verify 1.0.35 in the web console. Wait for the update to finish and close the Windows manager. **Apply this repair again on 1.0.35.** The original signed upgrade installs its original manager, helper and service.
- **Already on 1.0.35**, apply the repair once. The server is current. No additional PBX application upgrade is required.
- **On other versions**, follow the [ordered Windows upgrade instructions](https://github.com/embire2/openwebpbx/blob/customization/docs/windows-server-updates.md) until the server reaches a supported version.

## Schedule future updates

As an instance administrator, open **Admin → System → Updates**, choose **Install automatically**, select the daily start time in UTC and a window of one to six hours, then check the box authorizing automatic installation and restarts for all tenants. Save the server settings. For example, 00:00 UTC is 02:00 in South Africa.

An automatic policy saved before the consent option existed cannot authorize Windows restarts by itself. A choice made with the repaired controls can survive the upgrade. Review the schedule after reapplying the repair on 1.0.35. Choosing **Download automatically** and saving clears the new approval. **Later** dismisses the prompt and leaves any existing schedule or manual request in effect. Manual installation can run outside the window. Both paths wait for active calls to finish.

## If the version stays the same

Review **Recent requests** in Software Updates. The manager now shows whether a request was queued, cancelled, blocked by recovery or refused because the service or database is unavailable. Windows elevation permits the manager to submit the request. Watch for the queue confirmation and allow time for verification and backup. Verify completion by checking the installed version after the services restart.

If the command reports an unverifiable process chain, wait until the updater is idle and open a fresh administrator PowerShell window directly from the Start menu. If the check still refuses, stop and investigate. Keep the process check enabled.

When the page indicates recovery is needed, preserve the logs and backups under the private update directory. Resolve the reported recovery condition before requesting another installation. Keep custom files intact if verification stops on a local change. Never delete an update journal, an updater slot or a recovery backup to force installation.

The repair updates selected components in place. The application version stays unchanged. The ZIP carries an RSA/SHA-256 signed inventory using the existing OpenWeb release authority. The launcher itself has no Authenticode signature. Verify the complete ZIP checksum before running any command from it.

## Verification

[Both clean Windows Server 2025 installations](https://github.com/embire2/openwebpbx/actions/runs/52303363547) used the original public archives and synthetic data. On each version the administrator applied repair 1.0.35-3 twice. The nine installed hashes and permissions matched, the web administrator could sign in, and automatic installation required consent. The repair preserved all four worker schedules, six protected table comparisons, five installation settings, test media and the running PBX processes. The 1.0.29 service found 1.0.35 ready and the 1.0.35 service reported that it was up to date.

The [manual upgrade](https://github.com/embire2/openwebpbx/actions/runs/52303358092) ran with the Windows manager open. The elevated helper submitted a request, the installed service completed the signed upgrade to 1.0.35 and the new worker started. The test reapplied the repair on 1.0.35 twice, verified the sealed backup and signed in to Software Updates. All four services ran and all six protected table comparisons matched.

The [scheduled upgrade](https://github.com/embire2/openwebpbx/actions/runs/52307664845) first refused an automatic schedule without consent. The administrator then approved an active UTC window. The installed service upgraded 1.0.29 to 1.0.35 without a manual install command. All six protected table comparisons, test media and installation settings matched. The approved policy and sealed backup remained intact after reapplying the repair.

An earlier scheduled run completed installation but reported two differences against the initial database. The repeat measured the first sign-in separately on unmodified 1.0.29. It changed user and group records before the repair. Repeated sign-in, refusal, approval and the upgrade caused no further differences in those comparisons.

[Worker and manager checks](https://github.com/embire2/openwebpbx/actions/runs/52296901644) covered request feedback, deferral and retry. The storage checks simulated low space before download, extraction and installation. The [file permissions test](https://github.com/embire2/openwebpbx/actions/runs/52304303189) reproduced a loss of read access in the earlier previews and verified preservation through replacement, repeat runs and rollback. **Do not install previews 1.0.35-1 or 1.0.35-2.** Those test packages were withdrawn. Earlier attempts that stopped on an unverified process chain left the safeguard in place.

These tests used local certificates and synthetic accounts. The elevated command tests begin after Windows grants administrator access. They do not cover interacting with the Windows consent dialog, physical phones, carrier calls or recovery on a server whose disk is already full.
