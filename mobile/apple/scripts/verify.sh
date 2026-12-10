#!/bin/bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

case "${1:-}" in
    iphone-simulator)
        spec=project-ios.yml
        scheme=OpenWebPBXiPhone
        destination='generic/platform=iOS Simulator'
        configuration=Debug
        product_dir=Debug-iphonesimulator
        info_suffix=Info.plist
        ;;
    iphone-device)
        spec=project-ios.yml
        scheme=OpenWebPBXiPhone
        destination='generic/platform=iOS'
        configuration=Release
        product_dir=Release-iphoneos
        info_suffix=Info.plist
        ;;
    mac)
        spec=project-macos.yml
        scheme=OpenWebPBXMac
        destination='generic/platform=macOS'
        configuration=Release
        product_dir=Release
        info_suffix=Contents/Info.plist
        ;;
    *)
        printf 'Usage: %s {iphone-simulator|iphone-device|mac} [--launch]\n' "$0" >&2
        exit 2
        ;;
esac

if [[ $# -gt 2 || ( $# -eq 2 && $2 != --launch ) || ( "${1}" == iphone-device && $# -eq 2 ) ]]; then
    printf 'Use --launch on a clean test Mac for the simulator or mac build only.\n' >&2
    exit 2
fi

xcodegen generate --spec "$spec"
expected_version=$(xcodegen dump --spec "$spec" --type json | python3 -c '
import json
import sys
print(json.load(sys.stdin)["settings"]["MARKETING_VERSION"])
')
derived="DerivedData/$1"
verification=(CODE_SIGNING_ALLOWED=NO build)
if [[ "$1" == iphone-simulator && ${2:-} == --launch ]]; then
    runtime=$(xcrun simctl list runtimes --json | python3 -c '
import json
import sys

runtimes = [r for r in json.load(sys.stdin)["runtimes"]
            if r["isAvailable"] and r["identifier"].startswith("com.apple.CoreSimulator.SimRuntime.iOS-")]
if not runtimes:
    raise SystemExit("Install an iOS simulator runtime in Xcode.")
latest = max(runtimes, key=lambda r: [int(part) for part in r["version"].split(".")])
print(latest["identifier"])
')
    simulator=$(xcrun simctl create "OpenWebPBX onboarding" "com.apple.CoreSimulator.SimDeviceType.iPhone-16" "$runtime")
    cleanup() {
        xcrun simctl shutdown "$simulator" >/dev/null 2>&1 || true
        xcrun simctl delete "$simulator" >/dev/null 2>&1 || true
    }
    trap cleanup EXIT

    xcrun simctl boot "$simulator"
    xcrun simctl bootstatus "$simulator" -b
    destination="platform=iOS Simulator,id=$simulator"
    verification=(-parallel-testing-enabled NO CODE_SIGN_IDENTITY=- test)
fi

xcodebuild -project "$scheme.xcodeproj" -scheme "$scheme" \
    -configuration "$configuration" -destination "$destination" \
    -derivedDataPath "$derived" "${verification[@]}"

app_path="$PWD/$derived/Build/Products/$product_dir/OpenWebPBX.app"
info="$app_path/$info_suffix"
bundle_id=$(/usr/libexec/PlistBuddy -c "Print CFBundleIdentifier" "$info")
version=$(/usr/libexec/PlistBuddy -c "Print CFBundleShortVersionString" "$info")
[[ "$version" == "$expected_version" ]]
if [[ "$1" == mac ]]; then
    executable=$(/usr/libexec/PlistBuddy -c "Print CFBundleExecutable" "$info")
    xcrun lipo -verify_arch arm64 x86_64 "$app_path/Contents/MacOS/$executable"
fi
printf 'Verified bundle %s (%s)\n' "$bundle_id" "$version"

if [[ "$1" == mac && ${2:-} == --launch ]]; then
    python3 - "$app_path/Contents/MacOS/$executable" <<'PY'
import subprocess
import sys

app = subprocess.Popen([sys.argv[1]])
try:
    status = app.wait(timeout=5)
except subprocess.TimeoutExpired:
    app.terminate()
    try:
        app.wait(timeout=10)
    except subprocess.TimeoutExpired:
        app.kill()
        app.wait(timeout=10)
    print("OpenWebPBX macOS process remained running after startup.")
else:
    raise SystemExit(f"OpenWebPBX exited during startup with status {status}.")
PY
fi
