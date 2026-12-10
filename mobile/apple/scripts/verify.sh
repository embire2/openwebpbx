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
        printf 'Usage: %s {iphone-simulator|iphone-device|mac} [--prepare|--launch]\n' "$0" >&2
        exit 2
        ;;
esac

mode=${2:-}
if [[ $# -gt 2 || ( -n "$mode" && "$mode" != --prepare && "$mode" != --launch ) || ( "$1" == iphone-device && "$mode" == --launch ) ]]; then
    printf 'Use --launch on a clean test Mac for the simulator or mac build only.\n' >&2
    exit 2
fi

derived="$PWD/DerivedData/$1"
package_platform=ios
if [[ "$1" == mac ]]; then package_platform=macos; fi
packages="$PWD/DerivedData/SourcePackages/$package_platform"
if [[ "$mode" == --prepare || ${OPENWEB_PBX_USE_PREPARED_PROJECT:-0} != 1 ]]; then
    xcodegen generate --spec "$spec"
fi
if [[ "$mode" == --prepare ]]; then
    GIT_TERMINAL_PROMPT=0 xcodebuild -resolvePackageDependencies -scmProvider system \
        -project "$scheme.xcodeproj" -scheme "$scheme" -derivedDataPath "$derived" \
        -clonedSourcePackagesDirPath "$packages"
    exit 0
fi

expected_version=$(xcodegen dump --spec "$spec" --type json | python3 -c '
import json
import sys
print(json.load(sys.stdin)["settings"]["MARKETING_VERSION"])
')
package_options=(-clonedSourcePackagesDirPath "$packages")
if [[ ${OPENWEB_PBX_USE_PREPARED_PROJECT:-0} == 1 ]]; then
    package_options+=(-disableAutomaticPackageResolution)
fi
verification=(CODE_SIGNING_ALLOWED=NO build)
if [[ "$1" == iphone-simulator && "$mode" == --launch ]]; then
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
    fixture=Tests/AccountTLS/fixture.py
    fixture_state=
    hosts_marker="openwebpbx-ui-$simulator"
    cleanup() {
        xcrun simctl shutdown "$simulator" >/dev/null 2>&1 || true
        xcrun simctl delete "$simulator" >/dev/null 2>&1 || true
        if [[ -n "$fixture_state" ]]; then
            python3 "$fixture" --state-dir "$fixture_state" stop >/dev/null 2>&1 || true
            if grep -Fq " # $hosts_marker" /etc/hosts; then
                sudo -n sed -i '' "/# $hosts_marker\$/d" /etc/hosts
                sudo -n dscacheutil -flushcache
            fi
        fi
    }
    trap cleanup EXIT

    if [[ ${OPENWEB_PBX_UI_FIXTURE:-0} == 1 ]]; then
        printf 'Starting local synthetic PBX fixture.\n'
        fixture_state=$(mktemp -d "${TMPDIR:-/tmp}/openwebpbx-ui.XXXXXX")
        python3 "$fixture" --state-dir "$fixture_state" prepare
        sudo -n "$(command -v python3)" "$fixture" --state-dir "$fixture_state" start
        python3 "$fixture" hosts | sed "s/\$/ # $hosts_marker/" | sudo -n tee -a /etc/hosts >/dev/null
        sudo -n dscacheutil -flushcache
        python3 "$fixture" dns-check
        python3 "$fixture" --state-dir "$fixture_state" verify
    fi
    printf 'Booting disposable iPhone simulator.\n'
    xcrun simctl boot "$simulator"
    xcrun simctl bootstatus "$simulator" -b
    if [[ -n "$fixture_state" ]]; then
        xcrun simctl keychain "$simulator" add-root-cert "$fixture_state/ca.pem"
        export TEST_RUNNER_OPENWEB_PBX_UI_FIXTURE=1
        printf 'Synthetic fixture is ready for XCTest.\n'
    fi
    destination="platform=iOS Simulator,id=$simulator"
    verification=(-parallel-testing-enabled NO CODE_SIGN_IDENTITY=- test)
fi

xcodebuild -project "$scheme.xcodeproj" -scheme "$scheme" \
    -configuration "$configuration" -destination "$destination" \
    -derivedDataPath "$derived" "${package_options[@]}" "${verification[@]}"

app_path="$derived/Build/Products/$product_dir/OpenWebPBX.app"
info="$app_path/$info_suffix"
bundle_id=$(/usr/libexec/PlistBuddy -c "Print CFBundleIdentifier" "$info")
version=$(/usr/libexec/PlistBuddy -c "Print CFBundleShortVersionString" "$info")
[[ "$version" == "$expected_version" ]]
if [[ "$1" == mac ]]; then
    executable=$(/usr/libexec/PlistBuddy -c "Print CFBundleExecutable" "$info")
    xcrun lipo "$app_path/Contents/MacOS/$executable" -verify_arch arm64 x86_64
    xcrun lipo "$app_path/Contents/Frameworks/libhidapi.0.dylib" -verify_arch arm64 x86_64
fi
printf 'Verified bundle %s (%s)\n' "$bundle_id" "$version"

if [[ "$1" == mac && "$mode" == --launch ]]; then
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
