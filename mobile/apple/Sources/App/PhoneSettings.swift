// SPDX-License-Identifier: AGPL-3.0-or-later
import SwiftUI
#if os(iOS)
import UIKit
#endif

@MainActor
struct PhoneSettings: View {
    @EnvironmentObject private var model: FreePhoneModel
    @EnvironmentObject private var engine: ApplePhoneEngine
    @AppStorage("phone.theme") private var theme = "System"
    @AppStorage("phone.contactSort") private var sort = "Name"
    @AppStorage("phone.startPage") private var startPage = PhonePage.keypad.rawValue
    @AppStorage("phone.haptics") private var haptics = true
    @AppStorage("phone.ringtone") private var ringtone = "System"
    @State private var changingPassword = false
    @State private var showingAvailability = false
    @State private var showingAudio = false
    @State private var renaming: PhoneProfile?
    @State private var removing: PhoneProfile?
    @State private var checking = false
    @State private var resetting = false

    var body: some View {
        Form {
            Section("OpenWeb extensions") {
                ForEach(model.profiles) { profile in
                    Menu {
                        Button("Use this extension") { model.use(profile.id) }
                            .disabled(profile.id == model.selectedID)
                        Button("Rename") { renaming = profile }
                        Button("Remove extension", role: .destructive) { removing = profile }
                    } label: {
                        Label("\(profile.label) · \(profile.account.extensionNumber)",
                              systemImage: profile.id == model.selectedID ? "checkmark.circle.fill" : "person.circle")
                    }
                    .disabled(!engine.calls.isEmpty)
                }
                Button("Add extension", systemImage: "person.badge.plus") { model.showSetup = true }
                    .disabled(!engine.calls.isEmpty)
                if model.profile?.features.contains("app_password") == true {
                    Button(model.profile?.account.appPasswordSet == false ? "Create app password" : "Change app password",
                           systemImage: "key") { changingPassword = true }
                }
            }
            Section("Calling") {
                Button("Status and queues", systemImage: "person.crop.circle.badge.clock") { showingAvailability = true }
                Button("Audio device", systemImage: "ear") { showingAudio = true }
                Button("Check connection", systemImage: "network") {
                    checking = true
                    Task { await model.checkConnection(); checking = false }
                }
                .disabled(checking)
                #if os(macOS)
                Button("Enable incoming call alerts", systemImage: "bell") { model.requestAlerts() }
                Picker("Incoming notification sound", selection: $ringtone) {
                    ForEach(["System", "Silent"], id: \.self) { Text($0) }
                }
                #else
                Button("Microphone and camera settings", systemImage: "mic") {
                    if let url = URL(string: UIApplication.openSettingsURLString) { UIApplication.shared.open(url) }
                }
                #endif
            }
            Section("Personal preferences") {
                Picker("Appearance", selection: $theme) {
                    ForEach(["System", "Light", "Dark"], id: \.self) { Text($0) }
                }
                Picker("Start page", selection: $startPage) {
                    ForEach(PhonePage.allCases.filter { $0 != .settings }) { Text($0.rawValue).tag($0.rawValue) }
                }
                Picker("Sort contacts", selection: $sort) {
                    ForEach(["Name", "Extension"], id: \.self) { Text($0) }
                }
                #if os(iOS)
                Toggle("Keypad haptics", isOn: $haptics)
                #endif
                Button("Reset personal preferences", role: .destructive) { resetting = true }
            }
            Section("About") {
                Text("Version \(Bundle.main.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String ?? "1.0.0")")
                PhonePolicyLinks()
                Link("OpenWebPBX project", destination: URL(string: "https://openwebpbx.com")!)
                Link("Source and license", destination: URL(string: "https://github.com/embire2/openwebpbx")!)
            }
        }
        .formStyle(.grouped)
        .sheet(isPresented: $changingPassword) { PhonePasswordForm() }
        .sheet(isPresented: $showingAvailability) { PhoneAvailabilityView() }
        .sheet(isPresented: $showingAudio) { PhoneAudioDevicesView() }
        .sheet(item: $renaming) { profile in
            PhoneRenameView(profile: profile)
        }
        .confirmationDialog("Remove this extension from Free Phone?", isPresented: Binding(
            get: { removing != nil }, set: { if !$0 { removing = nil } }
        ), titleVisibility: .visible, presenting: removing) { profile in
            Button("Remove extension", role: .destructive) {
                Task {
                    do { try await model.remove(profile) }
                    catch { model.banner = error.localizedDescription }
                }
            }
            Button("Cancel", role: .cancel) {}
        }
        .confirmationDialog("Restore personal preferences?", isPresented: $resetting, titleVisibility: .visible) {
            Button("Reset preferences", role: .destructive) {
                theme = "System"
                startPage = PhonePage.keypad.rawValue
                sort = "Name"
                haptics = true
                ringtone = "System"
            }
            Button("Cancel", role: .cancel) {}
        } message: { Text("Your OpenWeb extensions and sign-ins will stay saved.") }
    }
}

@MainActor
private struct PhoneRenameView: View {
    @EnvironmentObject private var model: FreePhoneModel
    @Environment(\.dismiss) private var dismiss
    let profile: PhoneProfile
    @State private var name = ""
    @State private var failure: String?

