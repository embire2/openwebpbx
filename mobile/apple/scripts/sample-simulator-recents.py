#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Sample only the disposable simulator app after a stalled XCTest transition."""
import argparse
import os
from pathlib import Path
import plistlib
import re
import subprocess
import tempfile
import time


BUNDLE = "com.openweb.pbx"
STALL_SECONDS = 25
THREAD = re.compile(r"^\s+\d+\s+Thread_")
FRAME = re.compile(r"^[ +!|:.\-]*\d+\s+([^/\\\[\x00-\x1f]{1,180}?)\s+\(in ([\w.+-]+)\)")


def app_pid(simulator):
    location = subprocess.run(
        ["xcrun", "simctl", "get_app_container", simulator, BUNDLE, "app"],
        check=True, capture_output=True, text=True, timeout=8,
    ).stdout.strip()
    bundle = Path(location).resolve(strict=True)
    with (bundle / "Info.plist").open("rb") as info_file:
        info = plistlib.load(info_file)
    executable = (bundle / info["CFBundleExecutable"]).resolve(strict=True)
    if info.get("CFBundleIdentifier") != BUNDLE or executable.parent != bundle:
        return None
    processes = subprocess.run(
        ["/bin/ps", "-axww", "-o", "uid=", "-o", "pid=", "-o", "command="],
        check=True, capture_output=True, text=True, timeout=5,
    ).stdout.splitlines()
    expected = str(executable)
    matching = []
    for line in processes:
        fields = line.split(None, 2)
        if len(fields) == 3:
            uid, pid, command = fields
            if uid == str(os.getuid()) and (command == expected or command.startswith(expected + " ")):
                matching.append(pid)
    return matching[0] if len(matching) == 1 else None


def print_main_thread(report):
    active = False
    frames = []
    for line in report.splitlines():
        if THREAD.match(line):
            if active:
                break
            active = "com.apple.main-thread" in line
        if active and (frame := FRAME.match(line)):
            function, image = frame.groups()
            frames.append(f"  {function.strip()} ({image})")
        if len(frames) == 40 or line.startswith(("Binary Images:", "Total number in stack")):
            break
    if frames:
        print("Simulated OpenWebPBX main-thread symbols during Recents stall:", flush=True)
        print("\n".join(frames), flush=True)
    else:
        print("The simulator sample contained no reportable main-thread symbols.", flush=True)


def collect_sample(simulator):
    try:
        pid = app_pid(simulator)
        if pid is None:
            print("No unique runner-owned OpenWebPBX process was found in this simulator.", flush=True)
            return
        with tempfile.TemporaryDirectory(prefix="openwebpbx-simulator-sample-") as private_directory:
            report = Path(private_directory) / "sample.txt"
            subprocess.run(
                ["/usr/bin/sample", pid, "2", "10", "-file", str(report)],
                check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=12,
            )
            with report.open(encoding="utf-8", errors="replace") as report_file:
                print_main_thread(report_file.read(512 * 1024))
    except (OSError, ValueError, KeyError, subprocess.SubprocessError):
        print("A simulator stack sample could not be collected on this runner.", flush=True)


def watch(simulator, log_path, seconds):
    deadline = time.monotonic() + seconds
    stall_deadline = None
    with log_path.open(encoding="utf-8", errors="replace") as log:
        while time.monotonic() < deadline:
            line = log.readline()
            if line:
                if 'Tap "Recents" Button' in line:
                    stall_deadline = time.monotonic() + STALL_SECONDS
                if 'Tap "Voicemail" Button' in line or "** TEST " in line:
                    if stall_deadline is not None:
                        return
            else:
                if stall_deadline is not None and time.monotonic() >= stall_deadline:
                    collect_sample(simulator)
                    return
                time.sleep(0.25)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("simulator")
    parser.add_argument("log", type=Path)
    parser.add_argument("seconds", type=int)
    args = parser.parse_args()
    watch(args.simulator, args.log, args.seconds)
