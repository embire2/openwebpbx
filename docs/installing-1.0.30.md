# Install the OpenWeb PBX 1.0.30 candidate on Debian 13

This private Debian 13 amd64 build includes the PBX application, calling
engine, local PostgreSQL setup, updater and system prompts. A clean server
can install this build directly. Use a root shell and a reachable public IP
address. Debian package installation and tenant registration require internet
access.

## Install a new server

Place the private archive and its accompanying `SHA256SUMS` in an empty
directory and verify both before extraction.

```sh
sha256sum --ignore-missing -c SHA256SUMS
tar -xzf openwebpbx-1.0.30-debian13-amd64.tar.gz
cd openwebpbx-1.0.30-debian13-amd64
./install.sh --check
./install.sh --bootstrap-registration --address YOUR_PUBLIC_IP --email admin@example.com --stun
```

The read-only check is optional. On a minimal image without Python 3, the
installer installs it during setup. Choose a local administrator password,
open the registration link the installer displays and verify your email.
Choose a `company.openwebpbx.com` address and complete **Create my PBX**.

## Narrate a prompt

Use **Type a prompt** beside a Call Handling audio field or **Type a
voicemail greeting** from Voicemail. Type what callers should hear and choose a voice.
Keoma is selected by default. Preview the recording after it is ready, then
assign or select it. Configure an ElevenLabs key for this instance to prepare
new audio. [Greetings and configuration](greetings.md)

The public update feed continues to distribute the previous signed release
while this candidate is private. [Update and recovery guide](updates.md)
