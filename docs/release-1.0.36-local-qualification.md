# Debian 1.0.36 installer and hosted calling minutes

[User guide](user-calling-minutes.md) · [Debian setup](installing-1.0.36.md) · [Administration API](reseller-api-v2.md#calling-minutes)

## Scope

On 21 December 2026, Hosted Main received the 1.0.36 web application, native Core, updater and API 2.4.0. The Debian 13 amd64 installer is a private full build. The public Debian installer remains 1.0.35. The public signed Debian channel remains 1.0.31. Windows 1.0.35 contains its own previously qualified feature set.

| Item | Value |
| --- | --- |
| Package source | `f7849b459796dcbbcd9a8147db7e8dfe942c1975` |
| Archive | `openwebpbx-1.0.36-debian13-amd64.tar.gz` |
| Size | 490,891,208 bytes |
| SHA-256 | `4e4db086f928c7cd038ddbdc7e9395ede081363d6f60b51b316cece7fb652514` |
| Archive inventory | 12,413 verified payload files, including the versioned voice overlay |

## Hosted rollout

A PostgreSQL checkpoint was encrypted. Its catalogue, decryption and exact content hash were verified before the change. The handover saved the prior web files and service runtime, took the update lock and checked for idle calls, routing jobs, mail and other updates.

The 26.1-second handover installed 44 application, support, website and switch files. It activated Core and the updater, restarted the global mail dispatcher and preserved the existing hosted DID wizard. FreeSWITCH, nginx, PHP-FPM, PostgreSQL and cron retained their process generations. All four previous registrations remained present and 27 protected table comparisons matched. All 31 existing users retained unlimited national and international calling.

A second check verified 609 application and runtime files, all eight service units and the same protected tables. An ordinary HTTPS administrator sign-in verified the two selectors, empty and invalid entries, positive-limit email requirement, zero, switching back to unlimited, new users, staff-owner navigation, mobile-width controls and the Call Log. No live user settings were saved. The public and tenant API references returned version 2.4.0. The documented PBX API rejected an unauthenticated request.

## Calling and isolation checks

- The three calling policy regression scripts passed 39 provider checks, 241 policy decisions and 245 simulated routes. The anchored-media controls passed. These checks ran locally against the private source.
- The PostgreSQL suite passed 88 allowance, API, access, race, time zone, notification and usage checks, along with 33 user-save controls and 30 extension-setting checks. A separate FreeSWITCH process applied the answered provider timer, refused redial before a second provider request and enforced the shorter hosted limit.
- A loopback-only switch registered software SIP endpoints and exercised the actual routing scripts from both the packaged source and the hosted installation. Internal and incoming calls rang with decoded audio in both directions. A busy route used no time. A simulated 503 triggered one backup provider attempt. Caller hold, hold audio and two-way media after resume passed.
- The test verified both South African prefixes and both international forms on actual provider legs. Exhausted callers could still use internal and isolated simulated emergency routes. A separate unlimited user kept calling. The extended fixture also verified that a forwarded call used the forwarding extension's balance and stopped at exhaustion.

## Timed calls and email thresholds

One simulated subscriber made two simultaneous calls through FreeSWITCH with one national minute and one international minute. Each provider leg carried audio in both directions. The PBX refused a third call using either occupied allowance. The test used real elapsed time and the answer time recorded for each call.

The mail dispatcher queued the 80% and 95% messages while each call was still connected. The server ended both calls at about a minute, charged exactly 60 seconds to each allowance and queued both 100% messages. A further dispatch produced zero messages. Neither redial reached the provider. The checks passed with a phone that sent audio during ringing and with a phone that waited for the answer.

The first test assumed simultaneous answers and received three messages in one batch when the first call had already reached 95%. The corrected test uses each provider's own answer time. The early audio fixture also waits for both answer records and excludes ringback samples from its conversation test. A separate routing run sampled an initial packet burst too early. The repeat required a full second of sustained audio in both directions before evaluating the original packet rate and decoded tones.

## Clean Debian 13 installation

The owner-designated test host booted an isolated Debian 13 amd64 guest with an empty application state, a local package cache and loopback networking. The exact archive passed its checksum and preflight before setup. Installation took 1,205 seconds. The installer created a local PBX database and the six core services started. The native service, web application and selected updater reported 1.0.36 at the ordinary managed-registration gate.

The generated administrator signed in using the locally trusted test certificate. Software Updates displayed 1.0.36 and the instance controls. All 49 selected application and service hashes, 4,915 installed voice hashes and the versioned voice marker matched. The minute tables and live balance view, call history, recordings, hotel, payment, team and greeting schemas were present.

## Mail delivery in the installed guest

The installed global mail service delivered one 80%, 95% and 100% email for each category through a loopback SMTP receiver. The fixture used a synthetic account with a one-minute limit in each category and advanced its answered timestamps. It replayed each hangup. The six messages had the expected subjects, recipient, sender, reply address and extension. A dispatcher restart and repeat check left six unique queue IDs and six sent rows. The guest then powered off successfully.

The first run recorded six sent rows, but the test's 20-second database query timed out before it verified the messages. The retry cleared only the synthetic account and its records. It increased the test timeouts and repeated both categories successfully on the same installation. The archive, application and mail service stayed unchanged.

## Database recovery

The recovery test encrypted and verified two PostgreSQL archives, each restored into its own empty database. The legacy fixture used a 1.0.35-style user without allowances. Schema migration left it unlimited and created no usage. A 1.0.36 fixture used both allowances and queued six emails. After the fixture marked them sent, recovery preserved the exact configuration, balances, six queue IDs and mail records. Both categories refused a new call and a worker check queued zero repeat messages. This test exercises the database part of recovery with synthetic data and omits media and service replacement.

The first test launcher stopped before accessing any database because a shared sysfs mount showed host interfaces. The fixture now checks interfaces visible to its own network namespace and verifies the temporary PostgreSQL data directory before creating its test databases.

## Multiple tenants and simultaneous alerts

In each of three fresh runs, two PBXs shared 40 extension numbers across 80 users. Two call completion processes and three dispatchers handled 160 exhausted allowances. The global queue contained exactly 480 distinct messages in each run. Every domain, recipient, subject, threshold and category matched. Another mail pass returned zero. This test checks database queueing only. The installed SMTP worker test above measured delivery to a local receiver.

## Remaining scope

The lab used synthetic phone accounts, audio tones and local certificates. External SMTP delivery, real carrier charging, physical phones, public tenant activation, the signed Debian in-place update and Windows installation of the allowances have separate acceptance checks.
