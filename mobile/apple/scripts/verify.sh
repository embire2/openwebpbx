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
build_options=(-project "$scheme.xcodeproj" -scheme "$scheme" -configuration "$configuration"
    -derivedDataPath "$derived" "${package_options[@]}")
if [[ "$1" == iphone-simulator && "$mode" == --launch ]]; then
    run_timed() {
        python3 - "$@" <<'PY'
import os
import signal
import subprocess
import sys

seconds, *command = sys.argv[1:]
process = subprocess.Popen(command, start_new_session=True)
try:
    status = process.wait(timeout=int(seconds))
except subprocess.TimeoutExpired:
    print(f"{command[0]} exceeded its {seconds}-second timeout.", flush=True, file=sys.stderr)
    for sig in (signal.SIGTERM, signal.SIGKILL):
        try:
            os.killpg(process.pid, sig)
        except ProcessLookupError:
            break
        except PermissionError:
            try:
                process.send_signal(sig)
            except (PermissionError, ProcessLookupError):
                break
        try:
            process.wait(timeout=5)
            break
        except subprocess.TimeoutExpired:
            continue
    status = 124
raise SystemExit(status)
PY
    }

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
    watchdog_pid=
    hosts_marker="openwebpbx-ui-$simulator"
    cleanup() {
        if [[ -n "$watchdog_pid" ]]; then
            kill "$watchdog_pid" 2>/dev/null || true
            wait "$watchdog_pid" 2>/dev/null || true
        fi
        run_timed 30 xcrun simctl shutdown "$simulator" >/dev/null 2>&1 || true
        run_timed 30 xcrun simctl delete "$simulator" >/dev/null 2>&1 || true
        if [[ -n "$fixture_state" ]]; then
            python3 "$fixture" --state-dir "$fixture_state" stop >/dev/null 2>&1 || true
            if [[ -f "$fixture_state/server.log" ]]; then
                grep -E '^Fixture request (GET|POST) [a-z_]+ [1-5][0-9]{2}$' "$fixture_state/server.log" | tail -n 40 || true
            fi
            if grep -Fq " # $hosts_marker" /etc/hosts; then
                sudo -n sed -i '' "/# $hosts_marker\$/d" /etc/hosts
                sudo -n dscacheutil -flushcache
            fi
        fi
    }
    trap cleanup EXIT

    test_options=("${build_options[@]}" -destination "platform=iOS Simulator,id=$simulator"
        -parallel-testing-enabled NO CODE_SIGN_IDENTITY=-)
    printf 'Compiling the native iPhone simulator app and XCTest bundle.\n'
    run_timed 750 xcodebuild "${test_options[@]}" build-for-testing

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
    run_timed 30 xcrun simctl boot "$simulator"
    run_timed 600 xcrun simctl bootstatus "$simulator" -b
    if [[ -n "$fixture_state" ]]; then
        xcrun simctl keychain "$simulator" add-root-cert "$fixture_state/ca.pem"
        export TEST_RUNNER_OPENWEB_PBX_UI_FIXTURE=1
        printf 'Synthetic fixture is ready for XCTest.\n'
    fi
    printf 'Running the native iPhone onboarding tests.\n'
    if [[ -n "$fixture_state" ]]; then
        test_timeout=600
        if [[ ${OPENWEB_PBX_UI_POSITIVE_ONLY:-0} == 1 ]]; then
            test_timeout=1200
            test_options+=("-only-testing:OpenWebPBXiPhoneUITests/OnboardingTests/testSyntheticEnrollmentAndPersonalToolsSurviveRelaunch")
        fi
        test_log="$fixture_state/xcode-test.log"
        : > "$test_log"
        python3 scripts/sample-simulator-recents.py "$simulator" "$test_log" "$test_timeout" &
        watchdog_pid=$!
        run_timed "$test_timeout" xcodebuild "${test_options[@]}" test-without-building 2>&1 | tee "$test_log"
    else
        run_timed 600 xcodebuild "${test_options[@]}" test-without-building
    fi
else
    xcodebuild "${build_options[@]}" -destination "$destination" CODE_SIGNING_ALLOWED=NO build
fi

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
