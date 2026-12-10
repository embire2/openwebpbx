// SPDX-License-Identifier: AGPL-3.0-or-later
import SwiftUI
import AVFoundation
#if os(iOS)
import UIKit
#endif

@MainActor
struct PhoneKeypad: View {
    @EnvironmentObject private var model: FreePhoneModel
    @EnvironmentObject private var engine: ApplePhoneEngine
    @AppStorage("phone.haptics") private var haptics = true
    private let keys = Array("123456789*0#")
    private let letters = ["", "ABC", "DEF", "GHI", "JKL", "MNO", "PQRS", "TUV", "WXYZ", "", "+", ""]

    var body: some View {
        ScrollView {
            VStack(spacing: 12) {
                HStack {
                    TextField("Number", text: $model.dialString)
                        .textFieldStyle(.plain)
                        .font(.system(.title, design: .monospaced))
                        .multilineTextAlignment(.center)
                        #if os(iOS)
                        .keyboardType(.phonePad)
                        #endif
                        .onSubmit { model.dial(model.dialString) }
                        .accessibilityLabel("Number to call")
                    Button {
                        if !model.dialString.isEmpty { model.dialString.removeLast() }
                    } label: { Label("Delete last digit", systemImage: "delete.left").labelStyle(.iconOnly) }
                    .disabled(model.dialString.isEmpty)
                }
                .frame(minHeight: 55)
                LazyVGrid(columns: Array(repeating: GridItem(.flexible(), spacing: 12), count: 3), spacing: 10) {
                    ForEach(keys.indices, id: \.self) { index in
                        Button {
                            append(keys[index])
                        } label: {
                            VStack(spacing: 0) {
                                Text(String(keys[index])).font(.system(.title2, design: .rounded, weight: .semibold))
                                Text(letters[index]).font(.system(size: 9, weight: .semibold))
                                    .foregroundStyle(.secondary)
                                    .accessibilityHidden(true)
                            }
                            .frame(maxWidth: .infinity, minHeight: 48)
                        }
                        .buttonStyle(.bordered)
                    }
                }
                Button("Add +", systemImage: "plus") { append("+") }
                    .disabled(!model.dialString.isEmpty)
            }
            .frame(maxWidth: 340)
            .padding(.horizontal, 20)
            .padding(.vertical, 14)
            .frame(maxWidth: .infinity)
        }
        .safeAreaInset(edge: .bottom) {
            HStack {
                Button("Call", systemImage: "phone.fill") { model.dial(model.dialString) }
                    .buttonStyle(.borderedProminent)
                    .tint(.green)
                if model.profile?.features.contains("video_calls") == true {
                    Button("Video", systemImage: "video.fill") { model.dial(model.dialString, video: true) }
                        .buttonStyle(.bordered)
                }
            }
            .controlSize(.large)
            .disabled(model.dialString.isEmpty || !engine.calls.isEmpty)
            .padding(7)
            .frame(maxWidth: .infinity)
            .background(.bar)
        }
    }

    private func append(_ character: Character) {
        guard model.dialString.count < 40 else { return }
        model.dialString.append(character)
        #if os(iOS)
        if haptics { UISelectionFeedbackGenerator().selectionChanged() }
        #endif
    }
}

@MainActor
struct PhoneContacts: View {
    @EnvironmentObject private var model: FreePhoneModel
    @EnvironmentObject private var engine: ApplePhoneEngine
    @AppStorage("phone.contactSort") private var sort = "Name"
    @State private var contacts: [PhoneContact] = []
    @State private var filter = ""
    @State private var failure: String?
    @State private var loading = true

