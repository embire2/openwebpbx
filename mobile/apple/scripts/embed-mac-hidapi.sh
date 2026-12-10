#!/bin/bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail

source_directory="${SRCROOT:?}/Vendor/HIDAPI"
framework_directory="${TARGET_BUILD_DIR:?}/${FRAMEWORKS_FOLDER_PATH:?}"
resource_directory="${TARGET_BUILD_DIR:?}/${UNLOCALIZED_RESOURCES_FOLDER_PATH:?}"
work_directory=$(mktemp -d "${TARGET_TEMP_DIR:?}/hidapi.XXXXXXXX")
trap 'rm -rf "$work_directory"' EXIT

library="$work_directory/libhidapi.0.dylib"
# Match the library name and ABI referenced by Linphone 5.5.23.
xcrun --sdk macosx clang -O2 -dynamiclib -arch arm64 -arch x86_64 \
    -isysroot "${SDKROOT:?}" -mmacosx-version-min="${MACOSX_DEPLOYMENT_TARGET:?}" \
    -I "$source_directory/hidapi" -framework IOKit -framework CoreFoundation \
    -install_name '@rpath/libhidapi.0.dylib' -current_version 0.15.0 -compatibility_version 0.0.0 \
    "$source_directory/mac/hid.c" -o "$library"
xcrun lipo "$library" -verify_arch arm64 x86_64
if [[ "${CODE_SIGNING_ALLOWED:-YES}" == YES && -n "${EXPANDED_CODE_SIGN_IDENTITY:-}" ]]; then
    codesign --force --sign "$EXPANDED_CODE_SIGN_IDENTITY" "$library"
fi

mkdir -p "$framework_directory" "$resource_directory"
install -m 755 "$library" "$framework_directory/libhidapi.0.dylib"
install -m 644 "$source_directory/LICENSE-bsd.txt" "$resource_directory/HIDAPI-LICENSE.txt"
