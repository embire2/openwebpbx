#!/usr/bin/env python3
"""Render the implemented v2 OpenAPI contract into the existing static public reference."""
from pathlib import Path
import html,json,re
root=Path(__file__).resolve().parents[1]
spec=json.loads((root/'website/public/api-openapi-v2.json').read_text())
esc=lambda x:html.escape(str(x),quote=True)
def resolve(schema):
    if '$ref' in schema:return spec['components']['schemas'][schema['$ref'].split('/')[-1]]
    return schema
def fields(schema):
    schema=resolve(schema);props=schema.get('properties',{});required=schema.get('required',[])
    if not props:return '<p>JSON object. Use the named command fields described below; unknown settings never grant additional privileges.</p>'
    rows=[]
    for name,p in props.items():
        p=resolve(p);kind=p.get('type','object' if 'properties' in p else 'value');rules=p.get('description','')
        if isinstance(kind,list):kind=' or '.join(kind)
        if 'enum' in p:rules+=' Allowed: '+', '.join(map(str,p['enum']))
        if 'const' in p:rules+=' Must be '+str(p['const']).lower()+'.'
        if 'minimum' in p:rules+=' Minimum '+str(p['minimum'])+'.'
        if 'maximum' in p:rules+=' Maximum '+str(p['maximum'])+'.'
        if 'pattern' in p:rules+=' Pattern: '+p['pattern']
        if 'maxLength' in p:rules+=' Maximum '+str(p['maxLength'])+' characters.'
        rows.append(f'<tr><td><code>{esc(name)}</code></td><td>{esc(kind)}</td><td>{"Required" if name in required else "Optional"}</td><td>{esc(rules)}</td></tr>')
    return '<div class="api-table-wrap"><table class="api-table"><thead><tr><th>Body field</th><th>Type</th><th>Presence</th><th>Rules</th></tr></thead><tbody>'+''.join(rows)+'</tbody></table></div>'
