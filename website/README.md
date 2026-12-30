# OpenWeb PBX homepage

Project by **Keoma Wright (OpenWeb.Software)**.

## Hosted PBX signup

The homepage compares the Free, Starter, Pro and four Unlimited plans. The
signup page reads live availability over the existing same-origin `/api/v2/`
forwarding. It confirms the user's email and shows activation progress. Paid
customers prepay for 30 days with PayPal or Paymento and can sign in again to
check their payment. Eligible customers can save an authorized PayPal payment
method and use it to buy a further 30 days on demand. The signup page holds its
bearer in memory only.

For the managed nginx site, install the [signup location include](../packaging/debian/hosted-signup-nginx.conf)
in the `openwebpbx.com` HTTPS server block alongside the existing public API
include. It serves `/signup`, inserts a per-request nonce into the card form's
SDK loader and allows the PayPal origins on that page.
The Apache rules require the same existing API forwarding to the PBX backend.
Signup needs configured mail delivery and free numbers. Paid availability
also requires eligible provider configuration, number capacity and verified
settlement. PayPal hosts all card entry. The site requests PayPal FraudNet only
after the user chooses to charge a saved PayPal wallet. [PayPal CardFields](https://developer.paypal.com/sdk/js/v5/save-with-purchase/cards/) · [PayPal FraudNet](https://developer.paypal.com/pay-upon-invoice/fraudnet)

Run the [Chromium signup fixture](../tests/hosted_signup_browser.cjs) with
`node tests/hosted_signup_browser.cjs` and Playwright Chromium installed.
Set `PLAYWRIGHT_MODULE` if Playwright lives outside this checkout. The fixture
uses synthetic account and payment data and intercepts each browser request.

## Standalone server downloads

Debian 1.0.39 supports clean Debian 13 amd64 servers. Windows Server 1.0.39
supports clean Windows Server 2025 x64 installations with Desktop Experience.
Both downloads set up PostgreSQL on the PBX server and include the updater.
Each release has its own source archive, checksum and installation guide.
Both include the [User Setup Wizard](../docs/installing-1.0.39.md#add-a-user),
scheduled incoming routes, live SIP trunk diagnostics, shared or separate monthly calling limits and [API 2.8.0](../docs/tenant-admin-api.md#user-setup-wizard).
The signed Debian channel offers 1.0.31 from 1.0.27.
The Windows update channel offers signed 1.0.35 from 1.0.29.
Windows 1.0.27 takes the 1.0.29 step first. An administrator can choose **Update Now** from the Dashboard or
**Admin → System → Updates**. Earlier eligible releases use the ordered path.
[Windows updates](../docs/windows-server-updates.md) · [Updater repair](../docs/windows-updater-repair-1.0.35.md)

[Debian installation](../docs/installing-1.0.39.md) ·
[Windows installation](../docs/installing-windows-1.0.39.md) ·
[Public download catalogue](https://openwebpbx.com/releases.json)

## Hosted 1.0.24 feature update — 5 November 2026

The live homepage, feature details, catalogue and API documentation describe
the hosted Call Me Back callback-only trunk selection, nine user speed dials
and editable/resettable Keoma scripts. They link to the feature guide and
Debian-to-Windows change ledger. This is a hosted deployment; downloads remain
Debian1.0.23, Windows1.0.22 and Android1.0.19. All21 existing raw release objects,
all31 public resources and hosting rules were compared; only index.html,
assets/site.js, releases.json and api-docs.html changed. Eight Chromium
desktop/mobile layouts, homepage themes, current download links and new hosted
text pass with no page errors. Unrelated legal/privacy/wizard/logo resources,
DNS and mail are preserved. Private evidence is under
`/var/lib/openwebpbx/release123-f72aebedb0e8434a9ed565f70af50661/website-hosted124-{deployment,browser}`.

## Debian 1.0.23 downloads — 5 November 2026

Published the Debian1.0.23 download, source and guide after fresh managed setup, signed upgrade/rollback, same-credential calling and the ordinary installed public-feed Check. Windows1.0.22 and Android1.0.19 stay unchanged. Four static leaves only changed: index.html, assets/site.js, releases.json and api-docs.html. All31 public resources and hosting rules are compared; unrelated legal/privacy/logo/wizard resources, DNS and mail are preserved. Eight actual Chromium desktop/mobile layouts and homepage light/dark themes pass with current download links and no uncaught page errors. Catalogue history retains all20 prior raw release objects. Hosted Core23 denotes its local DID component, not a new full-package deployment. Private deployment/browser receipts are under `/var/lib/openwebpbx/release123-f72aebedb0e8434a9ed565f70af50661/{website-debian123-deployment,website-browser123}`.

## Public setup wizard and installation API — 29 October 2026

Published [the setup wizard](https://openwebpbx.com/wizard), its 15-operation `/wizard-openapi.json`, and an expanded `/api-docs`/`api-openapi.json` with 24 operations: the original17 hosted operations retained exactly plus7 current-email/installation-authority operations. New self-installed/Webhotel images pair using a short-lived code; the owner's password and bearer are never handed to the guest. No hosted `/services` entry is created for the remote PBX.

Only `wizard.html` permits `connect-src https://call.openweb.co.za`; the original static documentation/legal policies retain `connect-src 'none'`. The hosting block adds two exact wizard rewrites and preserves the original cPanel suffix. Eight published public files match source, including the homepage setup link, with18 unrelated existing legal/privacy/logo/catalogue/site assets unchanged. Central public trusted-HTTPS route/CORS/authority/denial checks pass; no live signup, mail or tenant DNS was requested by this deployment. Exact backups and receipts: `/var/lib/openwebpbx/selfinstall-onboarding-inrzsxty/{api-deployment,website-deployment}`.

The central overlay and public wizard are deployed; mandatory local registration gates, the portable consumer and next native packages remain separately qualified source work. A separate controlled central test passes actual public DNS/Let’s Encrypt/tenant HTTPS completion with private test-mail interception and owned cleanup. Fresh native installation through that protocol and provider image upload/publication remain separate acceptance gates. Existing server1.0.21 and Android1.0.19 packages, feeds, homepage downloads and legal texts are unchanged. See [the first-boot guide](../docs/webhotel-onboarding.md).

Actual public browser checks pass20 width/theme layouts: wizard8, documentation4 and homepage8. The setup link remains visible on320px screens and opens the live wizard. Actual browser CORS/CSP health succeeds; original/new endpoint search, copy and the byte-identical24-operation OpenAPI download pass with no fresh warnings/errors or optional credential storage. The Fileman editor normalizes homepage meta-charset placement in its read response; the exact pre-change homepage is instead authenticated by matching prior Git/public-HTTPS bytes and retained alongside the separate editor response. Removing the new setup link and its scoped navigation-wrapping attribute recovers that original exactly.

## Tenant API documentation — 28 October 2026

The public `/api-docs` page and `/api-openapi.json` describe the hosted tenant API's 17 operations. Static search, copy examples and desktop/mobile light/dark layouts require no external scripts, credential inputs or live API requests. Homepage navigation, Start and footer link to the reference. The two scoped Apache rewrite rules preserve existing canonical redirects and legal/privacy protections. The hosted API is a separate deployment; existing server 1.0.21 and Android 1.0.19 download assets remain unchanged.

Published page, OpenAPI, CSS/JS, homepage and sitemap match source; 14 existing legal/privacy/logo/catalogue resources retain their hashes. Actual trusted-HTTPS browser checks pass 17-operation navigation/search/copy, the source-identical OpenAPI download and four desktop/mobile theme layouts, with no fresh console errors or third-party requests. The documentation never asks users to store bearer credentials in the browser. See [the integration guide](../docs/tenant-api.md).

Public destination: **https://openwebpbx.com/**. Deploy only the contents of `public/` to that domain's document root. The site is static HTML, CSS, JavaScript and SVG; it needs no Node build, database, external fonts or third-party scripts. The PBX application and private account data are separate.

In October 2026, the team published **[openwebpbx.com](https://openwebpbx.com/)** to the existing cPanel document root on 2026-10-08 and refreshed to 1.0.15 on 2026-10-16, with Play policy pages updated on 2026-10-17 and the Windows Server1.0.20 download/catalogue published on2026-10-24. The latter changes only index.html, assets/site.js and releases.json; all three are exact over public HTTPS, ten legal/consent resources and hosting rules are preserved, and six desktop/mobile light/dark layouts,13 feature dialogs, Start search and minimize/restore pass with zero browser errors. The catalogue uses actual GitHub asset sizes, SHA256 hashes and publication time. Debian16/admin19/Android18 remain separate releases. HTTP and `www` requests redirect to the HTTPS apex while preserving the path and query. No DNS or mail routing was changed.

The project-domain `/tenantadmin`, `/tenantadmin/` and `/tenantadmin/index.php` entries redirect to the authenticated PBX portal at https://call.openweb.co.za/tenantadmin/. Query parameters are preserved. Account authentication and tenant data stay on the PBX instance.

The installed Let's Encrypt YR1 wildcard certificate covers the apex and `www`, was issued on 2026-10-08 and expires on 2027-01-06 at 12:05:01 GMT. Verified the existing installed certificate and renewal state: both names have trusted TLS, and cPanel AutoSSL reports the certificate active, no exclusions or problems, and renewal enabled.

The [HTTPS preview](https://call.openweb.co.za/openwebpbx-preview/) remains available with noindex. It serves the reviewed static files from `/var/www/openwebpbx-site/openwebpbx-preview`, outside the PBX application tree. Its scoped NGINX include is `/etc/nginx/snippets/openweb-homepage-preview.conf`; a private copy of the original site configuration is under `/var/backups/openwebpbx/homepage-20261008`.

## Local preview

From the repository root:

```sh
python3 -m http.server 8099 --bind 127.0.0.1 --directory website/public
```

Open `http://127.0.0.1:8099/`. The Apache `.htaccess` is for the public cPanel deployment; the Python preview does not apply those headers or redirects.

The desktop includes shortcuts, a searchable Start menu, a taskbar, minimize/restore/maximize controls, bounded dragging on larger screens, a local clock and a persistent light/dark preference. Feature cards open accessible details dialogs; Escape dismisses dialogs and Start. Ctrl+Space opens Start. The page remains readable and its downloads work without JavaScript.

## Content and downloads

The homepage describes the user's nonprofit, open-source project identity. It makes no registered-charity or tax-deductibility claim. The project retains its original software licenses and credits FusionPBX and FreeSWITCH.

The 1.0.10 source refresh fixes notification-setting storage and presents the five new core packages, native Android calling controls, automatic incoming wake-up, CC0 hold music and the native Windows client plan. New server features target Debian 13 amd64; the download card explicitly retains Windows Server 1.0.7 as a previous release. The Android 1.0.10 app requires a matching 1.0.10 server. There is no Windows 1.0.10 package or Windows softphone claim.

Eight current release assets cover Debian, the direct APK, separate Play AAB/submission packet, corresponding Android/engine source, signed update metadata and checksums. `public/releases.json` is refreshed only after complete public GitHub downloads match reviewed local SHA-256 values. Earlier releases remain unchanged. The old 1.0.7 video is labelled as an earlier basic-workflow demonstration. Physical proximity, locked/idle push, Wi-Fi/mobile handover, broader hardware qualification and Google Play approval remain visible limitations. Store links/badges remain absent until approval.

Windows 10 and 11 have separate cards labelled **Planned**. The current server installer uses `Install-WindowsFeature`, which is a Windows Server installation path. The WinUI manager's target framework alone does not establish full-server compatibility. Do not turn those cards into server download claims until an appropriate installer and actual operating-system verification exist.

When publishing a new PBX release:

1. Read the public GitHub release and asset metadata. Confirm version, platform, file size, SHA-256, URLs and actual qualification results.
2. Update release pills, download cards, release links, platform notes and feature details in `public/index.html` and `public/assets/site.js`. Record the reviewed assets in `public/releases.json`.
3. Update the roadmap and coverage guides when capabilities or supported platforms change. Do not infer compatibility from a shared Windows ZIP filename.
4. Check the actual public asset links, browser interactions, 320px/390px mobile layouts, desktop layout, keyboard access, dark mode and console output.
5. Back up the domain's existing files outside its web root, deploy only the public-site allowlist, then verify live HTTPS, redirects, headers and matching file hashes. Preserve unrelated files and the domain's mail/DNS configuration. Merge the site's rules into a marked, replaceable block in the live `.htaccess`; retain cPanel-generated PHP and hosting settings rather than overwriting the whole file.

## Hosting access

cPanel credentials belong in `/root/fusionpbx/.env`, mode `600`, which Git ignores. Use `CPANEL_HOST`, `CPANEL_USERNAME`, `CPANEL_API_TOKEN` and `CPANEL_DOMAIN`; never put their values in this directory, browser code, deployment logs or the web root. API authentication requires the username as well as the token. Validate TLS and keep authorization in the request header.

On23October2026, only `privacy.html` was updated to describe the Windows phone preview. The notice distinguishes DPAPI-protected account/history data from plaintext preferences and temporary voicemail, explains tray availability and account removal, and identifies the separate direct/Store update routes. It explicitly retains the client's development/unpublished status. Trusted HTTPS content matches source, the original page is retained privately, and the live hosting rules remain exact. Download links, releases, DNS and mail were unchanged. Evidence: `windows-phone100/privacy-20261023/`.

Before deployment, use the authenticated account's domain information to obtain the actual document root and inspect its current contents. The initial deployment replaced an Apache directory index on the existing cPanel host. The MX record uses the apex domain, so replacing that address would also affect mail delivery. Publish to the existing host unless a separate hosting/DNS migration is explicitly planned.

The original cPanel `.htaccess` is backed up privately at `/var/backups/openwebpbx/homepage-20261008/cpanel/original.htaccess`, mode `600`. The deployed file merges the public site's managed rules with the original cPanel-generated PHP blocks. Live verification passed for eight public file hashes, the merged `.htaccess`, canonical redirects, security/cache headers and trusted TLS. Requests for dotfiles and the assets directory return 403; missing files return 404.

The initial actual-domain Chromium checks passed for all six Start shortcut names, search/no-results/Enter navigation, all six original feature dialogs, window controls, persistent light/dark themes and the 390px mobile layout/dialog/FAQ. The 1.0.3 refresh adds a seventh Android feature dialog and an Android download card; local checks cover the new links/dialog and 320px/390px light/dark layouts. The 1.0.3 refresh is now published at the actual domain. All six full GitHub asset downloads matched their SHA-256 values, all eight deployed file hashes matched source, and 18 distinct GitHub link targets returned 200. Actual-domain Chromium checks passed for all seven feature dialogs, Android download/guide links, Start navigation, window controls, theme persistence and 1440px/320px/390px layouts with no horizontal overflow or browser errors/warnings. Existing hosting rules, DNS and mail settings were preserved. All assets loaded and the browser console reported zero warnings/errors. Start search now matches each shortcut's visible name as well as its keywords, including Downloads.

Use the official [cPanel API token guidance](https://docs.cpanel.net/knowledge-base/security/how-to-use-cpanel-api-tokens/), [domain information API](https://api.docs.cpanel.net/specifications/cpanel.openapi/domain-information/domaininfo-single_domain_data) and [file upload API](https://api.docs.cpanel.net/specifications/cpanel.openapi/manage-files/fileman-upload_files).

## Version 1.0.4 publication verification

All seven complete public GitHub downloads matched their local SHA-256 values. The latest signed feed matched the final release envelope. All eight deployed public files matched source; nineteen GitHub targets returned 200. Trusted HTTPS, canonical redirects with query preservation, security headers and private-path denial passed. Actual-domain Chromium passed all eight feature dialogs, Android download/setup links, Start navigation, window controls, theme persistence and 1440/320/390px layouts without overflow or console warnings/errors. Existing cPanel rules, DNS and mail routing were preserved; prior files remain private under `/var/backups/openwebpbx/homepage-1.0.4`.

## Version 1.0.5 publication verification

Published the eight-file static allowlist on 2026-10-09 after all seven complete public GitHub downloads matched the final release hashes and the latest signed feed matched its reviewed envelope. The release tag points to `8c726fe32`. The live catalogue lists Android, Debian 13 and Windows Server 2025 version 1.0.5; Windows 10/11 full-server downloads remain planned.

All eight deployed public files matched source and all nineteen GitHub link targets returned HTTP 200. Trusted HTTPS, canonical redirects with path/query preservation, security headers, dotfile/directory denial and the expected missing-file response passed. Actual-domain Chromium passed all eight feature dialogs, Android APK/setup links, Start search/Downloads navigation, maximize/restore, minimize/taskbar restore, persistent light/dark themes and 1440/320/390px layouts. There was no horizontal overflow and zero browser console errors or warnings. Desktop/light and 320px/dark screenshots were also visually reviewed. The validation browser was closed after testing.

Existing cPanel `.htaccess`, DNS and mail routing were preserved. Previous public files remain private under `/var/backups/openwebpbx/homepage-1.0.5`; deployment and validation evidence is outside source and the web roots.

## Version 1.0.6 publication verification

Published the eight-file static allowlist on 2026-10-09 after all seven complete public GitHub downloads matched the final release hashes and the latest signed feed matched its reviewed envelope. The release tag points to `4f6993e19`. The live catalogue and download links now list Android, Debian 13 and Windows Server 2025 version 1.0.6. The earlier 1.0.5 release is superseded; its assets remain unchanged. Windows 10/11 full-server downloads remain planned, and handset/carrier acceptance limits stay visible.

All eight deployed public files matched source and all nineteen GitHub targets returned HTTP 200. Trusted HTTPS, canonical redirects with path/query preservation, security headers, dotfile/directory denial and the expected missing-file response passed. Actual-domain Chromium passed all eight feature dialogs, Android APK/setup links, Start search/Downloads navigation, maximize/restore, minimize/taskbar restore, persistent light/dark themes and 1440/320/390px layouts. There was no horizontal overflow and zero browser console errors or warnings; the 390px dark dialog was visually reviewed. The validation browser was closed after testing.

Existing cPanel `.htaccess`, DNS and mail routing were preserved. Previous public files remain private under `/var/backups/openwebpbx/homepage-1.0.6`; deployment and verification evidence stays outside source and the web roots.

## Google Play preparation pages — 2026-10-09

Published `privacy.html`, `data-removal.html`, `support.html` and `assets/support.css`; the homepage footer and sitemap link them. The six-file deployment allowlist matched served bytes, with prior files backed up privately under `/var/backups/openwebpbx/homepage-play-preparation-107`. Actual-domain Chromium passed all three pages at 1440/390/320px in light/dark mode with no overflow or console errors/warnings. The 320px dark support page was visually reviewed. The browser was closed. The existing cPanel support-email forwarder is configured; inbox delivery has not been tested.

These pages prepare the Android store submission; they do not announce Google Play approval. Keep the public store link absent until the listing is actually published.


## Version 1.0.7 publication verification

Published the fourteen-file static allowlist on 2026-10-09 after all nine complete public GitHub downloads matched the frozen release hashes and the latest signed feed matched its reviewed envelope. The release tag points to `4075316e5f84ed568dc786518abbfae24ae302ee`. All fourteen served file hashes match source. The catalogue includes the separate Play AAB and submission ZIP alongside the direct APK and both server packages. The public demonstration page serves the reviewed 78-second native-app video; no credentials or customer data are included.

All 36 public links passed. Trusted HTTPS, canonical redirects, private-path denial and video range requests passed. Actual-domain Chromium passed all eight feature dialogs, download links, Start search, window controls and theme persistence. The privacy, removal, support and review pages passed at 1440/390/320px in light/dark mode; the video actually played. There was no horizontal overflow and zero browser console errors or warnings. Desktop/mobile screenshots were visually reviewed and the browser was closed after verification.

Existing cPanel `.htaccess`, DNS and mail routing were preserved. Previous public files remain private under `/var/backups/openwebpbx/homepage-1.0.7`; deployment and verification evidence stays outside source and the web roots.

## Version 1.0.9 publication verification

All eight complete public GitHub downloads matched their local SHA-256 values. Fourteen allowlisted website files matched the deployed HTTPS contents, and 38 links passed. Actual-domain Chromium passed all twelve feature dialogs, download links, desktop controls, Start navigation, persistent themes and 1440/390/320px layouts with zero console errors. The labelled earlier 1.0.7 video played successfully (78 seconds), including HTTP range delivery. Historical Windows 1.0.7 downloads, existing hosting rules, DNS and mail were preserved.

## Version 1.0.10 publication verification

Published the fourteen-file static allowlist after all eight complete public downloads matched their reviewed SHA-256 values. Latest signed metadata is byte-identical to sequence 110. HTTP verification passed fourteen file hashes, 38 links, trusted TLS, canonical redirects and private-path denial. Actual-domain Chromium passed twelve feature dialogs, current Debian/Android links, historical Windows 1.0.7 link, Start/taskbar/window controls, persistent light/dark themes and 1440/390/320px layouts with zero errors or warnings. The clearly labelled historical 1.0.7 video still plays (78 seconds, HTTP range 206). DNS, mail and existing hosting rules were preserved. The HTTPS noindex preview was refreshed with the same fourteen allowlisted files. The native Windows calling client remains a plan; Google Play approval and physical handset qualification remain open.


## Google Play policy URLs — 2026-10-17

- Privacy: https://openwebpbx.com/privacy
- Terms and conditions: https://openwebpbx.com/terms
- Account/data deletion: https://openwebpbx.com/delete

These return public HTML directly with trusted HTTPS. `/privacy.html` and `/data-removal.html` remain available to installed app versions; their canonical URLs use the clean paths. Trailing slashes redirect to the canonical path. The deletion page has a prominent email request link and copyable contact details, does not require installing the app or signing in, and distinguishes account/server-data deletion from disconnecting a device. App and publisher names are OpenWebPBX Free Phone and Open ISP cc. The existing contact-email forwarder is configured; inbox delivery has not been tested.

Deployment updated seven static files and added four rules inside the existing managed `.htaccess` block. All other live hosting rules were preserved exactly; DNS and email configuration were unchanged. Private before/after and HTTPS evidence is in `/var/lib/openwebpbx/play-pages-20261017/`. No APK, AAB, release feed or PBX version changed for this website update. The existing native app's policy links still reach the updated pages.

Live browser verification passed all three pages at 1440/390/320px in light/dark mode (18 layouts), with no overflow or page/console errors. App/publisher names, canonical tags, cross-links, the deletion email URI and request anchor passed. The email link was checked without sending a message. The mobile deletion page was visually reviewed, and the browser was closed.

## EU/POPIA website work — 2026-10-17

The public site now has [company details](https://openwebpbx.com/legal), [cookies/local storage](https://openwebpbx.com/cookies), [privacy requests](https://openwebpbx.com/privacy-rights), [PAIA access](https://openwebpbx.com/paia) and [accessibility assistance](https://openwebpbx.com/accessibility), alongside the existing clean privacy/terms/deletion URLs. Owner-supplied company registration and Leon Whitherall's Information Officer contacts appear in the relevant notices.

Shared `assets/privacy.js` / `assets/privacy.css` provide equally styled accept/reject buttons, initially unticked appearance preference, footer withdrawal, 180-day logical expiry, malformed-record refusal and cross-tab updates. Appearance is no longer read or saved without optional consent. The essential privacy choice is the only persistent choice record required; the public site still has no analytics/ad scripts or HTTP cookies. Clearing/expiry cleanup occurs when the script next checks storage. Browser-blocked storage works in memory, and the text/download pages remain available without JavaScript. Any future purpose or tracker needs a fresh assessment and consent category, rather than reusing appearance consent.

Deployment verified **15 exact public files** and **eight clean routes**, their slash/HTTP/www canonical forms, original HTML compatibility, security headers and denied private/missing paths. Only one existing canonical rule was expanded and one narrow routing rule added; every unrelated original cPanel line is exact. DNS, mail and immutable release/download data were unchanged. Previous hosting state and private evidence are under `/var/lib/openwebpbx/eu-popia-20261017/`.

Actual-domain Chromium passed **95 checks**, including **66 page/width/theme layouts** (eleven pages × 1440/390/320px × light/dark), all consent transitions, malformed/future/expired choice refusal, optional-store gating, blocked-storage and no-JavaScript checks. No warnings/errors, third-party resource requests or HTTP cookies were observed. The mobile banner and dialog were visually reviewed. Static verification resolved **229 local page/asset references**, and both JavaScript syntax checks passed.

See the [legal/privacy audit and primary sources](../docs/website-privacy-compliance.md), [operating procedure](../docs/privacy-operations.md) and [PAIA manual draft](../docs/paia-manual-draft.md). This is not a declaration of complete GDPR/POPIA/EAA compliance: organisation-wide records/manual approval, actual retention/contracts/transfers, mailbox delivery, Information Officer registration and a valid EU representative arrangement where required remain unresolved.

## Android1.0.18 delivery —20October2026

The homepage, Android details/support/demonstration and catalogue now distinguish Android1.0.18 from full Debian1.0.16. Users confirm their registered tenant address; desk-phone settings stay unchanged. The hosted minimum is18. Use the r2 Debian16 feed-compatibility archive and SHA256SUMS-r2; the earlier helper/checksums are explicitly superseded, with their bytes retained. APK/AAB/source/feed bytes are unchanged. Five live files match source;52 actual-domain browser checks/24 light-dark responsive layouts passed, including corrected320px address wrapping. Hosting rules, policy pages, DNS and mail settings were retained.
