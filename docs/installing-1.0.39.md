# Install OpenWeb PBX 1.0.39 on Debian 13

**Created by Keoma Wright (OpenWeb.Software)**

The complete installer includes OpenWeb PBX and updater 1.0.39, Admin 1.0.24 and API 2.8.0. No earlier PBX installation is required.

Use a clean Debian 13 amd64 server, a root shell and a reachable public IP address.
The complete archive includes local PostgreSQL setup, FreeSWITCH, the PBX web
console and API, prompts, background services and Software Updates. Debian
package installation and managed PBX registration require internet access.

## Verify the installer

Place the [installer](https://github.com/embire2/openwebpbx/releases/download/debian-v1.0.39/openwebpbx-1.0.39-debian13-amd64.tar.gz) and its [matching checksum](https://github.com/embire2/openwebpbx/releases/download/debian-v1.0.39/openwebpbx-1.0.39-debian13-amd64.tar.gz.sha256) in an empty private directory. Verify the checksum before extracting. The optional preflight needs Python 3. The installer sets up Python if needed.

```sh
sha256sum --check openwebpbx-1.0.39-debian13-amd64.tar.gz.sha256
```

After the check succeeds, extract the archive and run the preflight.

```sh
tar -xzf openwebpbx-1.0.39-debian13-amd64.tar.gz
cd openwebpbx-1.0.39-debian13-amd64
./install.sh --check
```

Run setup on the clean server. Use its public IP address and the email address
for your OpenWeb account.

```sh
./install.sh --bootstrap-registration --address YOUR_PUBLIC_IP --email admin@example.com --stun
```

Choose a local administrator password and open the registration link shown
by setup. Verify the account, choose a PBX subdomain and complete registration.
Open **Users** to add phones, then use **Voice & Chat → First Calls** to check
incoming and outgoing calls.

The standalone setup is for clean servers. Existing installations use
**Admin → System → Updates** for compatible signed releases.
The signed Debian channel currently offers 1.0.31 from 1.0.27. Keep the existing PBX and its recovery copy until a qualified upgrade is available. [Software Updates and recovery](updates.md)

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

## Review a call

Open **Admin → Users**, choose a saved extension and select **Call Log**. The log uses the PBX time zone and lists 100 completed calls per page. Choose **Older** or **Newer** to browse and **Latest calls** to refresh. Incoming rows show the caller number received by the PBX. Outgoing rows show the originating extension and the dialled number. Restored rows can show only the identity retained by the source system.

**Answered** means the switch connected a call leg or the imported history recorded an answer. It cannot establish who spoke or distinguish a remote carrier's answering service from a person. PBX voicemail is separate and contributes zero talk time. New records use bridge time and subtract recorded hold time. Older connected records can only use the timing the system kept. **Unknown** indicates insufficient evidence. Staff need existing personal or department reporting access to the extension as well as access to its editor.

## Plan the next incoming call

Open **Admin → Voice & Chat → DID Numbers → Schedule routes**. Plan up to 20 [dated destinations](did-scheduled-destinations.md) in the displayed PBX time zone. Review the ranges and save. Use **Call Routing** to preview the first destination for a date and time. Select **Record All Calls** only where authorized. **VC Recordings** manages playback and email delivery. The recording and shared playback link expire after seven days.

[Hosted API reference](https://call.openweb.co.za/api-docs#user-wizard)
