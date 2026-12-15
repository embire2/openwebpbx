# Roll out an OpenWebPBX Free Phone update on Google Play

Use the existing **OpenWebPBX Free Phone** listing with package ID
`com.openweb.pbx`. On 15 December 2026 the signed-out public listing exposed
version 1.0.15 in South Africa, the UK and the US. The listing metadata and the
version offered to a particular device can differ.
[OpenWebPBX Free Phone on Play](https://play.google.com/store/apps/details?id=com.openweb.pbx&hl=en&gl=ZA)

1. In Play Console, select **Test and release → Production → Releases**. Find
   the active bundle by version code. OpenWebPBX 1.0.20 is code **121**, and
   1.0.21 is code **122**. If the intended bundle is only on a testing track,
   create a production release and use **Add from library** to select it.
   [Google's release procedure](https://support.google.com/googleplay/android-developer/answer/9859348)
2. Open **Publishing overview**. Send changes for review if needed. When
   managed publishing holds approved changes under **Changes ready to publish**,
   select **Publish changes** and confirm.
   [Managed publishing](https://support.google.com/googleplay/android-developer/answer/9859654)
3. Open the active production release. If the rollout is staged, select
   **Manage rollout → Update rollout**, set it to **100%** and confirm. Check
   **Production → Countries/regions** and the bundle's supported devices.
   Availability follows the Play account country and the supported device list.
   [Staged rollouts](https://support.google.com/googleplay/android-developer/answer/6346149) ·
   [Country availability](https://support.google.com/googleplay/android-developer/answer/7550024) ·
   [App bundle explorer](https://support.google.com/googleplay/android-developer/answer/9844279)
4. Allow a few hours after publication. Open the direct listing on a compatible
   Android phone using a regular Play account outside testing tracks, then
   verify the update and check the installed version. If a full production
   rollout still shows the old version, open Play Console Help with the
   package ID, version code, publication time, Play country and device model.
   [Publishing troubleshooting](https://support.google.com/googleplay/android-developer/answer/9061737)

## Prompt existing users to update

After the intended bundle is available in production, open **Test and release
→ Latest releases and bundles → App bundle explorer → Recovery tools → Prompt
users to update**. Select the older versions, choose **All users on the selected
app version**, and select **Initiate prompt**. Eligible users see the prompt
on their next cold launch. They can dismiss it. Use the **Recovery** tab to
monitor progress. This feature requires an eligible Play-signed Android App
Bundle and a newer compatible release in the applicable tracks.
[Play recovery tools](https://support.google.com/googleplay/android-developer/answer/13812041)

A 100% rollout makes the update available to eligible users. Google Play manages
installation timing through each user's settings. A user can tap **Update**
on the listing or use **⋮ → Enable auto update** for this app.
[Android update settings](https://support.google.com/googleplay/answer/113412)
