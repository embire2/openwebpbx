# Install OpenWeb PBX 1.0.32 on Debian 13

Use a clean Debian 13 amd64 server, a root shell and a reachable public IP address.
The complete archive includes local PostgreSQL setup, FreeSWITCH, the PBX web
console and API, prompts, background services and Software Updates. Debian
package installation and managed PBX registration require internet access.

## Check the private bundle

Place the supplied archive and `SHA256SUMS` in an empty private directory.

```sh
sha256sum -c SHA256SUMS
tar -xzf openwebpbx-1.0.32-debian13-amd64.tar.gz
cd openwebpbx-1.0.32-debian13-amd64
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

## Set up the new workflows

- Open **Admin → Hotel Services** to manage rooms and grant Receptionist or
  Housekeeping access to specific departments. Review the visible room and stay
  before making a change. [Hotel Services](callbacks-and-hotels.md)
- Open the hotel phone settings to choose the room wake-up and staff housekeeping
  feature codes. Enable the codes only where operators have reviewed the room
  extensions and staff permissions.
- Open the minibar page to configure items and link the active stay to the
  hotel system. Connect it with a PBX-scoped minibar key and use the event ID
  when posting. [Minibar and its PMS connector](hotel-minibar.md)
- Open **Admin → Phone Health → System checks** to inspect the PBX and
  download a health summary. [System health](phone-health.md#system-checks-on-debian)
