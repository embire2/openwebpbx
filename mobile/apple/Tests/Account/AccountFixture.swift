// SPDX-License-Identifier: AGPL-3.0-or-later
import Foundation

@main
enum AccountFixture {
    static func main() throws {
        let code = String(repeating: "a", count: 64)
        let token = String(repeating: "b", count: 64)
        let password = String(repeating: "c", count: 64)
        let username = "owm-" + String(repeating: "d", count: 32)
        let deviceID = UUID()
        let domainID = UUID()
        let extensionID = UUID()
        let server = PhoneSetup.origin.absoluteString
        let decoder = JSONDecoder()

        let valid = """
            {"type":"openwebpbx","version":1,"server":"\(server)","code":"\(code)","extension":"0105"}
            """
        let invite = try PhoneSetup.parse(valid)
        expect(invite.server == PhoneSetup.origin)
        expect(invite.code == code && invite.extensionNumber == "0105")
        expect(try PhoneSetup.tenant("HTTPS://OPENWEB.OPENWEBPBX.COM:443/") == invite.server)
        expect(try PhoneSetup.tenant("openweb") == invite.server)

        for bad in ["", "other", "https://other.openwebpbx.com", "https://openweb.openwebpbx.com.invalid",
                    "http://openweb.openwebpbx.com", "https://openweb.openwebpbx.com:444",
                    "https://openweb.openwebpbx.com@wrong.invalid", "https://wrong@openweb.openwebpbx.com",
                    "https://openweb.openwebpbx.com/extra", "https://openweb.openwebpbx.com?",
                    "https://openweb.openwebpbx.com#", "https://openweb.openwebpbx.com.",
                    "https://%6Fpenweb.openwebpbx.com", "https://call.openweb.co.za"] {
            reject { try PhoneSetup.tenant(bad) }
            reject { try PhoneSetup.parse(valid.replacingOccurrences(of: server, with: bad)) }
        }
        let invalidInvites = [
            valid.replacingOccurrences(of: #""version":1"#, with: #""version":true"#),
            valid.replacingOccurrences(of: #""version":1"#, with: #""version":2"#),
            valid.replacingOccurrences(of: #""version":1"#, with: #""version":1,"token":"fixture""#),
            valid.replacingOccurrences(of: code, with: "short"),
            valid.replacingOccurrences(of: "0105", with: "john"),
            String(repeating: "x", count: PhoneSetup.maximumBytes + 1),
            "[]",
            "{"
        ]
        for raw in invalidInvites {
            reject { try PhoneSetup.parse(raw) }
        }

        let accountJSON = """
            {"extension":"105","display_name":"Test Phone","domain_uuid":"\(domainID)",
             "extension_uuid":"\(extensionID)","tenant_uuid":null,"server":"\(server)",
             "app_password_set":true,"can_initialize_app_password":false}
            """
        let sipJSON = """
            {"username":"\(username)","auth_username":"\(username)","password":"\(password)",
             "domain":"pbx-fixture.company-fixture.call.openweb.co.za","server":"call.openweb.co.za",
             "port":5061,"transport":"tls","media_encryption":"srtp"}
            """
        let account = try decoder.decode(PhoneAccount.self, from: Data(accountJSON.utf8))
        let sip = try decoder.decode(PhoneSIP.self, from: Data(sipJSON.utf8))
        expect(account.isOpenWeb && account.extensionNumber == "105" && account.domainID == domainID)
        expect(sip.isSecureOpenWeb && sip.authUsername == username)
        let profile = PhoneProfile(id: UUID(), server: invite.server, name: nil, token: token, deviceID: deviceID,
                                   account: account, sip: sip, network: .openWeb, features: ["queues"])
        try profile.validate()
        let keys = try JSONEncoder().encode(profile)
        let restored = try decoder.decode(PhoneProfile.self, from: keys)
        try restored.validate()
        expect(restored == profile && restored.matches(profile))
        for altered in [
            sipJSON.replacingOccurrences(of: "tls", with: "udp"),
            sipJSON.replacingOccurrences(of: "srtp", with: "rtp"),
            sipJSON.replacingOccurrences(of: "5061", with: "5060"),
            sipJSON.replacingOccurrences(of: "call.openweb.co.za", with: "call.openweb.co.za.invalid"),
            sipJSON.replacingOccurrences(of: username, with: "escaped;host=invalid"),
            sipJSON.replacingOccurrences(of: password, with: "test")
        ] {
            let invalidSIP = try decoder.decode(PhoneSIP.self, from: Data(altered.utf8))
            expect(!invalidSIP.isSecureOpenWeb)
        }
        let otherOrigin = String(decoding: keys, as: UTF8.self)
            .replacingOccurrences(of: PhoneSetup.hostname, with: "another.openwebpbx.com")
        reject { try decoder.decode(PhoneProfile.self, from: Data(otherOrigin.utf8)).validate() }

        let metadata = """
            {"account":\(accountJSON),"device_id":"\(deviceID)","features":["voicemail","video_calls"]}
            """
        let bootstrap = try decoder.decode(PhoneAPI.Bootstrap.self, from: Data(metadata.utf8))
        expect(bootstrap.account == account && bootstrap.deviceID == deviceID && bootstrap.features.contains("video_calls"))
        let contact = try decoder.decode(PhoneContact.self,
                                         from: Data(#"{"id":"extension:105","number":"105","name":"Test Phone","status":"Available"}"#.utf8))
        expect(contact.isExtension && contact.status == "Available")
        let missed = PhoneCallRecord(id: UUID(), number: "+27123456789", incoming: true, connected: false,
                                     startedAt: Date(timeIntervalSince1970: 1_700_000_000), duration: 0)
        let log = try JSONEncoder().encode(missed)
        let wire = try JSONSerialization.jsonObject(with: log) as? [String: Any]
        expect(wire?["id"] as? String == missed.id.uuidString.lowercased())
        expect(wire?["direction"] as? String == "missed" && wire?["answered"] as? Bool == false)
        expect(try decoder.decode(PhoneCallRecord.self, from: log) == missed)
        print("PASS OpenWeb-only setup, secure SIP binding, profile round-trip and native phone wire fixtures")
    }

    private static func expect(_ check: @autoclosure () throws -> Bool, line: UInt = #line) {
        precondition((try? check()) == true, "Account fixture failed at line \(line)")
    }

    private static func reject<T>(_ action: () throws -> T, line: UInt = #line) {
        do {
            _ = try action()
            preconditionFailure("Account fixture accepted invalid data at line \(line)")
        } catch {
            // Expected input or validation refusal.
        }
    }
}
