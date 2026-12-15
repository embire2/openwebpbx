# Install OpenWeb PBX 1.0.33 on Debian 13

Use a clean Debian 13 amd64 server, a root shell and a reachable public IP address.
The complete archive includes local PostgreSQL setup, FreeSWITCH, the PBX web
console and API, prompts, background services and Software Updates. Debian
package installation and managed PBX registration require internet access.

## Verify the download

Place the supplied archive and `SHA256SUMS` in an empty private directory.

```sh
sha256sum --ignore-missing -c SHA256SUMS
tar -xzf openwebpbx-1.0.33-debian13-amd64.tar.gz
cd openwebpbx-1.0.33-debian13-amd64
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
[Software Updates and recovery](updates.md)

## Record incoming calls

In **Voice & Chat** select a trunk, edit an incoming destination and enable
**Record All Calls**. Open **VC Recordings** to listen and configure email.
[VC Recordings guide](vc-recordings.md)
