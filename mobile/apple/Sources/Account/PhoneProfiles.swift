// SPDX-License-Identifier: AGPL-3.0-or-later
import Foundation
#if canImport(Security)
import Security
#endif

struct PhoneProfileSnapshot: Codable, Sendable {
    fileprivate(set) var profiles: [PhoneProfile] = []
    fileprivate(set) var selectedID: UUID?
    fileprivate var pendingCalls: [UUID: [PhoneCallRecord]] = [:]

    var selected: PhoneProfile? { profiles.first { $0.id == selectedID } }
    fileprivate var profilesWithPendingCalls: Set<UUID> {
        Set(pendingCalls.lazy.filter { !$0.value.isEmpty }.map(\.key))
    }
}

@MainActor
final class PhoneProfiles {
    private let service = "com.openweb.pbx.apple.profiles.v1"
    private let keychainAccount = "accounts"
    private var flushing: Set<UUID> = []
    private var profilesWithPendingCalls: Set<UUID>?

    func load() throws -> PhoneProfileSnapshot {
        guard let bytes = try readKeychain() else {
            profilesWithPendingCalls = []
            return PhoneProfileSnapshot()
        }
        let snapshot: PhoneProfileSnapshot
        do {
            snapshot = try JSONDecoder().decode(PhoneProfileSnapshot.self, from: bytes)
        } catch {
            throw PhoneAccountError.storage
        }
        try validate(snapshot)
        profilesWithPendingCalls = snapshot.profilesWithPendingCalls
        return snapshot
    }

    @discardableResult
    func add(_ profile: PhoneProfile) throws -> PhoneProfileSnapshot {
        try profile.validate()
        var snapshot = try load()
        guard !snapshot.profiles.contains(where: { $0.matches(profile) }) else { throw PhoneAccountError.duplicate }
        guard snapshot.profiles.count < 10 else { throw PhoneAccountError.capacity }
        snapshot.profiles.append(profile)
        snapshot.selectedID = profile.id
        return try save(snapshot)
    }

    @discardableResult
    func replace(_ profile: PhoneProfile, replacing id: UUID) throws -> PhoneProfileSnapshot {
        try profile.validate()
        var snapshot = try load()
        guard let index = snapshot.profiles.firstIndex(where: { $0.id == id }) else {
            throw PhoneAccountError.missingProfile
        }
        let old = snapshot.profiles[index]
        guard old.matches(profile) else { throw PhoneAccountError.differentAccount }
        // Preserve the local selection, name and queued history. Only the matching
        // OpenWeb extension gets new SIP credentials and a new bearer/device identity.
        snapshot.profiles[index] = PhoneProfile(id: id, server: profile.server, name: old.name,
                                                token: profile.token, deviceID: profile.deviceID,
                                                account: profile.account, sip: profile.sip,
                                                network: profile.network, features: profile.features)
        return try save(snapshot)
    }

    @discardableResult
    func refresh(_ metadata: PhoneAPI.Bootstrap, for id: UUID) throws -> PhoneProfileSnapshot {
        var snapshot = try load()
        guard let index = snapshot.profiles.firstIndex(where: { $0.id == id }) else {
            throw PhoneAccountError.missingProfile
        }
        let current = snapshot.profiles[index]
        guard current.deviceID == metadata.deviceID, metadata.account.isOpenWeb,
              current.account.domainID == metadata.account.domainID,
              current.account.extensionID == metadata.account.extensionID,
              current.account.extensionNumber == metadata.account.extensionNumber else {
            throw PhoneAccountError.differentAccount
        }
        snapshot.profiles[index].account = metadata.account
        snapshot.profiles[index].features = metadata.features
        return try save(snapshot)
    }

    @discardableResult
    func select(_ id: UUID) throws -> PhoneProfileSnapshot {
        var snapshot = try load()
        guard snapshot.profiles.contains(where: { $0.id == id }) else { throw PhoneAccountError.missingProfile }
        snapshot.selectedID = id
        return try save(snapshot)
    }

    @discardableResult
    func rename(_ id: UUID, to name: String) throws -> PhoneProfileSnapshot {
        var snapshot = try load()
        guard let index = snapshot.profiles.firstIndex(where: { $0.id == id }) else {
            throw PhoneAccountError.missingProfile
        }
        let trimmed = name.trimmingCharacters(in: .whitespacesAndNewlines)
        let cleaned = trimmed.unicodeScalars.filter { !CharacterSet.controlCharacters.contains($0) }
        let label = String(String.UnicodeScalarView(cleaned)).prefix(80)
        snapshot.profiles[index].name = label.isEmpty ? nil : String(label)
        return try save(snapshot)
    }

