# Build OpenWebPBX Free Phone 1.0.0 for Apple

The iPhone target requires iOS 17 or later. The native Mac target requires macOS 14 or later. Both compile the SwiftUI application, OpenWeb account client and native Linphone calling engine from the same sources. The two Xcode projects pin the distinct platform distributions of Linphone SDK 5.5.23 to their release commits. [Linphone SDK documentation](https://www.linphone.org/en/download/)

## Build and launch on a Mac

1. Install Xcode 26 or later and install an iOS Simulator runtime from Xcode settings. Use the stable SDK required by App Store Connect when preparing an upload. [Apple submission requirements](https://developer.apple.com/app-store/submitting/)
2. Install XcodeGen and generate both projects from the repository checkout.

   ```sh
   brew install xcodegen
   cd mobile/apple
   xcodegen generate --spec project-ios.yml
   xcodegen generate --spec project-macos.yml
   ```

3. Open `OpenWebPBXiPhone.xcodeproj` or `OpenWebPBXMac.xcodeproj`. Select the matching scheme and your simulator or Mac, then choose **Run**. For a connected iPhone, select your team in **Signing & Capabilities**. The iPhone bundle ID is `com.openweb.pbx` and the Mac bundle ID is `com.openweb.pbx.macos`. If the iPhone ID belongs to an existing Apple developer team, use that team for release signing. A development-only bundle ID can be used for an isolated build. [Running on a device](https://developer.apple.com/documentation/xcode/running-your-app-on-simulated-or-physical-devices)
4. Use an isolated OpenWeb account for provisioning and calls. The Apple profile accepts `openweb.openwebpbx.com` only. It uses the OpenWeb welcome QR or `.openwebpbx` attachment. Signed device testing needs the matching server admission capability. Keep real credentials and setup files out of CI and source control.

The same build checks are available with these commands from the repository root.

```sh
mobile/apple/scripts/verify.sh iphone-simulator
mobile/apple/scripts/verify.sh iphone-device
mobile/apple/scripts/verify.sh mac
```

Add `--launch` to the simulator or Mac command on a clean test host to check process startup. The simulator check creates and removes its own test device. The GitHub Actions workflow checks OpenWeb-only provisioning against synthetic fixtures, runs three unsigned builds, then checks startup for the simulator and Mac builds. The iPhone device job compiles the release target for arm64. The Mac job checks for both arm64 and x86_64 slices. Use a signed build for a real iPhone and for Keychain enrollment qualification on Mac.

## Affordable testing

| Option | Cost and use |
| --- | --- |
| GitHub Actions | Standard macOS runners are free for public repositories. Start with the `macos-26` workflow to build both targets and launch the apps on a Mac and in the iPhone simulator. [Billing](https://docs.github.com/en/actions/concepts/billing-and-usage) · [Runner software](https://github.com/actions/runner-images/blob/main/images/macos/macos-26-arm64-Readme.md) |
| Scaleway Mac mini | SSH and VNC access. The M1 is €0.11/hour with a 24-hour lease minimum, or €2.64 before tax. The M4 with 16 GB RAM is €0.22/hour, or €5.28 for 24 hours. The M4 is the better fit for interactive Xcode and simulator testing. Choose a macOS image with a compatible Xcode. [Rates](https://www.scaleway.com/en/pricing/apple-silicon/) · [Connecting](https://www.scaleway.com/en/docs/apple-silicon/quickstart/) |
| MacStadium open-source program | Approved open-source projects can receive a hosted Mac mini. The provider has a waitlist and eligibility terms covering commercial funding and paid versions. [Program](https://macstadium.com/company/opensource) |

Use a physical iPhone and a Mac with a camera and microphone for the final media and device tests. Xcode Personal Team signing can install a development build on your own iPhone. TestFlight and App Store distribution use the Apple Developer Program, which Apple lists at US$99 per year or the local equivalent. Eligible registered organizations can check Apple’s fee-waiver criteria. [Account options](https://developer.apple.com/help/account/basics/about-your-developer-account) · [Membership](https://developer.apple.com/programs/whats-included/) · [Fee waivers](https://developer.apple.com/help/account/membership/fee-waivers/)

## Device acceptance

- Install with a clean Keychain. Sign in manually, scan a reusable OpenWeb QR, and open the same configuration attachment from Files or Finder. Verify rejection of a setup file for a different tenant.
- Make and receive calls between the iPhone, Mac and a third extension. Check two-way sound, hold music and resume, DTMF, audio routing, transfer, and Add Call followed by a conference merge. Test video in both directions with real cameras.
- Verify voicemail, contacts, call history, and password changes against the isolated account. Restart and confirm the signed-in phone recovers without re-enrollment.
- Recheck calling after Wi-Fi changes and after the Mac sleeps. On iPhone, verify active audio continues when the screen locks and verify that incoming calls surface correctly while the SIP session is available.
- Qualify reliable incoming calls on a suspended iPhone separately after adding APNs VoIP delivery to the PBX. The production APNs topic for the chosen iPhone identifier would be `com.openweb.pbx.voip`. Apple requires PushKit calls to be reported to CallKit. [Apple PushKit requirements](https://developer.apple.com/documentation/pushkit/responding-to-voip-notifications-from-pushkit)

CI produces unsigned validation builds. Before distributing, run the privacy report for both archives, review the Linphone licenses and corresponding source for the planned distribution channel, then sign with the project’s Apple team. [Apple privacy manifests](https://developer.apple.com/documentation/bundleresources/privacy-manifest-files) · [Linphone SDK licensing](https://www.linphone.org/en/liblinphone-voip-sdk/)
