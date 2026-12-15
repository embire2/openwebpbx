# VC Recordings

In **Admin → Voice & Chat**, open the trunk and edit an incoming destination, or
choose **Add DID Number**. Select **Record All Calls** and save the destination.
Open **VC Recordings** from the trunk, **Voice & Chat** or **Recordings** to
play the finished calls for that PBX.

The PBX starts the recording when the incoming call is answered. The setting
applies to the whole incoming call and takes precedence over the receiving
extension’s recording choices. Calls that use other routes keep their existing
recording policy. Existing destinations have recording off until an administrator
enables it.

## Send recordings by email

On **VC Recordings**, enter one recipient under **Email Recordings** and save.
New recordings use the instance’s **SMTP Outgoing Mail** settings. The message
includes an audio player and a **Play recording** link that opens the browser
when the mail app blocks embedded audio. The Play link works without a PBX
account, so anyone who receives or is forwarded the link can listen until it
expires.

The PBX keeps the audio outside the web root and grants playback through the
link. Clearing or changing the recipient revokes previously emailed links.
The list shows the outgoing mail queue status for each recording.

## Seven-day retention

Access expires 168 hours after each call ends. The Debian maintenance job
removes expired audio and its file references while preserving call history.
The job leaves ordinary extension recordings and custom audio in place. Debian
media backups omit VC audio so a backup cannot extend its retention. Full restore
clears restored sharing links and keeps the saved email address. Downloads or copies saved by email recipients are outside PBX retention.

The feature targets Debian 13. Keep the share endpoint out of access logs on
custom ingress or proxy configurations. The supplied nginx configurations
disable access logging for that endpoint.
