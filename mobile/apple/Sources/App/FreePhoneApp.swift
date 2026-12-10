// SPDX-License-Identifier: AGPL-3.0-or-later
import SwiftUI
import Combine
import AVFoundation

@main
@MainActor
struct FreePhoneApp: App {
    @StateObject private var model = FreePhoneModel()
    @AppStorage("phone.theme") private var theme = "System"

    var body: some Scene {
        WindowGroup("OpenWebPBX Free Phone") {
            PhoneHome()
                .environmentObject(model)
                .environmentObject(model.engine)
                .preferredColorScheme(theme == "Dark" ? .dark : theme == "Light" ? .light : nil)
                .onOpenURL { url in
                    do { try model.importSetup(url) }
                    catch { model.banner = error.localizedDescription }
                }
                .task { model.open() }
        }
        #if os(macOS)
        .defaultSize(width: 960, height: 690)
        #endif
    }
}

enum PhonePage: String, CaseIterable, Identifiable {
    case keypad = "Keypad", contacts = "Contacts", recents = "Recents"
    case voicemail = "Voicemail", settings = "Settings"
    var id: Self { self }
    var icon: String {
        switch self {
        case .keypad: "circle.grid.3x3.fill"
        case .contacts: "person.2.fill"
        case .recents: "clock"
        case .voicemail: "waveform"
        case .settings: "gearshape"
        }
    }
}

@MainActor
final class FreePhoneModel: ObservableObject {
    let engine = ApplePhoneEngine()
    private let store = PhoneProfiles()
    private let alerts = PhoneIncomingAlerts()
    private var observation: AnyCancellable?
    private var didOpen = false

    @Published private(set) var profiles: [PhoneProfile] = []
    @Published private(set) var selectedID: UUID?
    @Published var banner: String?
    @Published var setup: PhoneSetup?
    @Published var page = PhonePage.keypad
    @Published var showSetup = false
    @Published private(set) var storageBlocked = false
    @Published var dialString = ""

    var profile: PhoneProfile? { profiles.first { $0.id == selectedID } }
    var api: PhoneAPI? { profile.map { PhoneAPI($0) } }

    func open() {
        guard !didOpen else { return }
        didOpen = true
        page = PhonePage(rawValue: UserDefaults.standard.string(forKey: "phone.startPage") ?? "") ?? .keypad
        alerts.engine = engine
        observation = engine.$calls.sink { [weak self] calls in
            Task { @MainActor in self?.alerts.update(calls) }
        }
        engine.onCallFinished = { [weak self] call in self?.record(call) }
        loadProfiles()
    }

    func loadProfiles() {
        do {
            apply(try store.load())
            storageBlocked = false
        } catch {
            storageBlocked = true
            banner = "Saved accounts are unavailable. Unlock this device and try again."
        }
    }

    func receiveSetup(_ raw: String) throws {
        try requireIdle()
        setup = try PhoneSetup.parse(raw)
        showSetup = true
    }

    func importSetup(_ url: URL) throws {
        guard url.isFileURL, url.pathExtension.lowercased() == "openwebpbx" else { return }
        try requireIdle()
        let scoped = url.startAccessingSecurityScopedResource()
        defer { if scoped { url.stopAccessingSecurityScopedResource() } }
        let values = try url.resourceValues(forKeys: [.isRegularFileKey, .fileSizeKey])
        guard values.isRegularFile == true, let length = values.fileSize, length <= PhoneSetup.maximumBytes else {
            throw PhoneUIError("Choose a valid OpenWeb PBX setup file.")
        }
        let file = try FileHandle(forReadingFrom: url)
        defer { try? file.close() }
        let bytes = try file.read(upToCount: PhoneSetup.maximumBytes + 1) ?? Data()
        guard bytes.count <= PhoneSetup.maximumBytes, let raw = String(data: bytes, encoding: .utf8) else {
            throw PhoneUIError("Choose a valid OpenWeb PBX setup file.")
        }
        try receiveSetup(raw)
    }

    func enroll(_ setup: PhoneSetup) async throws {
        try requireIdle()
        let profile = try await PhoneAPI.enroll(setup)
        try await saveEnrollment(profile)
        self.setup = nil
    }

