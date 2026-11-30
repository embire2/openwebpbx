# Install OpenWeb PBX 1.0.31 on Debian 13

Use a clean **Debian 13 amd64** server, a root shell and a reachable public
IP address. The complete archive includes local PostgreSQL setup, the PBX
calling engine, web and API administration, system prompts and the updater.
Debian package installation and tenant registration require internet access.

## Install a new server

1. Download the [standalone archive](https://github.com/embire2/openwebpbx/releases/download/v1.0.31/openwebpbx-1.0.31-debian13-amd64.tar.gz)
   and [SHA256SUMS](https://github.com/embire2/openwebpbx/releases/download/debian-v1.0.31/SHA256SUMS) into an empty private directory.
2. Verify and extract the archive. Run the optional read-only check before
   you install.

   ```sh
   sha256sum --ignore-missing -c SHA256SUMS
   tar -xzf openwebpbx-1.0.31-debian13-amd64.tar.gz
   cd openwebpbx-1.0.31-debian13-amd64
   ./install.sh --check
   ```

   The installer installs Python 3 during setup on minimal images.

3. Run the installer as root. Use your server's public IP and the email
   address for your OpenWeb account.

   ```sh
   ./install.sh --bootstrap-registration --address YOUR_PUBLIC_IP --email admin@example.com --stun
   ```

4. Choose a local administrator password and open the registration link
   shown by the installer. Verify your OpenWeb account and select an
   available `company.openwebpbx.com` address. Complete **Create my PBX**.
5. Open **Users** to add two phones. Review your provider in **Voice & Chat**
   and follow **First Calls** before moving live numbers.

[Registration wizard](https://openwebpbx.com/wizard) · [First Calls](https://github.com/embire2/openwebpbx/blob/customization/docs/core-calling.md)

## Upgrade an existing server

Sign in as an instance administrator and open **Admin → System → Updates**.
On an eligible Debian 13 amd64 server running 1.0.27 or later, choose
**Check for updates**, then **Update Now** when 1.0.31 is offered. The updater
verifies the download, waits for idle calls and takes a recovery backup.
See the qualification before applying a new version. Keep a separate encrypted
backup of the PBX.

[Updates and recovery](https://github.com/embire2/openwebpbx/blob/customization/docs/updates.md) · [Debian 1.0.31 qualification](https://github.com/embire2/openwebpbx/blob/customization/docs/release-1.0.31-local-qualification.md)

## Team administration and prompt narration

Choose **Admin → Dashboard → Create API token** to open the key form
with your PBX preselected. Tenant administrators can use **API Keys** to
select tenant-wide permissions. Hosted providers can enable Team Admin
after an eligible plan is assigned and billing is approved.

In **Call Handling** or **Voicemail**, type caller prompts and choose a voice.
Keoma is the default. A configured ElevenLabs key is required for new text
narration. Preview the audio before assigning it.

[PBX administration API](https://openwebpbx.com/api-docs) · [Greeting setup](https://github.com/embire2/openwebpbx/blob/customization/docs/greetings.md)
