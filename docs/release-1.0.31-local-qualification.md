# Debian 1.0.31 qualification

Hosted Main received 1.0.31 on 29 November 2026. The handover kept the
existing FreeSWITCH, nginx, PHP-FPM, PostgreSQL, SSH and Fail2Ban process
generations. It took 18.25 seconds in an idle calling window. All eight
registrations present before the change survived and 24 protected table
snapshots matched. The new seat tier is an optional package classification.
Existing allocations, orders and call policy remain in place.

## Hosted acceptance

The running native Core health check returned 1.0.31 and the running
updater uses slot 1.0.31. All 584 deployed payload hashes matched the sealed
candidate including the two native services and API documentation. The
previous Core, updater slot, web files and tools are retained for recovery.

The authenticated Dashboard opened the key form with the current PBX
selected. A temporary read-only key passed 15 feature reads at each
origin. Both origins rejected a write with that key, another PBX target
and the key after its revocation. The public reference describes 213
paths and the tenant reference covers its 132 scoped paths.

- [Public API reference](https://openwebpbx.com/api-docs)
- [Hosted tenant reference](https://call.openweb.co.za/api-docs)
- [Team Admin and key creation](reseller-api-v2.md#team-phone-administration)
- [Extension settings and example requests](team-pbx-settings-api.md)

## Isolated acceptance

| Check | Result |
| --- | --- |
| Team Admin eligibility, requests, approval, cancellation and exact seat preservation | 33 PostgreSQL and form assertions passed. |
| Narrow extension settings, native rows and preservation after validation errors | 30 PostgreSQL assertions passed. |
| PBX API scope, contacts, history, meeting calendar and ownership | 133 PostgreSQL assertions passed. |
| Personal and department routing, meeting and actual recording bytes | 193 API assertions passed. |
| Conference lifecycle and room authorization | 56 meeting assertions passed. |
| Existing routing and automatic status reason cases | 325 Lua assertions passed. |
| OpenAPI contracts and supplied request examples | 352 validations passed. |
| Legacy and current PostgreSQL recovery | 13 assertions passed. The legacy plan and allowance rows were preserved. Current approved and cancelled history was preserved, and pending requests were cancelled without replay. |

Team Admin is a hosted commercial enrollment at USD 10 monthly plus
seats. The instance operator arranges billing before approving. No
customers were enrolled and no amounts were collected during release
verification. Hosted Main has no existing plan classified as Standard or
Premium Team. Assign an eligible plan before requesting the add-on.

Verification covered API workflows, deployment and calling state
preservation. Fresh physical calls and hardware audio were outside this
pass.

## Complete installer

The original test archive for Debian 13 amd64 is
`openwebpbx-1.0.31-debian13-amd64.tar.gz` (489,048,971 bytes).
The installer includes PostgreSQL setup, the PBX engine, the web application,
native services and the updater.

- Tested build source `ec29cacc52d8b3f07cb89b65012feae5d75b7697`
- Public runtime source `9d982003812fcd1b0b9b77434b9a00e78be0c96e` and [`debian-v1.0.31` source tag](https://github.com/embire2/openwebpbx/tree/debian-v1.0.31)
- SHA-256 `2bf7dc4c6c3a9a841a720550a09700c78798c5b451eee0a2800823cb181f681a`
- 12,293 verified manifest entries and 4,915 system voice files
- 6,431 exact matches against source files or native builds

The original archive passed content and standalone installer contract checks.
The new PostgreSQL migration and recovery hooks passed isolated tests.

### Fresh installation

The original archive completed installation on a clean, isolated Debian 13 amd64 guest in 1,681 seconds. The installer created PostgreSQL, applied the Team Admin and narration schemas and started all six expected services. The generated administrator signed in over trusted local HTTPS and Software Updates showed version 1.0.31. 29 installed application and native hashes matched the archive, along with all 4,915 system voice hashes and the voice pack marker. The guest reached the normal managed-registration gate and powered off cleanly. The lab batched voice-copy flushes, issued filesystem barriers and verified the final voice pack marker. This isolated test used local certificates and loopback networking. Externally managed DNS, email verification, public certificate issuance and carrier calling are separate checks.

### Public archive

The published archive is **489,051,073 bytes**, SHA-256 `4cdcf231d6936a4c2f6da34de0d25ba0e7c1f4b9b848bf27c940696c79841174`. The 12,290 unchanged manifest entries include all installer and runtime files. The public edition substitutes the installation guide and two historical qualification documents to remove private operational details. Its manifest was regenerated and fully verified.

### Signed upgrade

An isolated Debian 13 amd64 guest completed a direct signed update from
**1.0.27 to 1.0.31** using the normal administrator **Update Now** action.
The guest started from the verified installed 1.0.27 recovery state. The
normal worker verified and installed the published 489,051,073-byte
archive with SHA-256 `4cdcf231d6936a4c2f6da34de0d25ba0e7c1f4b9b848bf27c940696c79841174`.

All six services were active after the update. The recovery journal
finalized and 11 protected database comparisons matched.
The temporary local test transport was removed after verification.

The worker resumed an interrupted download from its saved partial file. A later attempt timed out at Core startup under test-host storage pressure. The updater restored 1.0.27, cleared maintenance mode and preserved the protected data. The successful retry reused the verified archive with additional guest cache headroom and a bounded pre-start cache routine. The isolated run also batched scoped bulk file flushes. The stock signature, health and PostgreSQL durability checks remained in place.

The public channel admits compatible installed Debian versions from
**1.0.27**. The tested starting version for this release was **1.0.27**.
Publisher sequence `1796066143` identifies the public offer.
The public package and checksum remain the same as the standalone download.

[Signed channel release](https://github.com/embire2/openwebpbx/releases/tag/debian-update-v1.0.31) ·
[Published Debian offer](https://github.com/embire2/openwebpbx/releases/download/debian-update-v1.0.31/debian-update-manifest.json) ·
[Updates and recovery](updates.md)

[Release](https://github.com/embire2/openwebpbx/releases/tag/debian-v1.0.31) · [Installation guide](installing-1.0.31.md)