intro='''<section id="administration-v2" class="api-section"><h2>PBX Administration API · __API_VERSION__</h2>
<p>Manage tenant workspaces, PBX administration, department staff and personal calling accounts through the same role-checked services as the dashboards. Hosted API base: <code>https://openwebpbx.com/api/v2</code>. The existing <code>https://call.openweb.co.za/api/v2</code> remains supported. Self-hosted installations use their own installation hostname.</p>
<p><a href="/api-openapi-v2.json">Download complete OpenAPI 3.1 specification</a> · <a href="#v2-reference">Browse all v2 endpoints</a> · <a href="#user-wizard">User setup</a> · <a href="#voice-500">Voice 500</a> · <a href="#voice-credentials">Private phone setup</a> · <a href="#api-changelog">API changelog</a> · <a href="#reference">Registration and installation API v1</a></p>
<h3>Create and use an API key</h3><ol><li>Use <strong>Create API token</strong> on the PBX Admin Dashboard, or open <strong>API Keys</strong> in Tenant Admin or My PBX.</li><li>Name the key and choose the minimum permissions your integration needs. Administrative keys select a tenant and optional PBX. Personal and staff keys are automatically bound to their own account and PBX.</li><li>Copy the secret once and store it in your application’s secret store. Send it in <code>Authorization: Bearer &lt;key&gt;</code>.</li><li>Start with <code>GET /capabilities</code> and a read request. Save the returned PBX UUID for administrator endpoints. Personal endpoints use <code>/me</code> to resolve the current account.</li></ol><p>New dashboard keys have no time limit. Use <strong>Revoke</strong> when an integration should lose access or <strong>Replace key</strong> to change its secret. Existing keys with a deadline keep it.</p>
<h3>Select a configured PBX service</h3><p>The platform login domain and tenant workspace are not calling services. For extension, department and phone setup endpoints, choose the tenant’s actual configured PBX service when issuing the key. A key for an empty workspace can authenticate but receives <code>409 pbx_not_configured</code> on configuration reads. This is a configuration mismatch, not a temporary outage. Domain-scoped keys cannot switch to another PBX; issue a correctly scoped key instead of broadening permissions.</p>
<div class="api-table-wrap"><table class="api-table"><thead><tr><th>Account</th><th>Allowed API management</th><th>Boundary</th></tr></thead><tbody>
<tr><td>Instance administrator</td><td>Tenant invitations, reseller authority, global SMTP, update policies and full recovery, plus permitted PBXs</td><td>Requires an instance-wide key and system:manage; backup actions also need backup scopes</td></tr>
<tr><td>Tenant administrator / reseller</td><td>Own templates, services, packages, backups and explicitly assigned customers</td><td>Current ownership, active parent workspace and reseller assignment; no global server access</td></tr>
<tr><td>PBX administrator</td><td>Users, SIP trunks, DIDs, routing, groups, queues, office hours, greetings, Call Me Back, hotel services, conferences, media and phone management</td><td>Selected PBX and current administrator permissions</td></tr>
<tr><td>Department owner / administrator / manager / supervisor / receptionist</td><td>Only actions permitted by their existing department roles</td><td>Department memberships are checked on every request; a staff key cannot use unrestricted /pbx administration</td></tr>
<tr><td>End user</td><td>Own status, queue membership, live calls, call history, voicemail, app profiles/password/QR, personal contacts, speed dials and conferences</td><td>Own enabled extension linked by the administrator’s Staff Access assignment; no account impersonation</td></tr>
</tbody></table></div>
<h3>Coverage</h3><p>The endpoint reference covers tenant onboarding and email verification (v1), templates and service creation, reseller packages and resource approvals, API keys, extensions, SIP providers and DIDs, ring groups, queues and callbacks, digital receptionists, departments and schedules, routing previews, recordings and voicemail, Keoma greetings, hotel services, audio/video conferences, phone recovery and migration, global mail, updates and encrypted backup/restore. Native phones continue to use the existing device-authenticated mobile API and SIP media services; a REST key is not a replacement for a SIP login.</p>
<h3>Register and pay for a hosted PBX</h3><ol><li>Read <code>GET /commerce/plans</code> and choose a plan marked <code>available</code> in <code>data.plans</code>.</li><li>Call <code>POST /registrations</code> with the plan, company, domain label, email, password and acceptance of the terms.</li><li>Submit the email token and password to <code>POST /registrations/confirm</code>. Save <code>data.access_token</code> in private storage. To sign in again, send your verified email and password to <code>POST /registrations/session</code>.</li><li>Use the bearer with <code>GET /registrations/{tenant_uuid}</code>. For a paid registration or top-up, choose an available provider from <code>data.billing.methods</code> and display its exact USD checkout price.</li><li>Send the provider, mode and a stable request UUID to <code>POST /registrations/{tenant_uuid}/checkout</code>. Open the checkout URL when using a hosted payment page. After approving PayPal or submitting PayPal Card Fields, send the saved <code>checkout_uuid</code> to <code>POST /registrations/{tenant_uuid}/checkout/complete</code>. For Paymento, wait for the signed notification and server verification, then poll registration status.</li></ol>
<p>Each verified payment buys one prepaid billing period. Read <code>data.billing.paid_until</code> and <code>data.payment_status</code> for billing and provisioning progress. Once the PBX is ready, sign in and create a scoped administration key from <strong>API Keys</strong>. The registration bearer authorises the verified registration and its billing workflow.</p>
<h3 id="user-wizard">User Setup Wizard</h3>
<p>Use a PBX administrator key for the configured service. Department and personal accounts cannot run the wizard.</p>
<ol>
<li>Use <code>GET /pbx/{domain_uuid}/user-wizard</code> with <code>pbx:read</code>. Save <code>data.request_uuid</code>. The suggested extension and the numbers in <code>available_087</code> remain open to other administrators until you save.</li>
<li>POST to the same path with <code>pbx:write</code>. Send the name and request UUID. Omit <code>number</code> or leave it blank for automatic assignment. For a department, send its <code>number</code> from <code>data.departments</code>.</li>
</ol>
<pre>{"name":"Sam Example","request_uuid":"10000000-0000-4000-8000-000000000027",
 "did_mode":"auto","timeout":20,"voicemail_enabled":true,
 "email":"sam@example.com","voicemail_email":"Notification"}</pre>
<p>The example requests the next available incoming 087 number on the PBX that owns Porta Primary. For a particular number, use <code>did_mode</code> of <code>select</code> and send a <code>preferred_did</code> from the list. Omit both fields for an extension without a DID. Incoming calls use the shared Porta Primary SIP trunk. Outgoing calls follow the default outbound rules.</p>
<p>Voicemail defaults to enabled with no email. Choose <code>Notification</code>, <code>Attachment</code> or <code>AttachmentAndDelete</code> only with voicemail enabled and a valid email address. Set <code>send_welcome</code> to <code>true</code> to send a welcome email to that address.</p>
<p>For <a href="#calling-minutes">Voice 500</a>, include <code>"combined_minutes":500</code> and the user’s email in the wizard POST. Verify the shared allowance on <code>extension-minutes/{number}</code> with the number from the receipt.</p>
<p>After a lost response, retry with the same UUID and inputs. The PBX returns <code>replayed</code> as <code>true</code> while the original user is enabled and any assigned DID still points to that extension. It refuses different inputs under the same UUID.</p>
<p>Follow <code>data.provisioning.steps</code> to set up OpenWebPBX. The receipt contains no credentials. To get the private QR setup, use a key with <code>credentials:read</code> to POST the returned <code>number</code> to <code>data.provisioning.qr_path</code> relative to the API base. For extension 1000, send <code>{"number":"1000"}</code>. Keep the resulting QR payload private.</p>
<h3 id="porta-primary">Porta Primary and 087 numbers</h3>
<p>For hosted signup, read <code>data.available_087</code> from <code>GET /commerce/plans</code>. Send one of these numbers as <code>preferred_did</code> with <code>POST /registrations</code> or omit it for automatic selection. A selection is held when the verified account reserves its plan. Stock can change before then. Once active, the numbers in <code>data.dids</code> ring extension 200. Edit the destination in <strong>Voice &amp; Chat → DID Numbers</strong>.</p>
<p>On the PBX that owns the shared registration, <code>GET /pbx/{domain_uuid}/porta-primary</code> requires <code>pbx:read</code>. It shows confirmed available numbers, pending checks, assignments, numbers needing review and the target of ten. To route a number to a local extension with <code>pbx:write</code>, POST to the same path.</p>
<pre>{"extension":"200","request_uuid":"10000000-0000-4000-8000-000000000087"}</pre>
<p>Use a fresh UUID for each assignment. Repeat the same request to check a lost response. Add <code>preferred_did</code> to select a particular 087 number. To allocate during extension creation, include <code>assign_087: true</code> and a unique <code>request_uuid</code> in <code>POST /pbx/{domain_uuid}/users</code>. Review the saved extension before retrying creation. The provider login stays with the operator.</p>
<h3 id="calling-minutes">Calling minutes and extension reports</h3>
<p>Every configured tenant can open <code>/api-docs</code> on its own domain. Download <code>/api-docs?format=openapi</code> there to get the installation’s API address. A PBX key returns its <code>data.boundary.domain_uuid</code> from <code>GET /capabilities</code>.</p>
<p>For an existing extension, use <code>GET /pbx/{domain_uuid}/extension-minutes/{number}</code> with <code>pbx:read</code>. To change its allowance, POST to the same path with <code>pbx:write</code> and a JSON body.</p>
<h3 id="voice-500">Voice 500 · One shared monthly allowance</h3>
<pre><code>{"combined_minutes":500}</code></pre>
<p>National and international calls now draw from the same 500 minutes. For example, after 100 national and 25 international minutes, 375 minutes remain for either destination. To set this allowance at creation, include <code>combined_minutes</code> in the <a href="#user-wizard">User Setup Wizard</a> POST or in a user save. A positive limit requires a valid user email address.</p>
<p>Check that <code>data.combined_minutes</code> is 500. Read <code>data.usage.combined</code> for <code>used_seconds</code>, <code>remaining_seconds</code> and <code>in_use</code>. In this example the shared balance shows 7,500 seconds used and 22,500 seconds left. The two individual limit fields are null while the shared allowance applies.</p>
<h3>Separate allowances</h3>
<pre><code>{"national_minutes":120,"international_minutes":null}</code></pre>
<p>This sets 120 national minutes and unlimited international minutes. Use <code>data.usage.national</code> and <code>data.usage.international</code> for these balances. +27 and 0027 are national. Other + and 00 prefixes are international. Internal and configured emergency calls use no minutes.</p>
<ul>
<li>Use whole numbers from 0 to 999999. Zero blocks the selected category, or both categories for a shared allowance. A numeric limit switches off the other mode. Sending numbers in both modes in one request is invalid.</li>
<li>Send <code>null</code> to clear only the named limit. Omitted limits in the same mode stay unchanged. Changes apply to new calls. Switching back to a previous mode restores the usage already counted in that mode this month.</li>
<li>Monthly allowances reset on the first in the PBX time zone. Check <code>data.resets_on</code> for the next date. The PBX emails the user once per allowance at 80%, 95% and 100% each month.</li>
</ul>
<h3 id="voice-credentials">Private phone setup</h3>
<p>Check <code>data.scopes</code> and <code>data.boundary</code> in <code>GET /capabilities</code>. A PBX administrator needs <code>credentials:read</code> for private phone settings. The key must cover the configured PBX. Personal, staff and minibar keys cannot perform this step.</p>
<p>Send <code>{"number":"1000"}</code> with the user’s actual extension to <code>POST /pbx/{domain_uuid}/actions/phone-qr</code> for the reusable app QR payload or <code>POST /pbx/{domain_uuid}/actions/credentials</code> for SIP settings. Use the returned SIP account as the authentication ID. It may differ from the extension number. Keep both responses out of logs and deliver them privately to the assigned user.</p>
<h3>Extension Call Log</h3>
<p>With <code>pbx:read</code>, GET <code>/pbx/{domain_uuid}/extension-call-log/{number}?page=0</code> for caller ID, outcome, answer status and conversation length. Continue while <code>data.more</code> is true.</p>
<h3>Team phone administration</h3>
<p>Open <strong>Packages &amp; Resources → Team Admin</strong> to check your PBX. Hosted teams with at least two allocated Standard or Premium seats can request Team Admin for <strong>$10 USD per month, plus seats</strong>. The provider confirms billing before approving enrollment.</p>
<ul><li>Use <code>/users</code>, <code>/receptionists</code>, <code>/queues</code>, <code>/ring-groups</code> and <code>/office-hours</code> under <code>/pbx/{domain_uuid}</code>.</li>
<li>Use <code>/extension-forwarding/{number}</code>, <code>/extension-voicemail/{number}</code>, <code>/extension-recording/{number}</code>, <code>/extension-minutes/{number}</code> and <code>/extension-office-routing/{number}</code> to change individual settings.</li>
<li>Use <code>/contacts</code>, <code>/actions/history</code> and <code>/actions/media</code> for contacts, call history and recordings. Use <code>/actions/meetings</code> and the meeting actions for web conferences.</li>
<li>Use <code>/actions/team-admin</code> and <code>/actions/team-admin-request</code> for eligibility and enrollment. Read <code>/actions/routing-destinations</code> for configured call destinations.</li></ul>
<h3>Connect hotel minibar delivery</h3><p>Choose the <strong>Minibar connector</strong> key type for one Debian PBX, or open <strong>Hotel Services → Minibar</strong> and select <strong>Create connector key</strong>. Send the dedicated <code>hotel:minibar</code> key to the installation’s <code>/app/pbx_hotel_minibar/pms.php</code> endpoint over HTTPS. GET returns <code>pending</code> charges in delivery order. POST <code>event_uuid</code> and <code>posting_reference</code> as JSON after the hotel system saves a charge. Reuse both values when retrying an acknowledgement. A different reference for an acknowledged charge returns <code>409</code>.</p>
<h3>Permission and data rules</h3><p>Every request rechecks the key, any deadline, owner account, live role, tenant availability and selected PBX. Revoked or moved staff lose access. Personal and department scopes use their own keys. A child key inherits its parent’s tenant, PBX and lifetime by default, and its scopes must be a subset of the parent’s scopes. Parent revocation or rotation also withdraws descendants. List responses omit phone and provider passwords and server paths. Explicit QR, credential and invitation actions return private connection details only with their required scopes.</p>
<p>Viewing, scanning or emailing a QR code does not rotate it. A QR reset requires its separate explicit endpoint, write scope and <code>confirmed: true</code>. Changing an app password preserves desk-phone SIP passwords and follows the existing app-device revocation rules.</p>
<h3>Requests, jobs and recovery</h3><p>Send administration requests from your server over HTTPS using an Authorization header. Each administration key allows 120 requests per minute. Excess requests return <code>429</code> and <code>Retry-After: 60</code>. Administration JSON requests are limited to 128 KiB and hosted signup requests to 16 KiB. Replies contain <code>data</code> and <code>request_id</code>. Error replies contain a safe code, a message and the request ID. List pagination starts at <code>page=0</code>.</p>
<p>POST commands use validated form fields, not arbitrary JSON merge patches. Send the complete settings you intend to save. Read projections deliberately omit secrets and are not private configuration exports. Destructive operations require the documented confirmation. Backup/restore, mail, greeting generation and update requests may queue jobs: an accepted request is not proof of completed restoration, email delivery or installation. Verify backup state before confirmed restoration. Full recovery revokes machine API keys. API keys cannot execute arbitrary SQL or FreeSWITCH commands.</p>
<h3>Quick examples</h3><div class="api-code"><pre><code>printf 'Authorization: Bearer %s\\n' "$OPENWEBPBX_API_KEY" | curl --fail-with-body -H @- \\
  https://openwebpbx.com/api/v2/capabilities

# A personal key: the account is derived from the key
printf 'Authorization: Bearer %s\\n' "$OPENWEBPBX_API_KEY" | curl --fail-with-body -H @- \\
  https://openwebpbx.com/api/v2/me

# PBX administrator: supply the domain_uuid from your key or service list
printf 'Authorization: Bearer %s\\n' "$OPENWEBPBX_API_KEY" | curl --fail-with-body -H @- \\
  "https://openwebpbx.com/api/v2/pbx/$DOMAIN_UUID/users"</code></pre></div></section>'''.replace('__API_VERSION__',esc(spec['info']['version']))
