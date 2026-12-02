# Hotel phone menus

A PBX administrator can open **Hotel Services → Phone settings** and select two unused phone codes in the `*88xxx` range. The three trailing digits are chosen by the administrator. A blank code turns off that menu. Codes start disabled for existing and new PBXs. A saved code cannot duplicate a known local or emergency number, the other hotel menu, or a provider’s configured star prefix.

## Guest wake-up calls

From a checked-in room phone, dial the guest wake-up code. Press **1** to set the next wake-up, **2** to hear the scheduled time or **3** to cancel it. The menu reads the local day and four 24-hour digits, then asks for confirmation before saving or cancelling. For example, enter **0730** for 7:30 in the morning. If that time has passed in the PBX’s timezone, the next occurrence is tomorrow. The menu refuses a time skipped by a clock change and uses the later occurrence when the clock repeats an hour.

The phone can view or cancel the current stay’s active wake-up. A call already ringing or in progress cannot be cancelled through the menu. Guests first cancel an existing schedule to choose a new time. The reception team can see the request in **Wake-up Calls**. The existing call worker delivers the schedule to the eligible room phone and asks the guest to press **1** to acknowledge.

## Housekeeping

In **Phone settings**, the PBX administrator selects the staff extensions that can update housekeeping. Use a designated staff phone to dial the housekeeping code. Enter the room phone extension, then press **#**. Select **1** for Clean, **2** for Dirty, **3** for Inspected or **4** for Maintenance. Listen to the room and status before confirming. If minibar is available for the current stay and the hotel has configured phone item codes, **5** opens minibar entry.

A room phone cannot act as a housekeeping phone. A staff phone is authorized for the rooms in its own PBX. The web receptionist and housekeeping roles have their own department access. Both web and phone changes appear in hotel activity, and each change made by phone records the staff extension.

## Recovery

Full-instance encrypted backups include the hotel settings, room records, activity and wake-up requests. A full restore cancels recovered outstanding wake-up calls so the reception team can review and reschedule them before the worker resumes. Restoring an older full backup installs the hotel schemas with both phone codes disabled until the administrator configures them.

Tenant configuration backups preserve the running instance’s hotel records and phone authorization. Current room and job activity remains on the running instance during tenant-only restore.
