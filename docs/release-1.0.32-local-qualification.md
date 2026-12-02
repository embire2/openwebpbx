# Debian 1.0.32 private qualification

The 1.0.32 bundle targets Debian 13 amd64. The application and independent
native services share the 1.0.32 version. The release advances three Hotel
Services features and extends front-desk access and system monitoring.

| Roadmap | Delivered Debian workflow | Isolated evidence |
| --- | --- | --- |
| HOTEL-03 | A checked-in guest can use the room extension to schedule, review and cancel the next wake-up in the configured room time zone. | Actual authenticated FreeSWITCH calls carried the menu audio and RFC2833 digits. The tests covered invalid time, a real schedule/review/cancel sequence and an empty room refusal. |
| HOTEL-04 | A permitted housekeeping extension can select a room and confirm its status. | Real SIP calls proved permission denial, confirmed a Dirty update and left the same room number in the other PBX unchanged. |
| HOTEL-05 | Reception or an approved room phone can record minibar items. The hotel system retrieves pending charges with stable event IDs and acknowledges posting. | 46 PostgreSQL checks, the actual connector over trusted test HTTPS and a durable ledger proved that a lost acknowledgement did not produce a second posting. PostgreSQL dump and restore preserved all three minibar tables and foreign keys. |
| HOTEL-09 | Receptionists search rooms and manage stays. Housekeeping changes the status of assigned rooms. Room changes, stale requests and moves have explicit checks. | 40 isolated PostgreSQL checks cover roles, repeated requests, tenant and department isolation, audit, wake-ups and stay identity during an application rollback. |
| REPORT-06 | Phone Health shows Core, observer, HTTPS, storage and backup checks. The dashboard displays critical checks, and the export carries scoped health results. Provider recovery preserves the original failure and safe code. | 23 condition checks, 13 PostgreSQL provider observation checks, 20 installer schema checks and 42 Chromium tests across six layouts. |

The combined database migration ran twice on an isolated schema derived from
the 1.0.31 installation structure, with synthetic data in the feature checks.
Full backup testing reproduced the upgraded schema and confirmed that legacy
scheduled wake-ups were cancelled safely after a full restore.

The native phone test also delivered exactly one scheduled wake-up to the
current stay. It cancelled a previous stay’s pending call before any SIP
INVITE. Two completed minibar calls with the same receipt created one charge.
The first maximum-length keypad test saved the charge and played three
unnecessary invalid-entry prompts. The correction passed a repeat with
a 10-digit room, 4-digit item, 2-digit quantity and 8-digit receipt, each
terminated by #. The accepted run played zero invalid-entry prompts.

The hosted check corrected a shared header variable in Hotel phone settings
and verified that the selected PBX uses the right certificate on a shared
portal. The package also schedules the phone monitor from timer activation and
30 seconds after each run exits. Hosted scans resumed after the prior timer
had stopped scheduling.

The hosted gateway response history uses the enabled FreeSWITCH observer.
System status, readiness, certificates, storage and backup checks also run
on clean installations.

The hotel dial codes are opt-in per PBX. The minibar integration uses its
documented HTTPS connector contract. Hardware and vendor PMS acceptance and
Windows package qualification remain separate roadmap items.

[Standalone setup](installing-1.0.32.md) · [Hotel Services](callbacks-and-hotels.md) ·
[Minibar connector](hotel-minibar.md) · [System checks](phone-health.md#system-checks-on-debian)
