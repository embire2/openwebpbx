// SPDX-License-Identifier: AGPL-3.0-or-later
import Foundation
#if canImport(FoundationNetworking)
import FoundationNetworking
#endif

struct PhoneAPIError: LocalizedError, Equatable {
    let status: Int
    let action: String

    var errorDescription: String? {
        switch (status, action) {
        case (401, "login"), (403, "login"): "Check your OpenWeb extension and app password."
        case (401, "change_password"), (403, "change_password"): "Check the current app password."
        case (401, _), (403, _): "This OpenWeb account needs to reconnect."
        case (400, "enroll"), (409, "enroll"), (410, "enroll"): "This setup code is unavailable. Ask your administrator for the current QR code."
        case (404, _): "This item is unavailable on OpenWeb."
        case (429, _): "Wait a few minutes before trying again."
        case (503, _): "OpenWeb is temporarily unavailable. Try again shortly."
        default: "OpenWeb could not complete the request."
        }
    }
}

struct PhoneAPI: Sendable {
    private struct Enrollment: Decodable {
        let account: PhoneAccount
        let sip: PhoneSIP
        let token: String
        let device_id: UUID
        let features: [String]
        let network: PhoneNetwork?
    }

    struct Bootstrap: Decodable, Sendable {
        let account: PhoneAccount
        let deviceID: UUID
        let features: [String]

        enum CodingKeys: String, CodingKey {
            case account, deviceID = "device_id", features
        }
    }

    private struct Capabilities: Decodable {
        let apple_phone: Bool?
        let app_password: Bool
        let server: URL
        let domain_uuid: UUID
    }

    private struct Empty: Encodable {}
    private struct Success: Decodable { let ok: Bool }
    private struct Directory: Decodable { let contacts: [PhoneContact] }
    private struct History: Decodable { let calls: [PhoneCallRecord] }
    private struct Mailbox: Decodable { let messages: [PhoneVoicemail] }

    private static let session: URLSession = {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.httpCookieStorage = nil
        configuration.httpShouldSetCookies = false
        configuration.urlCache = nil
        configuration.requestCachePolicy = .reloadIgnoringLocalCacheData
        configuration.timeoutIntervalForRequest = 12
        configuration.timeoutIntervalForResource = 60
        return URLSession(configuration: configuration, delegate: NoRedirects(), delegateQueue: nil)
    }()

    private final class NoRedirects: NSObject, URLSessionTaskDelegate {
        func urlSession(_ session: URLSession, task: URLSessionTask, willPerformHTTPRedirection response: HTTPURLResponse,
                        newRequest request: URLRequest, completionHandler: @escaping @Sendable (URLRequest?) -> Void) {
            completionHandler(nil)
        }
    }

    private let profile: PhoneProfile?

    init(_ profile: PhoneProfile) {
        self.profile = profile
    }

    private init() {
        profile = nil
    }

    private static var platform: String {
        #if os(macOS)
        "macos"
        #else
        "ios"
        #endif
    }

    private static var deviceName: String {
        #if os(macOS)
        "OpenWeb PBX for Mac"
        #else
        "OpenWeb PBX for iPhone"
        #endif
    }

    static func enroll(_ setup: PhoneSetup) async throws -> PhoneProfile {
        guard setup.server == PhoneSetup.origin else { throw PhoneAccountError.tenant }
        let api = Self()
        let capabilities = try await api.capabilities()
        let response: Enrollment = try await api.json("enroll", body: [
            "code": setup.code, "platform": platform, "device_name": deviceName
        ])
        // The reusable QR label may predate an administrator's extension rename.
        // The existing server-side invite binding supplies the current account.
        return try profile(response, capabilities: capabilities, extensionNumber: nil)
    }