    @discardableResult
    func remove(_ id: UUID) throws -> PhoneProfileSnapshot {
        var snapshot = try load()
        snapshot.profiles.removeAll { $0.id == id }
        snapshot.pendingCalls.removeValue(forKey: id)
        if snapshot.selectedID == id { snapshot.selectedID = snapshot.profiles.first?.id }
        return try save(snapshot)
    }

    func enqueueCall(_ record: PhoneCallRecord, for id: UUID) throws {
        var snapshot = try load()
        guard snapshot.profiles.contains(where: { $0.id == id }) else { throw PhoneAccountError.missingProfile }
        var pending = snapshot.pendingCalls[id] ?? []
        guard !pending.contains(where: { $0.id == record.id }) else { return }
        pending.append(record)
        snapshot.pendingCalls[id] = Array(pending.suffix(200))
        _ = try save(snapshot)
    }

    func flushCalls(for id: UUID) async throws {
        // Recents requests a retry when it opens. The last validated load or save
        // already tells us whether this extension has anything to upload.
        guard profilesWithPendingCalls?.contains(id) != false else { return }
        guard flushing.insert(id).inserted else { return }
        defer { flushing.remove(id) }
        let snapshot = try load()
        guard let profile = snapshot.profiles.first(where: { $0.id == id }) else { return }
        let api = PhoneAPI(profile)
        for record in snapshot.pendingCalls[id] ?? [] {
            try Task.checkCancellation()
            do {
                try await api.logCall(record)
            } catch let error as PhoneAPIError where [400, 422].contains(error.status) {
                // An invalid or expired record cannot be uploaded by retrying.
            }
            var latest = try load()
            guard latest.profiles.contains(where: { $0.id == id && $0.deviceID == profile.deviceID }) else { return }
            latest.pendingCalls[id]?.removeAll { $0.id == record.id }
            _ = try save(latest)
        }
    }

    private func validate(_ snapshot: PhoneProfileSnapshot) throws {
        let ids = Set(snapshot.profiles.map(\.id))
        guard ids.count == snapshot.profiles.count, ids.count <= 10,
              snapshot.profiles.isEmpty ? snapshot.selectedID == nil : snapshot.selected != nil,
              Set(snapshot.pendingCalls.keys).isSubset(of: ids),
              snapshot.pendingCalls.values.allSatisfy({ $0.count <= 200 }) else {
            throw PhoneAccountError.storage
        }
        for profile in snapshot.profiles { try profile.validate() }
    }

    private func save(_ value: PhoneProfileSnapshot) throws -> PhoneProfileSnapshot {
        try validate(value)
        try writeKeychain(JSONEncoder().encode(value))
        profilesWithPendingCalls = value.profilesWithPendingCalls
        return value
    }

    #if canImport(Security)
    private var query: [String: Any] {
        var fields: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: service,
            kSecAttrAccount as String: keychainAccount,
            kSecAttrSynchronizable as String: false
        ]
        #if os(macOS)
        fields[kSecUseDataProtectionKeychain as String] = true
        #endif
        return fields
    }

    private func readKeychain() throws -> Data? {
        var fields = query
        fields[kSecReturnData as String] = true
        fields[kSecMatchLimit as String] = kSecMatchLimitOne
        var result: CFTypeRef?
        let status = SecItemCopyMatching(fields as CFDictionary, &result)
        if status == errSecItemNotFound { return nil }
        guard status == errSecSuccess, let data = result as? Data else { throw PhoneAccountError.storage }
        return data
    }

    private func writeKeychain(_ data: Data) throws {
        let status = SecItemUpdate(query as CFDictionary, [kSecValueData as String: data] as CFDictionary)
        if status == errSecSuccess { return }
        guard status == errSecItemNotFound else { throw PhoneAccountError.storage }
        var fields = query
        fields[kSecValueData as String] = data
        fields[kSecAttrAccessible as String] = kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
        guard SecItemAdd(fields as CFDictionary, nil) == errSecSuccess else { throw PhoneAccountError.storage }
    }
    #else
    private func readKeychain() throws -> Data? { throw PhoneAccountError.storage }
    private func writeKeychain(_ data: Data) throws { throw PhoneAccountError.storage }
    #endif
}
