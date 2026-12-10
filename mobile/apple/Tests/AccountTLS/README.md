# Synthetic OpenWeb account for the iPhone simulator

Use this fixture on a disposable Mac runner. It binds to IPv4 loopback and generates a fresh root certificate and server certificate valid for one day. The fake account can sign in, open Contacts and Recents, and read or delete seeded voicemail. Repeated enrollment creates separate device records in fixture memory.

## Start the fixture

```sh
fixture="$PWD/mobile/apple/Tests/AccountTLS/fixture.py"
fixture_state="$(mktemp -d)"
python3 "$fixture" --state-dir "$fixture_state" prepare
python3 "$fixture" --state-dir "$fixture_state" start
python3 "$fixture" --state-dir "$fixture_state" verify
```

The HTTPS listener defaults to port 443, which matches the app's fixed URL. If the runner restricts that port, use `sudo -n python3 "$fixture" --state-dir "$fixture_state" start`. Keep the rest of the commands under the runner user.

On the disposable runner, temporarily map all the names printed by `python3 "$fixture" hosts` to loopback. The iPhone simulator shares its Mac's network. Verify the mappings with `python3 "$fixture" dns-check`. Use the fixture's root certificate in the disposable simulator's Keychain after it boots.

```sh
xcrun simctl keychain "$simulator" add-root-cert "$fixture_state/ca.pem"
```

The synthetic extension is `4720` and the app password is `FixturePassword4720`. The state directory also contains `openweb-fixture.openwebpbx` for setup-file tests. The app's trusted HTTPS request to `/__openwebpbx_fixture_health` must return `OpenWebPBX simulator fixture` before entering the synthetic credentials.

After testing, stop the fixture, remove its temporary DNS mappings, and delete the disposable simulator to remove its temporary trust certificate.

```sh
python3 "$fixture" --state-dir "$fixture_state" stop
```

The fixture qualifies HTTPS setup and account workflows against seeded data. SIP registration, media and real-device call delivery need separate coverage.
