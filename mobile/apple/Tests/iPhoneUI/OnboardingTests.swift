// SPDX-License-Identifier: AGPL-3.0-or-later
import XCTest

final class OnboardingTests: XCTestCase {
    @MainActor
    func testOpenWebOnboardingRejectsAnInvalidExtension() {
        continueAfterFailure = false
        let app = XCUIApplication()
        app.launch()

        let host = app.staticTexts["openweb.openwebpbx.com"].firstMatch
        let connect = app.buttons["Connect your extension"]
        XCTAssertTrue(connect.waitForExistence(timeout: 15))
        XCTAssertTrue(host.exists)
        connect.tap()

        XCTAssertTrue(app.staticTexts["Sign in manually"].waitForExistence(timeout: 5))
        XCTAssertTrue(host.exists)
        XCTAssertTrue(app.buttons["Scan QR code"].exists)
        XCTAssertTrue(app.buttons["Open setup file or QR image"].exists)

        let signIn = app.buttons["Sign in"]
        XCTAssertTrue(signIn.exists)
        XCTAssertFalse(signIn.isEnabled)

        let extensionField = app.textFields["Extension"]
        extensionField.tap()
        // The numeric keyboard can enter this value, but valid extensions have at most 16 digits.
        extensionField.typeText("12345678901234567")
        let passwordField = app.secureTextFields["App password"]
        passwordField.tap()
        passwordField.typeText("synthetic-fixture")

        if !signIn.isHittable { app.scrollViews.firstMatch.swipeUp() }
        XCTAssertTrue(signIn.isEnabled)
        signIn.tap()

        let error = app.staticTexts["Enter your extension number."]
        XCTAssertTrue(error.waitForExistence(timeout: 5))
        XCTAssertTrue(app.staticTexts["Sign in manually"].exists)
    }
}
