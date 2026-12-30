# Diagnose a SIP trunk in Voice & Chat

**Debian and Windows Server 1.0.39** · [Debian installation](installing-1.0.39.md) · [Windows installation](installing-windows-1.0.39.md) · [Carrier handover](carrier-cutover.md)

Open **Admin → Voice & Chat** and edit the saved SIP trunk. **SIP trunk diagnostics** appears above the editor for administrators who can edit that trunk. Staff with provider edit access can use **My PBX → SIP Trunks** for trunks in their scope. Save a new trunk first.

## Read the current result

1. Check the trunk name and **Updated** time. The panel reads the running PBX every five seconds while the tab is visible. **Live** means the panel is refreshing. Read the status beside it to see whether registration succeeded.
2. Follow **Next step**. Look for a SIP response code and retry time when available. Expand **Connection and error log** to see up to 30 captured events, including registration failures and recoveries, newest first in UTC. An empty log means there are no captured events to show. Use the current status to judge the latest attempt.
3. Choose **Check now** to check the provider address as well. Wait 15 seconds after the result before checking again. The panel reads the **saved settings**. It leaves your edits in place and never submits the fields you are typing. Save an intended correction before checking it.
4. Use **Pause live updates** to read the results at your own pace. The PBX continues its normal registration and retries. Select **Resume live updates** to refresh. If the panel says **Reconnecting**, check the last update time. If access or the selected PBX changed, reopen the trunk in the correct PBX.

Neither live updates nor **Check now** starts a registration, makes a call or restarts the trunk.

## What Check now tests

The PBX skips network checks for disabled or paused trunks. For an enabled trunk, it resolves the registrar, registration server and outbound proxy separately when configured. A successful lookup only establishes that a name resolved.

| Connection result | What the PBX checked |
| --- | --- |
| Skipped | Verify the saved address, transport and port before checking again. |
| Blocked by DNS | One or more addresses failed to resolve. Check the indicated server or proxy first. |
| Live gateway | For UDP, automatic ports and proxy configurations, follow the running gateway’s status and captured events. The panel sends no SIP probe. |
| Local address or Private address | The PBX skips direct connections to itself and to private or reserved addresses. Ask the instance administrator to verify the intended network path. |
| TCP connected or TLS verified | The PBX opened a connection to a direct public endpoint with an explicit port. For TLS it also verified the certificate. Registration and calls still need separate confirmation. |
| Failed | A direct TCP connection or TLS verification failed. Check the transport and port before changing credentials. |

## What to check next

| Result | Action |
| --- | --- |
| DNS lookup failed | Check **Registrar/Server** and any **Registration Server** or **Outbound Proxy** in **Advanced provider settings**. Ask the administrator to confirm DNS resolution from the PBX. |
| TCP or TLS check failed | Confirm the provider listens on the saved transport and port. For TLS, verify the certificate name and chain. Keep certificate verification enabled. |
| Waiting to retry, timeout or SIP 408, 503 or 504 | Compare **Transport** and **Port** with the provider’s registration instructions. A registrar listening only on UDP can fail on TCP even when its name resolves. For automatic ports, confirm the DNS SRV records for that transport and the fallback port. Check the proxy, permitted public source IP and firewall return path. |
| SIP 401 or 407 | An authentication challenge can precede success. Wait for the next result. If registration keeps failing, confirm the account ID, authentication ID, realm and password through a secure channel. |
| PBX 904 | The local engine could not match an authentication challenge. Check the authentication ID and realm. Ask the carrier why the authenticated REGISTER did not complete. The carrier’s SIP response can differ from this local code. |
| SIP 403 or 404 | For a refusal, ask about account restrictions and permitted source IPs. For a missing account, verify the registration address, account ID and domain. |
| Registration off | Confirm how the provider authenticates calls. IP authentication can be correct without registration. Ask the provider to confirm the PBX public IP on its allowlist. |
| Gateway not loaded or status unavailable | Ask the instance administrator to check the running gateway, external SIP profile and local call engine connection. |
| Registered | Verify an incoming and an outgoing call with approved test numbers. Check ringing, the intended destination and speech in both directions on each call. |

## If the provider needs to investigate

Give support the UTC time of a failed attempt, the displayed code if present, configured transport and port, and whether a proxy or automatic port is used. Ask them to trace the registration from your PBX public IP, confirm the expected destination and tell you what reply they sent. Share any account reference through the provider’s secure support channel.

The log shows redacted summaries. Keep raw SIP traces, authentication headers, passwords, private provisioning links and screenshots of the full editor out of email.
