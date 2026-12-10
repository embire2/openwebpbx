// SPDX-License-Identifier: AGPL-3.0-or-later
import Foundation
import CoreFoundation

enum PhoneAccountError: LocalizedError, Equatable {
    case tenant, setup, extensionNumber, password, connection, differentAccount, duplicate, capacity
    case missingProfile, storage, response, unsupportedPBX

    var errorDescription: String? {
        switch self {
        case .tenant: "Use the OpenWeb tenant address, openweb.openwebpbx.com."
        case .setup: "Choose an OpenWeb PBX setup file or scan your OpenWeb QR code."
        case .extensionNumber: "Enter your extension number."
        case .password: "Enter your app password. A new password must contain 12 to 128 characters."
        case .connection: "OpenWeb returned incomplete or insecure calling details. Ask your administrator."
        case .differentAccount: "This connection belongs to another extension. Add it as a separate account."
        case .duplicate: "This extension is already saved. Reconnect it from Accounts."
        case .capacity: "This phone can save up to 10 OpenWeb accounts."
        case .missingProfile: "Choose a saved OpenWeb account."
        case .storage: "The saved accounts could not be accessed in Keychain."
        case .response: "OpenWeb returned an unexpected response. Try again shortly."
        case .unsupportedPBX: "Apple phone setup is not enabled on the OpenWeb PBX yet. Ask your administrator."
        }
    }
}

extension String {
    func phoneMatches(_ pattern: String) -> Bool {
        range(of: pattern, options: .regularExpression) != nil
    }
}

struct PhoneSetup: Equatable, Sendable {
    static let hostname = "openweb.openwebpbx.com"
    static let origin = URL(string: "https://" + hostname)!
    static let maximumBytes = 16_384

    let server: URL
    let code: String
    let extensionNumber: String?

    init(tenant: String, code: String, extensionNumber: String? = nil) throws {
        self.server = try Self.tenant(tenant)
        let cleanCode = code.trimmingCharacters(in: .whitespacesAndNewlines)
        guard cleanCode.phoneMatches(#"\A[a-f0-9]{64}\z"#) else { throw PhoneAccountError.setup }
        if let extensionNumber {
            guard extensionNumber.phoneMatches(#"\A[0-9]{1,16}\z"#) else { throw PhoneAccountError.extensionNumber }
        }
        self.code = cleanCode
        self.extensionNumber = extensionNumber
    }

    static func tenant(_ raw: String) throws -> URL {
        let name = raw.trimmingCharacters(in: .whitespacesAndNewlines).lowercased()
        if name == "openweb" || name == hostname { return origin }
        // An exact spelling check keeps escaped hosts, userinfo, paths and alternate ports out.
        guard ["https://" + hostname, "https://" + hostname + "/",
               "https://" + hostname + ":443", "https://" + hostname + ":443/"].contains(name) else {
            throw PhoneAccountError.tenant
        }
        return origin
    }

    static func parse(_ raw: String) throws -> Self {
        guard raw.utf8.count <= maximumBytes,
              let payload = (try? JSONSerialization.jsonObject(with: Data(raw.utf8))) as? [String: Any],
              let version = payload["version"] as? NSNumber, CFGetTypeID(version) != CFBooleanGetTypeID(),
              payload["type"] as? String == "openwebpbx", version.intValue == 1, version.doubleValue == 1,
              let server = payload["server"] as? String, let code = payload["code"] as? String,
              Set(payload.keys).isSubset(of: ["type", "version", "server", "code", "extension"]),
              payload["extension"] == nil || payload["extension"] is String else {
            throw PhoneAccountError.setup
        }
        return try .init(tenant: server, code: code, extensionNumber: payload["extension"] as? String)
    }
}

struct PhoneAccount: Codable, Equatable, Sendable {
    var extensionNumber: String
    var displayName: String
    var domainID: UUID
    var extensionID: UUID
    var tenantID: UUID?
    var server: URL
    var appPasswordSet: Bool
    var canInitializeAppPassword: Bool

    enum CodingKeys: String, CodingKey {
        case extensionNumber = "extension", displayName = "display_name"
        case domainID = "domain_uuid", extensionID = "extension_uuid", tenantID = "tenant_uuid"
        case server, appPasswordSet = "app_password_set", canInitializeAppPassword = "can_initialize_app_password"
    }

    var isOpenWeb: Bool {
        server == PhoneSetup.origin && extensionNumber.phoneMatches(#"\A[0-9]{1,16}\z"#)
    }
}

struct PhoneSIP: Codable, Equatable, Sendable {
    let server: String
    let domain: String
    let username: String
    let authUsername: String
    let password: String
    let port: Int
    let transport: String
    let mediaEncryption: String

    enum CodingKeys: String, CodingKey {
        case server, domain, username, password, port, transport
        case authUsername = "auth_username", mediaEncryption = "media_encryption"
    }

    var isSecureOpenWeb: Bool {
        let approvedRealm = domain == "call.openweb.co.za" || domain.phoneMatches(
            #"\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.){1,3}call\.openweb\.co\.za\z"#
        )
        return server == "call.openweb.co.za" && port == 5061 && approvedRealm
            && transport == "tls" && mediaEncryption == "srtp"
            && username.phoneMatches(#"\Aowm-[a-f0-9]{32}\z"#) && username == authUsername
            && password.phoneMatches(#"\A[a-f0-9]{64}\z"#)
    }
}

struct PhoneNetwork: Codable, Equatable, Sendable {
    let schema: Int
    let media: String
    let stunEnabled: Bool
    let stunServer: String?
    let iceEnabled: Bool
    let turnEnabled: Bool
    let upnpEnabled: Bool

    enum CodingKeys: String, CodingKey {
        case schema, media, stunEnabled = "stun_enabled", stunServer = "stun_server", iceEnabled = "ice_enabled"
        case turnEnabled = "turn_enabled", upnpEnabled = "upnp_enabled"
    }

    static let openWeb = Self(schema: 1, media: "pbx", stunEnabled: true, stunServer: "openweb.sip.openwebpbx.com:3478",
                              iceEnabled: false, turnEnabled: false, upnpEnabled: false)
}

struct PhoneProfile: Codable, Identifiable, Equatable, Sendable {
    let id: UUID
    let server: URL
    var name: String?
    let token: String
    let deviceID: UUID
    var account: PhoneAccount
    let sip: PhoneSIP
    let network: PhoneNetwork?
    var features: [String]

    var label: String { name ?? "OpenWeb · \(account.extensionNumber)" }

    func validate() throws {
        guard server == PhoneSetup.origin, account.isOpenWeb else { throw PhoneAccountError.tenant }
        guard token.phoneMatches(#"\A[a-f0-9]{64}\z"#),
              sip.isSecureOpenWeb, network == nil || network == .openWeb else { throw PhoneAccountError.connection }
    }

    func matches(_ other: Self) -> Bool {
        server == other.server && account.domainID == other.account.domainID
            && account.extensionID == other.account.extensionID && account.extensionNumber == other.account.extensionNumber
    }
}
