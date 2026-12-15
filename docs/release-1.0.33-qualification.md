# Debian 1.0.33 release verification

OpenWeb PBX 1.0.33 is a complete standalone installer for clean Debian 13 amd64.
Its 490,748,360-byte archive uses SHA-256 `994457048c6675fbdf4c46d71d9802e42da84911b463db6002ed0866c272dcfe` and contains 12,372
manifest-listed payload files. The source tag `debian-v1.0.33` points to
`66a3dc9ab51fbf83bdab0b7024fae9f22b12a894`.

The exact archive passed `./install.sh --check` inside an isolated, clean
Debian 13 amd64 environment. The command verified the installation contract
and payload without installing services. Anonymous downloads from GitHub
matched the uploaded checksums.
[Install guide](installing-1.0.33.md)

## Hosted verification

Hosted Main runs 1.0.33. The idle handover preserved nine active registrations
and all 27 protected configuration fingerprints. Authenticated HTTPS verified
the DID recording checkbox, VC Recordings and email settings. The maintenance
job ran, and invalid public playback links were rejected on both hosted
addresses. The owner confirmed that the hosted release works. A production
handover does not replace a fresh installation or signed upgrade test.

The isolated SIP fixture confirmed normal ringing, no recording for an
unanswered call, and one stereo recording with both audio directions on answer.
[VC Recordings](vc-recordings.md)

## Existing Debian installations

The signed Debian update channel offers 1.0.31. Before delivering 1.0.33
through that channel, the in-place upgrade needs to install the playback
endpoint's access-log protection in existing main nginx virtual hosts and
ensure the recording maintenance job has a running cron service on older
minimal installations. New installations include both. The hosted handover
applied it to the existing configuration.