    var body: some View {
        VStack(alignment: .leading, spacing: 15) {
            Text("Rename extension").font(.headline)
            TextField("Name on this device", text: $name).textFieldStyle(.roundedBorder)
            if let failure { Text(failure).foregroundStyle(.red) }
            HStack {
                Button("Cancel", role: .cancel) { dismiss() }
                Spacer()
                Button("Save") {
                    do { try model.rename(profile.id, to: name); dismiss() }
                    catch { failure = error.localizedDescription }
                }
                .buttonStyle(.borderedProminent)
                .disabled(name.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty)
            }
        }
        .onAppear { name = profile.label }
        .padding(22)
        .frame(minWidth: 280, idealWidth: 385)
    }
}

@MainActor
private struct PhonePasswordForm: View {
    @EnvironmentObject private var model: FreePhoneModel
    @Environment(\.dismiss) private var dismiss
    @State private var current = ""
    @State private var new = ""
    @State private var confirm = ""
    @State private var busy = false
    @State private var failure: String?

    var body: some View {
        VStack(alignment: .leading, spacing: 13) {
            let canInitialize = model.profile?.account.canInitializeAppPassword == true
            Text(canInitialize ? "Create app password" : "Change app password").font(.headline)
            if !canInitialize {
                SecureField("Current app password", text: $current).textContentType(.password)
            }
            SecureField("New app password", text: $new).textContentType(.newPassword)
            SecureField("Confirm new password", text: $confirm).textContentType(.newPassword)
            if let failure { Text(failure).foregroundStyle(.red) }
            HStack {
                Button("Cancel", role: .cancel) { dismiss() }.disabled(busy)
                Spacer()
                if busy { ProgressView().controlSize(.small) }
                Button(canInitialize ? "Create password" : "Change password") { submit() }
                    .buttonStyle(.borderedProminent)
                    .disabled(new.isEmpty || new != confirm || (!canInitialize && current.isEmpty) || busy)
            }
        }
        .textFieldStyle(.roundedBorder)
        .padding(22)
        .frame(minWidth: 290, idealWidth: 390)
        .interactiveDismissDisabled(busy)
    }

    private func submit() {
        guard let api = model.api, !busy else { return }
        busy = true
        failure = nil
        Task {
            defer { busy = false }
            do {
                try await api.changePassword(current: current, new: new)
                current = ""
                new = ""
                confirm = ""
                try? await model.refreshPasswordState()
                dismiss()
            } catch { failure = error.localizedDescription }
        }
    }
}

@MainActor
private struct PhoneAvailabilityView: View {
    @EnvironmentObject private var model: FreePhoneModel
    @Environment(\.dismiss) private var dismiss
    @State private var availability: PhoneAvailability?
    @State private var minutes = 0
    @State private var errorText: String?
    @State private var busy = false

    var body: some View {
        VStack(spacing: 8) {
            HStack {
                Text("Status and queues").font(.title2.bold())
                Spacer()
                Button("Done") { dismiss() }
            }
            .padding([.horizontal, .top], 20)
            Form {
                if let errorText { Text(errorText).foregroundStyle(.red) }
                if let availability {
                    Section("Availability") {
                        Text(availability.status)
                        if let until = availability.temporaryUntil {
                            Text("Until \(until.phoneDate)").foregroundStyle(.secondary)
                        }
                        Picker("Duration", selection: $minutes) {
                            Text("Until I change it").tag(0)
                            ForEach([15, 30, 60, 120], id: \.self) { Text("\($0) minutes").tag($0) }
                        }
                        Menu("Set status") {
                            ForEach(availability.statuses, id: \.self) { status in
                                Button(status) { modify { try await $0.setStatus(status, minutes: minutes) } }
                            }
                        }
                        .disabled(busy)
                    }
                    Section("My queues") {
                        ForEach(availability.queues, id: \.number) { queue in
                            VStack(alignment: .leading) {
                                Toggle(queue.name, isOn: Binding(get: { queue.joined }, set: { joined in
                                    modify { try await $0.setQueue(number: queue.number, joined: joined) }
                                }))
                                .disabled(busy)
                                Text(queue.receivingReason)
                                    .foregroundStyle(.secondary).font(.caption)
                            }
                        }
                    }
                } else if errorText == nil {
                    ProgressView("Checking status")
                } else {
                    Button("Try again") { modify { try await $0.availability() } }
                }
            }
            .formStyle(.grouped)
        }
        .frame(minWidth: 290, idealWidth: 425, minHeight: 300, idealHeight: 450)
        .task { modify { try await $0.availability() } }
    }

    private func modify(_ action: @escaping (PhoneAPI) async throws -> PhoneAvailability) {
        guard let api = model.api, !busy else { return }
        busy = true
        Task {
            defer { busy = false }
            do { availability = try await action(api); errorText = nil }
            catch { errorText = error.localizedDescription }
        }
    }
}

@MainActor
private struct PhoneAudioDevicesView: View {
    @EnvironmentObject private var engine: ApplePhoneEngine
    @Environment(\.dismiss) private var dismiss
    var body: some View {
        VStack(alignment: .leading, spacing: 16) {
            Text("Audio device").font(.title2.bold())
            #if os(iOS)
            Button(engine.speakerEnabled ? "Use earpiece" : "Use speaker") {
                engine.speaker(!engine.speakerEnabled)
            }
            .disabled(engine.calls.isEmpty)
            #endif
            ForEach(engine.audioOutputs) { device in
                Button {
                    engine.selectOutput(device.id)
                } label: {
                    Label(device.name, systemImage: device.id == engine.selectedOutputID ? "checkmark" : "speaker.wave.2")
                }
            }
            Button("Done") { dismiss() }
        }
        .padding(22)
        .frame(minWidth: 290, idealWidth: 370)
    }
}
