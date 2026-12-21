# Monthly calling minutes

In **Admin → Users**, select a user or create one. Open **Calling Minutes**.

1. Choose **Default - Unlimited** or **Set minutes** for each category.
2. Enter whole minutes. Zero blocks that category. The largest accepted value is 999,999.
3. For any positive limit, enter the user’s email on **General**. Save the user.
4. Reopen **Calling Minutes** to see used and remaining minutes and seconds. The page also indicates an active call.

Both categories default to unlimited on existing and new users. The PBX's normal call permissions, emergency routes, carrier rules, hosted allowances and spending restrictions still apply.

| Dialled number | Allowance |
| --- | --- |
| Local numbers, bare country codes, `+27…` or `0027…` | National All Network Calling Minutes |
| Any other `+…` or `00…` prefix | International Calling Minutes |
| Internal calls and calls to configured emergency numbers | Neither |

## How time is counted

Classification uses the dialled number after resolving a speed dial and before the provider changes its format. Each limited category allows one active or ringing outside call per user. A pending attempt reserves the available balance. Unanswered attempts release the reservation without using time. A separate category or user can still make calls subject to the PBX plan.

The meter starts when the carrier answers. Connected time includes hold time and rounds up to the next whole second at hangup. The shorter of the user limit and the provider allowance determines the timer on the carrier connection. After exhaustion, later calls in that category are refused before dialling. An account or timer error blocks a metered call.

Minutes renew at midnight on the first of the month in the PBX time zone. The answer month owns the entire call. If ringing spans midnight, the PBX checks the new month's available balance before connecting. A call already connected at midnight continues against its original balance. A change applies to new attempts and keeps previously charged usage for that month. Unlimited calls do not accrue metered seconds.

External forwarding and **Ring My Mobile** belong to the forwarding extension. Queue callbacks and external greeting calls use the selected agent or calling extension. An outside caller ID alone cannot select another user's allowance. Unowned inbound DID routing has no individual allowance. **Call Me Back** accounts retain their separate service limits.

If a native hangup event is lost, the next attempt checks the local engine before releasing a stale reservation. When an answered leg has disappeared, the time of discovery bounds the debit, up to the reserved seconds. An unanswered setup attempt gets up to three minutes to create its provider leg.

## Alert delivery

The global outgoing mail service checks active calls and queues a separate 80%, 95% and 100% email for each limited category each month. A short call can cross multiple thresholds. Each threshold produces at most one queue entry per PBX, extension identity, category and month. Alerts can arrive together in the next mail cycle. A failed queue transaction can be retried. The SMTP relay handles onward delivery. Check **Outgoing Mail** and the mail queue if messages are delayed.

Account identity and tenant availability are checked before enqueueing a message. A replacement user who inherits an extension number gets a separate balance and cannot receive an old user's pending alerts.

## Administration API

Use [the scoped PBX endpoint](reseller-api-v2.md#calling-minutes) to read balances and change one or both limits without affecting the rest of the user profile.

## Installation and recovery

The shared fresh-install and upgrade bootstrap applies `app/pbx_setup/resources/user-minutes.sql`. Full database recovery reinstalls the schema for older backups. Monthly usage and notification receipts are instance accounting records. Tenant configuration restores keep their current usage for the original extension identity.

For an in-place handover, install the SQL migration first. Update the PHP classes, administrator pages, provider-leg scripts in both the application and the FreeSWITCH scripts directory, and the current platform’s global email worker. On Debian, restart `email_queue.service` after installing its class. The Windows mail task opens its dispatcher for each run. Use a quiet calling window and verify the updated worker before enabling finite limits. Existing users have no caps until configured.

## Verification

Run `bash tests/pbx_user_minutes_lab.sh` as root in a disposable Debian 13 environment with the PBX's PHP, Lua, FreeSWITCH, PostgreSQL client and server, Python 3, iproute2 and util-linux. The host must permit creating a network namespace. The fixture creates a private loopback-only network and a new database cluster. No mail is delivered externally.

The local checks cover admin creation and editing, scoped API keys, reservation races, denied cross-tenant access, Johannesburg month boundaries, threshold and email queue idempotency, and legacy call routing. A separate FreeSWITCH process dials a loopback SIP peer and verifies the actual provider-leg cutoff, final debit, refusal before another INVITE, and interaction with the independent hosted cap. Real carriers, external inbox delivery and Windows-native calling require separate qualification.

Run `bash tests/pbx_user_minutes_lab.sh --media` on a disposable build host to test full routing, SIP responses, media in both directions, hold, provider failover and the owner of a forwarded call. This starts an isolated switch and database and requires a build host without an active installation registration gate. Leave any installed gate intact. Every SIP peer, including the simulated emergency route, is bound to the private loopback network. The test has no external carrier.

Run `bash tests/pbx_user_minutes_lab.sh --clock` to check two one-minute calls at the same time from one user. Use `--clock-early` to repeat with a caller that sends audio during ringing. The two tests check delivery to the global mail queue, the call cutoff and refused redial using real elapsed time. Each run uses the same isolation as the media test.

Run `bash tests/pbx_user_minutes_lab.sh --recovery` for the Debian encrypted database recovery test. This uses the production backup code with synthetic databases, separate loopback PostgreSQL and a temporary directory in the source tree. The test volume must have at least 10 GiB of free space plus working room for the archive and its verification.

The installed-mail test uses `tests/user_minutes_debian_mail.py` and its sibling SMTP fixture. It requires a disposable, unregistered Debian installer guest with loopback as its only interface. It replaces outbound mail settings inside that guest and creates a synthetic subscriber. Keep it off configured systems. The test checks six distinct messages through the installed mail worker, without delivering them to any external inbox.

See [Debian 1.0.36 qualification](release-1.0.36-local-qualification.md) for the exact archive, hosted scope and installer results.
