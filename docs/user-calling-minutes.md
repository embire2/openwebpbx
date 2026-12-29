# Monthly calling minutes

## Set up Voice 500

A Voice 500 extension has **one monthly balance of 500 minutes**. After 100 national and 25 international minutes, 375 minutes remain for either type of call.

For a new user, open **Admin → Users → Add User**. In the User Setup Wizard, enter **500** under **Shared calling minutes per month** and enter the user’s email. Review the allowance before creating the user. Leave this field blank for unlimited minutes.

For an existing user or the classic form, open **Admin → Users → Calling Minutes**.

1. Under **Allowance type**, choose **One shared allowance** and enter 500 in **Shared minutes per month**. To manage the categories independently, choose **Separate national and international limits** and select **Default - Unlimited** or **Set minutes** for each.
2. Enter whole minutes from 0 to 999,999. Zero blocks calls covered by that allowance. A shared zero blocks both categories.
3. For any positive limit, enter the user’s email on **General**. Save the user.
4. Reopen **Calling Minutes** to see used and remaining minutes and seconds. The page also indicates an active call.

The update preserves existing limits and balances. New users default to unlimited. The PBX’s normal call permissions, emergency routes, carrier rules, hosted allowances and spending restrictions still apply.

| Dialled number | Separate allowances | Shared allowance |
| --- | --- | --- |
| Local numbers, bare country codes, `+27…` or `0027…` | National All Network Calling Minutes | Combined |
| Any other `+…` or `00…` prefix | International Calling Minutes | Combined |
| Internal calls and calls to configured emergency numbers | Exempt | Exempt |

## How time is counted

Classification uses the dialled number after resolving a speed dial and before the provider changes its format. Each finite allowance permits one active or ringing outside call per user. With a combined allowance, a national and an international call compete for that same reservation. A pending attempt reserves the available balance. Unanswered attempts release the reservation without using time. Separate limits allow one call per category at the same time, subject to the PBX plan.

The meter starts when the carrier answers. Connected time includes hold time and rounds up to the next whole second at hangup. The shorter of the user limit and the provider allowance determines the timer on the carrier connection. Once a balance is exhausted, the PBX refuses further calls covered by it before dialling. An account or timer error blocks a metered call.

Minutes renew at midnight on the first of the month in the PBX time zone. The answer month owns the entire call. If ringing spans midnight, the PBX checks the new month's available balance before connecting. A call already connected at midnight continues against its original balance. A change applies to new attempts. Each mode keeps its own usage for that month. Switching to a shared allowance replaces the separate limits and switching back restores the usage already recorded against the separate balances. Minutes already charged to one mode never transfer to the other. Unlimited calls do not accrue metered seconds.

External forwarding and **Ring My Mobile** belong to the forwarding extension. Queue callbacks and external greeting calls use the selected agent or calling extension. An outside caller ID alone cannot select another user's allowance. Unowned inbound DID routing has no individual allowance. **Call Me Back** accounts retain their separate service limits.

If a native hangup event is lost, the next attempt checks the local engine before releasing a stale reservation. When an answered leg has disappeared, the time of discovery bounds the debit, up to the reserved seconds. An unanswered setup attempt gets up to three minutes to create its provider leg.

## Alert delivery

The global outgoing mail service checks active calls and queues an email at 80%, 95% and 100% of each allowance each month. For Voice 500, the thresholds are 400, 475 and 500 minutes across both categories. A short call can cross multiple thresholds. Each threshold produces at most one queue entry per PBX, extension identity, allowance and month. Alerts can arrive together in the next mail cycle. A failed queue transaction can be retried. The SMTP relay handles onward delivery. Check **Outgoing Mail** and the mail queue if messages are delayed.

Account identity and tenant availability are checked before enqueueing a message. A replacement user who inherits an extension number gets a separate balance and cannot receive an old user's pending alerts.

## Administration API

Use [the scoped PBX endpoint](reseller-api-v2.md#calling-minutes) to read balances and change the allowance without editing the rest of the user profile. With API 2.8.0 or later, send `{"combined_minutes":500}` for Voice 500. Verify `data.combined_minutes` and `data.usage.combined.remaining_seconds` after saving.

## Installation and recovery

The shared fresh-install and upgrade bootstrap applies `app/pbx_setup/resources/user-minutes.sql`. Full database recovery reinstalls the schema for older backups. Monthly usage and notification receipts are instance accounting records. Tenant configuration restores keep their current usage for the original extension identity.

For an in-place handover, install the SQL migration first. Update the PHP classes, administrator pages, provider-leg scripts in both the application and the FreeSWITCH scripts directory, and the current platform’s global email worker. On Debian, restart `email_queue.service` after installing its class. The Windows mail task opens its dispatcher for each run. Use a quiet calling window and verify the updated worker before enabling finite limits. Keep existing users’ configured caps during the handover.

## Verification

Run `bash tests/pbx_user_minutes_lab.sh` as root in a disposable Debian 13 environment with the PBX's PHP, Lua, FreeSWITCH, PostgreSQL client and server, Python 3, iproute2 and util-linux. The host must permit creating a network namespace. The fixture creates a private loopback-only network and a new database cluster. No mail is delivered externally.

The local checks cover admin creation and editing, scoped API keys, reservation races, denied cross-tenant access, Johannesburg month boundaries, threshold and email queue idempotency, and legacy call routing. A separate FreeSWITCH process dials a loopback SIP peer and verifies the actual provider-leg cutoff, final debit, refusal before another INVITE, and interaction with the independent hosted cap. Real carriers, external inbox delivery and Windows-native calling require separate qualification.

Run `bash tests/pbx_user_minutes_lab.sh --media` on a disposable build host to test full routing, SIP responses, media in both directions, hold, provider failover and the owner of a forwarded call. This starts an isolated switch and database and requires a build host without an active installation registration gate. Leave any installed gate intact. Every SIP peer, including the simulated emergency route, is bound to the private loopback network. The test has no external carrier.

Run `bash tests/pbx_user_minutes_lab.sh --clock` to check two one-minute calls at the same time from one user. Use `--clock-early` to repeat with a caller that sends audio during ringing. The two tests check delivery to the global mail queue, the call cutoff and refused redial using real elapsed time. Each run uses the same isolation as the media test.

Run `bash tests/pbx_user_minutes_lab.sh --recovery` for the Debian encrypted database recovery test. This uses the production backup code with synthetic databases, separate loopback PostgreSQL and a temporary directory in the source tree. The test volume must have at least 10 GiB of free space plus working room for the archive and its verification.

The installed-mail test uses `tests/user_minutes_debian_mail.py` and its sibling SMTP fixture. It requires a disposable, unregistered Debian installer guest with loopback as its only interface. It replaces outbound mail settings inside that guest and creates a synthetic subscriber. Keep it off configured systems. The test checks six distinct messages through the installed mail worker, without delivering them to any external inbox.

See [Debian 1.0.36 qualification](release-1.0.36-local-qualification.md) for the exact archive, hosted scope and installer results.