    private var rows: [PhoneContact] {
        let filtered = contacts.filter {
            filter.isEmpty || $0.name.localizedCaseInsensitiveContains(filter) || $0.number.contains(filter)
        }
        return filtered.sorted {
            if sort == "Extension" {
                return $0.number.compare($1.number, options: .numeric) == .orderedAscending
            }
            if $0.name == $1.name { return $0.number < $1.number }
            return $0.name.localizedCaseInsensitiveCompare($1.name) == .orderedAscending
        }
    }

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            PhoneSectionHeader(title: "Contacts", subtitle: "Your OpenWeb directory") { await load() }
            TextField("Search people or numbers", text: $filter)
                .textFieldStyle(.roundedBorder)
                .padding(.horizontal, 18)
                .padding(.bottom, 8)
            if let failure {
                PhoneListStatus(message: failure)
            } else if loading {
                ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
            } else if rows.isEmpty {
                PhoneListStatus(message: filter.isEmpty ? "No contacts yet." : "No matching contacts.")
            } else {
                List(rows) { row in
                    HStack {
                        Button { model.dial(row.number) } label: {
                            VStack(alignment: .leading, spacing: 3) {
                                Text(row.name.isEmpty ? row.number : row.name).font(.headline)
                                Text([row.number, row.status ?? ""].filter { !$0.isEmpty }.joined(separator: " · "))
                                    .font(.caption).foregroundStyle(.secondary)
                            }
                            .frame(maxWidth: .infinity, alignment: .leading)
                        }
                        .buttonStyle(.plain)
                        if row.isExtension, model.profile?.features.contains("video_calls") == true {
                            Button("Video call", systemImage: "video") { model.dial(row.number, video: true) }
                                .labelStyle(.iconOnly)
                                .buttonStyle(.bordered)
                        }
                    }
                    .disabled(!engine.calls.isEmpty)
                }
            }
        }
        .task { await load() }
    }

    private func load() async {
        guard let api = model.api else { return }
        loading = contacts.isEmpty
        defer { loading = false }
        do {
            contacts = try await api.directory()
            failure = nil
        } catch is CancellationError {
            return
        } catch { failure = error.localizedDescription }
    }
}

@MainActor
struct PhoneRecents: View {
    @EnvironmentObject private var model: FreePhoneModel
    @EnvironmentObject private var engine: ApplePhoneEngine
    @State private var calls: [PhoneCallRecord] = []
    @State private var failure: String?
    @State private var loading = true

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            PhoneSectionHeader(title: "Recents", subtitle: "Calls on this extension") { await load() }
            if let failure {
                PhoneListStatus(message: failure)
            } else if loading {
                ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
            } else if calls.isEmpty {
                PhoneListStatus(message: "No recent calls.")
            } else {
                List(calls) { row in
                    Button { model.dial(row.number) } label: {
                        HStack(spacing: 12) {
                            Image(systemName: row.direction == "outgoing" ? "arrow.up.right" : "arrow.down.left")
                                .foregroundStyle(row.direction == "missed" ? Color.red : .secondary)
                            VStack(alignment: .leading, spacing: 3) {
                                Text(row.name.flatMap { $0.isEmpty ? nil : $0 } ?? row.number).font(.headline)
                                Text("\(row.direction.capitalized) · \(row.startedAt.phoneDate) · \(row.duration)s")
                                    .font(.caption).foregroundStyle(.secondary)
                            }
                            Spacer()
                            Image(systemName: "phone").accessibilityHidden(true)
                        }
                    }
                    .buttonStyle(.plain)
                    .disabled(!engine.calls.isEmpty)
                }
            }
        }
        .task { await load() }
    }

    private func load() async {
        guard let api = model.api else { return }
        model.flushCalls()
        loading = calls.isEmpty
        defer { loading = false }
        do {
            calls = try await api.calls()
            failure = nil
        } catch is CancellationError {
            return
        } catch { failure = error.localizedDescription }
    }
}

