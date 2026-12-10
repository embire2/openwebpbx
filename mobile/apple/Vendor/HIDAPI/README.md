# HIDAPI for macOS

These are the unmodified HIDAPI 0.15.0 Darwin backend sources and the BSD license. Linphone SDK 5.5.23 pins upstream HIDAPI commit `d6b2a974608dec3b76fb1e36c189f22b9cf3650c`. Its macOS XCFramework links to `@rpath/libhidapi.0.dylib`, which the vendor's Swift package omits. The Mac target compiles and embeds the corresponding shared library from these sources. [HIDAPI 0.15.0 source](https://github.com/libusb/hidapi/tree/d6b2a974608dec3b76fb1e36c189f22b9cf3650c)
