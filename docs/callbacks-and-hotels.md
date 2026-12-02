# Queue callbacks and Hotel Services

## Queue callbacks

Open **Admin → Call Handling → Call Queues**, select a queue and choose a callback option:

- **Off**: callers keep waiting or reach the queue's usual timeout destination.
- **Caller requests a callback**: the caller presses 2 while waiting.
- **Offer after waiting**: after the selected time, the caller can press 2 for a callback or 1 to continue waiting.
- **Automatic after waiting**: after the selected time, save the request and end the waiting call.

Set the waiting time, attempt limit and any prefix required by your outgoing rules. Outside callbacks need a working enabled provider, a valid caller number and an outgoing rule that permits that number for the selected agent. A number supplied by an outside caller cannot be used to call an internal extension or feature code.

The background service calls an available, registered agent first. After the agent answers, it calls the waiting caller and connects the two. It respects office hours, agent status, wrap-up time and recording settings. Requests survive a service restart. Interrupted attempts are checked against active calls before retrying. Repeated requests for the same queue and number are combined while a request is active.

Open **Queue Callbacks** to see results, cancel a waiting request or retry a failed one. Calls already connected are not disconnected by the Cancel button. Attempts are bounded; a request expires after one day. Waiting for office hours or an available agent does not consume an attempt.

Live waiting calls have priority over callbacks. This release does not preserve a callback's exact position among live queue callers. Provider route failover and outside carrier calling require further tests; this release's callback audio checks used internal test phones.

## Hotel Services

Open **Admin → Hotel Services** to set up rooms. Create a user for each room phone, choose **Add Room**, then select the phone and enter the room name.

In **Staff Access**, assign **Receptionist** or **Housekeeping** to an enabled staff extension in the hotel department. Staff sign in with their own account and select **My PBX → Hotel Services**. Assign every department of a shared room to the staff member before delegating that room. The room board searches by room name or extension and filters by room status.

- **Receptionist** can find guests, check them in or out, correct the guest name, move the current guest to a vacant room and manage wake-up requests. A move keeps the stay identity and a waiting wake-up follows it. Wait for any in-progress wake-up call to end before moving or checking the room out.
- **Housekeeping** sees room names, extensions, occupancy and cleaning status. Choose **Clean**, **Dirty**, **Inspected** or **Maintenance** and save the room status. Guest names, Do Not Disturb and wake-up requests are reserved for reception.
- **Recent Activity** shows authorized room changes with the time and staff account. A stale room or wake-up form needs a refresh after another operator changes the record.

Checking a room in or out clears voicemail indexes and the active greeting, and retires the existing room voicemail password. Checking out cancels pending wake-up requests and marks the room Dirty. A room move clears the indexes and active greetings for both rooms. Existing audio stays in private storage under the operator's retention policy.

Vacant rooms cannot place outside calls or use voicemail. Internal calling remains available. **Do Not Disturb** sends calls to voicemail while the room is occupied.

Schedule a **Wake-up Call** with the room's date, time and timezone. Guests hear the announcement and press 1 to confirm. Unanswered or unconfirmed calls are retried up to three times during the delivery window. **Wake-up Calls** lists the result and permits retry or cancellation for the current stay.

## Operations

The .NET service binds its readiness endpoint to `127.0.0.1:8087` only. It uses the existing PBX database and local call engine. On Debian its service name is `openwebpbx`; on Windows it is `OpenWebPBX`. The web application's authentication, tenant checks and form tokens protect all administration actions.

The private service configuration is `/etc/openwebpbx/runtime.json` on Debian and `%ProgramData%\OpenWebPBX\runtime.json` on Windows. Installer-generated configuration contains secrets and must not be copied into the web directory or public repository.