@MainActor
struct PhoneMailbox: View {
    @EnvironmentObject private var model: FreePhoneModel
    @EnvironmentObject private var engine: ApplePhoneEngine
    let isShowing: Bool
    @State private var messages: [PhoneVoicemail] = []
    @State private var loading = true
    @State private var failure: String?
    @State private var deleting: PhoneVoicemail?
    @StateObject private var audio = PhoneMessageAudio()

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            PhoneSectionHeader(title: "Voicemail", subtitle: "Messages for this extension") { await load() }
            if let failure {
                PhoneListStatus(message: failure)
            } else if loading {
                ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
            } else if messages.isEmpty {
                PhoneListStatus(message: "Your mailbox is empty.")
            } else {
                List(messages) { message in
                    VStack(alignment: .leading, spacing: 9) {
                        let caller = message.callerName.isEmpty ? message.callerNumber : message.callerName
                        Text((message.read ? "" : "New · ") + (caller.isEmpty ? "Unknown caller" : caller))
                            .font(.headline)
                        Text("\(message.createdAt.phoneDate) · \(message.duration)s")
                            .font(.caption).foregroundStyle(.secondary)
                        HStack {
                            Button(audio.current == message.id ? "Stop" : "Play",
                                   systemImage: audio.current == message.id ? "stop.fill" : "play.fill") {
                                if audio.current == message.id { audio.stop() } else { play(message) }
                            }
                            .disabled(!engine.calls.isEmpty)
                            Button("Mark read") { mutate(message, delete: false) }.disabled(message.read)
                            Button("Delete", systemImage: "trash", role: .destructive) { deleting = message }
                                .labelStyle(.iconOnly)
                        }
                        .buttonStyle(.bordered)
                    }
                    .padding(.vertical, 4)
                }
            }
        }
        .task { await load() }
        .onChange(of: isShowing) { _, visible in if !visible { audio.stop() } }
        .onChange(of: engine.calls) { _, active in if !active.isEmpty { audio.stop() } }
        .onDisappear { audio.stop() }
        .confirmationDialog("Delete this voicemail?", isPresented: Binding(
            get: { deleting != nil }, set: { if !$0 { deleting = nil } }
        ), titleVisibility: .visible, presenting: deleting) { message in
            Button("Delete voicemail", role: .destructive) { mutate(message, delete: true); deleting = nil }
            Button("Cancel", role: .cancel) { deleting = nil }
        }
    }

    private func play(_ message: PhoneVoicemail) {
        guard let profile = model.profile, let api = model.api, engine.calls.isEmpty else { return }
        audio.play(message.id, api: api) {
            self.isShowing && model.selectedID == profile.id && engine.calls.isEmpty
        } onPlaying: {
            mutate(message, delete: false)
        } onFailure: { model.banner = $0.localizedDescription }
    }

    private func mutate(_ message: PhoneVoicemail, delete: Bool) {
        guard let profile = model.profile, let api = model.api else { return }
        if delete, audio.current == message.id { audio.stop() }
        Task {
            do {
                if delete { try await api.deleteVoicemail(id: message.id) }
                else { try await api.markVoicemailRead(id: message.id) }
                if model.selectedID == profile.id { await load() }
            } catch { model.banner = error.localizedDescription }
        }
    }

    private func load() async {
        guard let api = model.api else { return }
        loading = messages.isEmpty
        defer { loading = false }
        do {
            messages = try await api.voicemail()
            failure = nil
        } catch is CancellationError {
            return
        } catch { failure = error.localizedDescription }
    }
}

@MainActor
final class PhoneMessageAudio: NSObject, ObservableObject, @preconcurrency AVAudioPlayerDelegate {
    @Published private(set) var current: UUID?
    private var player: AVAudioPlayer?
    private var file: URL?
    private var task: Task<Void, Never>?
    private var generation = UUID()

    func play(_ id: UUID, api: PhoneAPI, stillAllowed: @escaping () -> Bool,
              onPlaying: @escaping () -> Void, onFailure: @escaping (Error) -> Void) {
        stop()
        current = id
        let attempt = generation
        task = Task {
            do {
                let path = try await api.downloadVoicemail(id: id)
                guard !Task.isCancelled, attempt == generation, stillAllowed() else {
                    try? FileManager.default.removeItem(at: path)
                    if attempt == generation { stop() }
                    return
                }
                file = path
                let player = try AVAudioPlayer(contentsOf: path)
                self.player = player
                player.delegate = self
                guard player.play() else { throw PhoneUIError("This message could not be played.") }
                onPlaying()
            } catch {
                guard attempt == generation else { return }
                stop()
                if !(error is CancellationError) { onFailure(error) }
            }
        }
    }

    func stop() {
        generation = UUID()
        task?.cancel()
        task = nil
        player?.delegate = nil
        player?.stop()
        player = nil
        if let file { try? FileManager.default.removeItem(at: file) }
        file = nil
        current = nil
    }

    func audioPlayerDidFinishPlaying(_ player: AVAudioPlayer, successfully flag: Bool) {
        if player === self.player { stop() }
    }
}

@MainActor
struct PhoneSectionHeader: View {
    let title: String
    let subtitle: String
    let refresh: () async -> Void
    var body: some View {
        HStack {
            VStack(alignment: .leading, spacing: 3) {
                Text(title).font(.title2.bold()).accessibilityAddTraits(.isHeader)
                Text(subtitle).foregroundStyle(.secondary).font(.subheadline)
            }
            Spacer()
            Button("Refresh", systemImage: "arrow.clockwise") { Task { await refresh() } }
                .labelStyle(.iconOnly)
        }
        .padding(18)
    }
}

struct PhoneListStatus: View {
    let message: String
    var body: some View {
        Text(message)
            .multilineTextAlignment(.center)
            .foregroundStyle(.secondary)
            .padding(22)
            .frame(maxWidth: .infinity, maxHeight: .infinity)
    }
}