changelog=['<section id="api-changelog" class="api-section"><h2>API changelog</h2><p><code>GET /api/v2/version</code> returns the API contract version and the separately numbered PBX server release. Responses include <code>X-OpenWebPBX-API-Version</code>. Current v2 URLs retain their existing base path.</p>']
for release in spec['x-changelog']:
    changelog.append(f'<h3>{esc(release["version"])}</h3><ul>')
    changelog.extend(f'<li>{esc(change)}</li>' for change in release['changes'])
    changelog.append('</ul>')
changelog.append('</section>')
parts=['<section id="v2-reference" class="api-section"><h2>Complete v2 endpoint reference</h2><div class="api-filter" data-api-filter hidden><label for="api-filter">Find an endpoint</label><input id="api-filter" type="search" placeholder="Search voicemail, trunks, tenants, /me…" autocomplete="off"><p data-api-count aria-live="polite"></p></div><p>'+str(len(spec['paths']))+' paths. Search uses the filter below alongside the v1 reference. Each operation shows its verb, required scope, parameters and request fields. Download the OpenAPI file for response schemas and integration tooling.</p>']
for path,verbs in spec['paths'].items():
    for verb,op in verbs.items():
        endpoint='v2-'+op['operationId'];scope=op['x-required-scope']
        parts.append(f'<details class="api-endpoint" id="{esc(endpoint)}" data-api-endpoint><summary><span class="api-method api-method-{verb}">{verb.upper()}</span><span class="api-endpoint-route">/api/v2{esc(path)}</span><span class="api-auth">{esc(scope)}</span></summary><div class="api-endpoint-body"><h3>{esc(op["summary"])}</h3><p>{esc(op["description"])}</p>')
        params=op.get('parameters',[])
        if params:parts.append('<p>Parameters: '+', '.join('<code>'+esc(p['name'])+'</code> ('+esc(p['in'])+(', required' if p.get('required') else ', optional')+')' for p in params)+'.</p>')
        for mime,body in op.get('requestBody',{}).get('content',{}).items():
            parts.append('<p>Content-Type: <code>'+esc(mime)+'</code></p>'+fields(body['schema']))
            if 'example' in body:parts.append('<div class="api-code"><pre><code>'+esc(json.dumps(body['example'],indent=2))+'</code></pre></div>')
        response=op['responses']['200'].get('content',{}).get('application/json',{})
        if 'example' in response:
            parts.append('<h4>Example response</h4><div class="api-code"><pre><code>'+esc(json.dumps(response['example'],indent=2))+'</code></pre></div>')
        parts.append('<p>Responses: '+', '.join('<code>'+esc(x)+'</code>' for x in op['responses'])+'.</p></div></details>')
parts.append('</section>')
p=root/'website/public/api-docs.html';source=p.read_text();source=re.sub(r'<section id="administration-v2".*?</section>',lambda _:intro,source,flags=re.S,count=1)
source=re.sub(r'<section id="v2-reference".*?</section>\n?','',source,flags=re.S)
source=re.sub(r'<section id="api-changelog".*?</section>\n?','',source,flags=re.S)
source=re.sub(r'<div class="api-filter" data-api-filter hidden>.*?</div>','',source,flags=re.S)
source=source.replace('<section id="quick-start"',''.join(changelog)+'\n'+''.join(parts)+'\n<section id="quick-start"',1)
source=re.sub(r'<h1[^>]*>.*?</h1>','<h1>Every PBX.<br>One comprehensive API.</h1>',source,count=1,flags=re.S)
source=source.replace('Hosted 1.0.25','Hosted 1.0.26').replace('API v2 · Debian 1.0.25','API v2 · Debian 1.0.26')
source=source.replace('<title>Tenant API — OpenWeb PBX</title>','<title>API Documentation — OpenWeb PBX</title>')
p.write_text(source)
print('Rendered',len(spec['paths']),'v2 paths;',len(source),'HTML bytes; original v1/legal sections preserved')