    func login(extensionNumber: String, password: String) async throws {
        try requireIdle()
        let profile = try await PhoneAPI.login(tenant: PhoneSetup.hostname, extensionNumber: extensionNumber, password: password)
        try await saveEnrollment(profile)
    }

    private func saveEnrollment(_ profile: PhoneProfile) async throws {
        do {
            try Task.checkCancellation()
            try requireIdle()
            let firstExtension = profiles.isEmpty
            if let prior = profiles.first(where: { $0.account.extensionID == profile.account.extensionID }) {
                apply(try store.replace(profile, replacing: prior.id))
                try? await PhoneAPI(prior).revoke()
            } else {
                apply(try store.add(profile))
            }
            if firstExtension { alerts.requestAuthorization() }
        } catch {
            try? await PhoneAPI(profile).revoke()
            throw error
        }
    }

    func use(_ id: UUID) {
        do {
            try requireIdle()
            guard id != selectedID else { return }
            dialString = ""
            apply(try store.select(id))
        } catch { banner = error.localizedDescription }
    }

    func rename(_ id: UUID, to name: String) throws {
        apply(try store.rename(id, to: name))
    }

    func remove(_ profile: PhoneProfile) async throws {
        try requireIdle()
        do { try await PhoneAPI(profile).revoke() }
        catch let error as PhoneAPIError where error.status == 401 {
            // Expired or already revoked devices can still be removed from this Mac or iPhone.
        }
        apply(try store.remove(profile.id))
        dialString = ""
    }

    func checkConnection() async {
        guard let profile else { return }
        do {
            let metadata = try await PhoneAPI(profile).bootstrap()
            guard selectedID == profile.id else { return }
            apply(try store.refresh(metadata, for: profile.id))
            if engine.calls.isEmpty { engine.reconnect() }
            banner = "Your OpenWeb PBX is reachable. The status at the top shows whether your phone is registered."
        } catch { banner = error.localizedDescription }
    }

    func dial(_ number: String, video: Bool = false) {
        Task { await engine.call(number, video: video) }
    }

    func answer(_ call: ApplePhoneCall, video: Bool) {
        alerts.answer(call, video: video)
    }

    func hangUp(_ call: ApplePhoneCall) {
        alerts.end(call)
    }

    func requestAlerts() {
        alerts.requestAuthorization()
    }

    func setRingtone(_ value: String) {
        alerts.ringtone = value
    }

    func flushCalls() {
        for profile in profiles {
            Task { try? await store.flushCalls(for: profile.id) }
        }
    }

    func refreshPasswordState() async throws {
        guard let profile else { return }
        let metadata = try await PhoneAPI(profile).bootstrap()
        guard profiles.contains(where: { $0.id == profile.id }) else { return }
        apply(try store.refresh(metadata, for: profile.id))
    }

    private func record(_ call: AppleFinishedCall) {
        guard profiles.contains(where: { $0.id == call.profileID }) else { return }
        let record = PhoneCallRecord(id: call.id, number: call.number, incoming: call.incoming,
                                     connected: call.connected, startedAt: call.startedAt, duration: call.duration)
        do {
            try store.enqueueCall(record, for: call.profileID)
            Task { try? await store.flushCalls(for: call.profileID) }
        } catch {
            banner = "This call could not be saved to Recents."
        }
    }

    private func apply(_ snapshot: PhoneProfileSnapshot) {
        profiles = snapshot.profiles
        selectedID = snapshot.selectedID
        engine.syncProfiles(profiles, selected: selectedID)
        flushCalls()
    }

    private func requireIdle() throws {
        guard !storageBlocked else { throw PhoneUIError("Unlock this device and reopen your saved accounts first.") }
        guard engine.calls.isEmpty else { throw PhoneUIError("Finish your calls before changing accounts.") }
    }
}

struct PhoneUIError: LocalizedError {
    let message: String
    init(_ message: String) { self.message = message }
    var errorDescription: String? { message }
}

extension String {
    var phoneDate: String {
        let formatter = ISO8601DateFormatter()
        let prepared = replacingOccurrences(of: " ", with: "T")
        if let date = formatter.date(from: prepared) ?? formatter.date(from: prepared + "Z") {
            return date.formatted(.dateTime.month().day().hour().minute())
        }
        return self
    }
}