    static func login(tenant: String, extensionNumber: String, password: String) async throws -> PhoneProfile {
        _ = try PhoneSetup.tenant(tenant)
        let number = extensionNumber.trimmingCharacters(in: .whitespacesAndNewlines)
        guard number.phoneMatches(#"\A[0-9]{1,16}\z"#) else { throw PhoneAccountError.extensionNumber }
        guard !password.isEmpty, password.utf8.count <= 1024 else { throw PhoneAccountError.password }
        let api = Self()
        let capabilities = try await api.capabilities()
        guard capabilities.app_password else { throw PhoneAccountError.unsupportedPBX }
        let response: Enrollment = try await api.json("login", body: [
            "extension": number, "password": password, "platform": platform, "device_name": deviceName
        ])
        return try profile(response, capabilities: capabilities, extensionNumber: number)
    }

    private func capabilities() async throws -> Capabilities {
        let result: Capabilities = try await json("capabilities")
        guard result.server == PhoneSetup.origin else { throw PhoneAccountError.tenant }
        guard result.apple_phone == true else { throw PhoneAccountError.unsupportedPBX }
        return result
    }

    private static func profile(_ response: Enrollment, capabilities: Capabilities, extensionNumber: String?) throws -> PhoneProfile {
        let result = PhoneProfile(id: UUID(), server: PhoneSetup.origin, name: nil, token: response.token,
                                  deviceID: response.device_id, account: response.account, sip: response.sip,
                                  network: response.network ?? .openWeb, features: response.features)
        try result.validate()
        guard result.account.domainID == capabilities.domain_uuid,
              extensionNumber == nil || result.account.extensionNumber == extensionNumber else {
            throw PhoneAccountError.differentAccount
        }
        return result
    }

    func bootstrap() async throws -> Bootstrap {
        let data: Bootstrap = try await json("bootstrap")
        guard let profile, data.deviceID == profile.deviceID, data.account.isOpenWeb,
              data.account.domainID == profile.account.domainID, data.account.extensionID == profile.account.extensionID,
              data.account.extensionNumber == profile.account.extensionNumber else {
            throw PhoneAccountError.differentAccount
        }
        return data
    }

    func directory() async throws -> [PhoneContact] {
        let data: Directory = try await json("directory")
        return data.contacts
    }

    func calls() async throws -> [PhoneCallRecord] {
        let data: History = try await json("calls")
        return data.calls
    }

    func voicemail() async throws -> [PhoneVoicemail] {
        let data: Mailbox = try await json("voicemail")
        return data.messages
    }

    func availability() async throws -> PhoneAvailability {
        try await json("availability")
    }

    func setStatus(_ status: String, minutes: Int = 0) async throws -> PhoneAvailability {
        struct Details: Encodable { let status: String; let minutes: Int }
        return try await json("set_status", body: Details(status: status, minutes: minutes))
    }

    func setQueue(number: String, joined: Bool) async throws -> PhoneAvailability {
        struct Details: Encodable { let number: String; let joined: Bool }
        return try await json("queue_status", body: Details(number: number, joined: joined))
    }

    func changePassword(current: String, new: String) async throws {
        guard (12...128).contains(new.unicodeScalars.count), current.utf8.count <= 1024 else {
            throw PhoneAccountError.password
        }
        try await succeeded("change_password", body: ["current_password": current, "new_password": new])
    }

    func revoke() async throws {
        try await succeeded("revoke", body: Empty())
    }

    func logCall(_ record: PhoneCallRecord) async throws {
        try await succeeded("call_log", body: record)
    }

    func markVoicemailRead(id: UUID) async throws {
        try await succeeded("voicemail_read", body: ["id": id.uuidString.lowercased()])
    }

    func deleteVoicemail(id: UUID) async throws {
        try await succeeded("voicemail_delete", body: ["id": id.uuidString.lowercased()])
    }

    /// The caller removes the returned file after playback to keep voicemail private.
    func downloadVoicemail(id: UUID) async throws -> URL {
        let action = "voicemail_audio"
        let request = try request(action, id: id, accepts: "audio/wav, audio/x-wav, audio/mpeg")
        let limit = 32 * 1024 * 1024
        #if canImport(Darwin)
        let (bytes, response) = try await Self.session.bytes(for: request)
        try validate(response, action: action, limit: limit)
        let destination = try makeAudioFile(response)
        do {
            let file = try FileHandle(forWritingTo: destination)
            defer { try? file.close() }
            var chunk = Data()
            chunk.reserveCapacity(8192)
            var count = 0
            for try await byte in bytes {
                count += 1
                guard count <= limit else { throw PhoneAccountError.response }
                chunk.append(byte)
                if chunk.count == 8192 {
                    try Task.checkCancellation()
                    try file.write(contentsOf: chunk)
                    chunk.removeAll(keepingCapacity: true)
                }
            }
            guard count > 0 else { throw PhoneAccountError.response }
            try Task.checkCancellation()
            try file.write(contentsOf: chunk)
            return destination
        } catch {
            try? FileManager.default.removeItem(at: destination)
            throw error
        }
        #else
        let (data, response) = try await Self.session.data(for: request)
        try validate(response, action: action, limit: limit)
        guard !data.isEmpty, data.count <= limit else { throw PhoneAccountError.response }
        let destination = try makeAudioFile(response)
        do {
            try data.write(to: destination)
            return destination
        } catch {
            try? FileManager.default.removeItem(at: destination)
            throw error
        }
        #endif
    }

    private func makeAudioFile(_ response: URLResponse) throws -> URL {
        let suffix: String
        switch response.mimeType {
        case "audio/wav", "audio/x-wav": suffix = "wav"
        case "audio/mpeg": suffix = "mp3"
        default: throw PhoneAccountError.response
        }
        let destination = FileManager.default.temporaryDirectory
            .appendingPathComponent("openweb-voicemail-" + UUID().uuidString)
            .appendingPathExtension(suffix)
        var attrs: [FileAttributeKey: Any] = [.posixPermissions: 0o600]
        #if os(iOS)
        attrs[.protectionKey] = FileProtectionType.complete
        #endif
        guard FileManager.default.createFile(atPath: destination.path, contents: nil, attributes: attrs) else {
            throw PhoneAccountError.storage
        }
        return destination
    }

    private func succeeded(_ action: String, body: some Encodable) async throws {
        let result: Success = try await json(action, body: body)
        guard result.ok else { throw PhoneAccountError.response }
    }

    private func json<T: Decodable>(_ action: String) async throws -> T {
        try await decode(try request(action), action: action)
    }

    private func json<T: Decodable>(_ action: String, body: some Encodable) async throws -> T {
        try await decode(try request(action, body: JSONEncoder().encode(body)), action: action)
    }

    private func decode<T: Decodable>(_ request: URLRequest, action: String) async throws -> T {
        let limit = 2 * 1024 * 1024
        #if canImport(Darwin)
        let (bytes, response) = try await Self.session.bytes(for: request)
        try validate(response, action: action, limit: limit)
        var data = Data()
        for try await byte in bytes {
            guard data.count < limit else { throw PhoneAccountError.response }
            data.append(byte)
        }
        #else
        let (data, response) = try await Self.session.data(for: request)
        try validate(response, action: action, limit: limit)
        guard data.count <= limit else { throw PhoneAccountError.response }
        #endif
        do {
            return try JSONDecoder().decode(T.self, from: data)
        } catch {
            throw PhoneAccountError.response
        }
    }

    private func request(_ action: String, id: UUID? = nil, body: Data? = nil, accepts: String = "application/json") throws -> URLRequest {
        if let profile { try profile.validate() }
        var endpoint = URLComponents()
        endpoint.scheme = "https"
        endpoint.host = PhoneSetup.hostname
        endpoint.path = "/app/pbx_mobile/api.php"
        endpoint.queryItems = [URLQueryItem(name: "action", value: action)]
        if let id { endpoint.queryItems?.append(URLQueryItem(name: "id", value: id.uuidString.lowercased())) }
        guard let url = endpoint.url else { throw PhoneAccountError.tenant }
        var request = URLRequest(url: url)
        request.setValue(accepts, forHTTPHeaderField: "Accept")
        request.setValue("OpenWebPBX-\(Self.platform)/1.0.0", forHTTPHeaderField: "User-Agent")
        if let profile { request.setValue("Bearer " + profile.token, forHTTPHeaderField: "Authorization") }
        if let body {
            request.httpMethod = "POST"
            request.httpBody = body
            request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        }
        return request
    }

    private func validate(_ response: URLResponse, action: String, limit: Int) throws {
        guard let http = response as? HTTPURLResponse, http.url?.host == PhoneSetup.hostname,
              http.url?.scheme == "https" else { throw PhoneAccountError.tenant }
        guard (200..<300).contains(http.statusCode) else {
            throw PhoneAPIError(status: http.statusCode, action: action)
        }
        guard http.expectedContentLength <= Int64(limit) else { throw PhoneAccountError.response }
    }
}
