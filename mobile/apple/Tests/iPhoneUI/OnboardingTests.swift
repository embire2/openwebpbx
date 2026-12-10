// SPDX-License-Identifier: AGPL-3.0-or-later
import Foundation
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

        XCTAssertTrue(app.buttons["Sign in"].exists)
        XCTAssertFalse(app.buttons["Sign in"].isEnabled)
        // The numeric keyboard can enter this value, but valid extensions have at most 16 digits.
        signIn(app, extensionNumber: "12345678901234567", password: "synthetic-fixture")

        let error = app.staticTexts["Enter your extension number."]
        XCTAssertTrue(error.waitForExistence(timeout: 5))
        XCTAssertTrue(app.staticTexts["Sign in manually"].exists)
    }

    @MainActor
    func testSyntheticEnrollmentAndPersonalToolsSurviveRelaunch() async throws {
        try XCTSkipUnless(ProcessInfo.processInfo.environment["OPENWEB_PBX_UI_FIXTURE"] == "1",
                          "Run with the isolated simulator fixture to test sign-in and personal tools.")
        continueAfterFailure = false
        // Verify the fixture from inside the simulator before entering its credentials.
        let health = URL(string: "https://openweb.openwebpbx.com/__openwebpbx_fixture_health")!
        let (body, response) = try await URLSession.shared.data(for: URLRequest(url: health, timeoutInterval: 5))
        XCTAssertEqual((response as? HTTPURLResponse)?.statusCode, 200)
        XCTAssertEqual(String(decoding: body, as: UTF8.self), "OpenWebPBX simulator fixture")

        let app = XCUIApplication()
        app.launch()
        let connect = app.buttons["Connect your extension"]
        XCTAssertTrue(connect.waitForExistence(timeout: 15))
        connect.tap()
        XCTAssertTrue(app.staticTexts["Sign in manually"].waitForExistence(timeout: 5))
        signIn(app, extensionNumber: "4720", password: "FixturePassword4720")

        let account = app.staticTexts["OpenWeb · 4720"]
        XCTAssertTrue(account.waitForExistence(timeout: 15))

        selectTab("Contacts", subtitle: "Your OpenWeb directory", in: app)
        assertButtonRow("Fixture Teammate", in: app)
        selectTab("Recents", subtitle: "Calls on this extension", in: app)
        assertButtonRow("Fixture Recent", in: app)
        selectTab("Voicemail", subtitle: "Messages for this extension", in: app)
        let voicemail = app.staticTexts["New · Fixture Voicemail"]
        XCTAssertTrue(voicemail.waitForExistence(timeout: 20), "Missing synthetic voicemail.")

        app.terminate()
        app.launch()
        XCTAssertTrue(account.waitForExistence(timeout: 15))
        XCTAssertFalse(connect.exists)
    }

    @MainActor
    private func selectTab(_ title: String, subtitle: String, in app: XCUIApplication) {
        let tab = app.tabBars.firstMatch.buttons[title]
        XCTAssertTrue(tab.waitForExistence(timeout: 5), "Missing \(title) tab.")
        tab.tap()
        XCTAssertTrue(app.staticTexts[subtitle].waitForExistence(timeout: 10), "Could not open \(title).")
    }

    @MainActor
    private func assertButtonRow(_ name: String, in app: XCUIApplication) {
        let row = app.buttons.matching(NSPredicate(format: "label CONTAINS %@", name)).firstMatch
        XCTAssertTrue(row.waitForExistence(timeout: 20), "Missing synthetic row \(name).")
    }

    @MainActor
    private func signIn(_ app: XCUIApplication, extensionNumber: String, password: String) {
        let extensionField = app.textFields["Extension"]
        extensionField.tap()
        extensionField.typeText(extensionNumber)
        let passwordField = app.secureTextFields["App password"]
        if !passwordField.isHittable { app.scrollViews.firstMatch.swipeUp() }
        passwordField.tap()
        passwordField.typeText(password)

        let signIn = app.buttons["Sign in"]
        if !signIn.isHittable { app.scrollViews.firstMatch.swipeUp() }
        XCTAssertTrue(signIn.isEnabled)
        signIn.tap()
    }
}
