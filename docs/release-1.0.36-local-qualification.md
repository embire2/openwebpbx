# Debian 1.0.36 installer and hosted calling minutes

[User guide](user-calling-minutes.md) · [Debian setup](installing-1.0.36.md) · [Administration API](reseller-api-v2.md#calling-minutes)

## Hosted speech update on 24 December

Hosted Main and the local Debian source use the [Eleven v4 narration path](greetings.md). The built-in Keoma voice accepts a key with speech access when the provider explicitly denies voice metadata permission. Custom ID checks still require the expected name. Managed IVR, ring group, recording and voicemail editors keep typed messages on the shared worker.

All nine catalog voices returned 16 kHz PCM from the provider. An isolated worker with the deployed server assembly generated and indexed a synthetic voicemail. The controlled suites passed 55 PostgreSQL and PHP checks, 52 Lua recording checks, 107 greeting worker checks and 65 callback checks. The server release dependencies matched the existing installation. The two test programs used cached Microsoft.Extensions.Hosting and Logging.EventLog 10.0.12 packages.

Only the application service restarted. Eight registrations, eight independent service processes and all 27 protected table comparisons were preserved during activation. A separate retry of one failed text voicemail produced an unassigned, playable-format mono WAV. No mailbox assignment or previously recorded audio changed. This is a hosted update. The existing installers, Windows deployment and release channels are unchanged.

## Hosted API 2.6.0 on 23 December

The [087 integration](porta-primary.md) is deployed on Hosted Main and in the local Debian source. The existing 2.5.0 installer is unchanged. Both hosted passes preserved eight running services, eight registrations and 27 configuration comparisons. HTTPS reads confirmed the scoped reserve endpoint, calling minutes and the references on three origins. The operator separately verified ten individual zero-fee offers without placing orders. After operator approval, [live activation](porta-primary.md#live-activation-on-23-december-2026) confirmed all ten zero-fee 087 aliases. A live inbound test to a new customer number and refill after assignment remain open.

The isolated commerce checks passed with legacy inventory (70), an adopted registration (140) and a newly created registration (142). The native XML suite passed 34 checks, Porta tests passed 60, the local tenant reference passed 448 and the public contract passed 406. Chromium confirmed preferred-number submission against synthetic services. Repeat clean installation qualification on a newly built archive before publication.

## API 2.5.0 revision on 22 December

[Calling minutes and extension reports](tenant-admin-api.md#calling-minutes-and-call-log) are live on Hosted Main. The API has its own version. Core and the updater remain at 1.0.36.

- The hosted rollout preserved all seven registrations, the process generations of eight services and 27 protected configuration comparisons. The final check verified 612 deployed file hashes. A PBX-scoped key read balances and call outcomes over HTTPS. Both responses matched their schemas. Anonymous requests received HTTP 401. No live limits were changed.
- Main initially issued a public documentation session cookie. After restricting the session exemption to the public reference and its assets, the main site and both tenant aliases returned the same 182-operation contract with no new cookie. Each API Keys page still displayed login. Desktop and mobile checks passed after the browser test waited for the selected response panel to open. The public reference covers 304 operations across all roles.
- The first isolated run reused an extension variable for a results page. The corrected fixture passed 98 minute and API checks. The FreeSWITCH loopback test verified cutoff and refusal. Separately, 61 tenant-domain controls, 18 installer tests, 443 tenant-reference checks and 401 public contract checks passed. An isolated HTTPS test exercised both Debian nginx templates with a fixture configuration.
- Revised private standalone build from `c5a9f7fad841b0edd409731ee314c4936de835f7`, 490,883,427 bytes, SHA-256 `7e9d80cb9c12df5503c016a730a51021eb3373951eb70332798b85de4a506585`. All 12,414 payload hashes passed. The 23 changed or added files cover documentation, API, public routing and installer configuration. The original engine, native services and voice data are unchanged. This exact revision has not undergone a new clean OS installation. It remains private.

## Original 21 December scope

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
