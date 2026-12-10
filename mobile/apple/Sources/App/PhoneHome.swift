// SPDX-License-Identifier: AGPL-3.0-or-later
import SwiftUI

@MainActor
struct PhoneHome: View {
    @EnvironmentObject private var model: FreePhoneModel
    @EnvironmentObject private var engine: ApplePhoneEngine
    @Environment(\.scenePhase) private var scenePhase
    @AppStorage("phone.ringtone") private var ringtone = "System"
    @State private var destination: CallDestination?
    @State private var showVideo = false
    @State private var offeredVideoID: UUID?
    @State private var dtmf = false
    @State private var videoPrompted = false
    @State private var showParticipants = false

    private var active: ApplePhoneCall? {
        engine.calls.first { $0.id == engine.activeCallID }
            ?? engine.calls.first(where: { !$0.incoming || $0.state != .ringing })
            ?? engine.calls.first
    }

    var body: some View {
        Group {
            if model.storageBlocked {
                VStack(spacing: 16) {
                    Label("Unlock your saved accounts", systemImage: "lock.shield")
                        .font(.title2)
                    Button("Try again", action: model.loadProfiles)
                }
            } else if let profile = model.profile {
                VStack(spacing: 0) {
                    header(profile)
                    if let active { callPanel(active) }
                    if let error = engine.error, !error.isEmpty {
                        Text(error)
                            .font(.callout)
                            .foregroundStyle(.red)
                            .padding(8)
                    }
                    pages
                        .id(profile.id)
                }
            } else {
                welcome
            }
        }
        .tint(.indigo)
        .sheet(isPresented: $model.showSetup, onDismiss: { model.setup = nil }) {
            PhoneSetupView()
        }
        .sheet(item: $destination) { target in
            CallDestinationView(target: target) { value, consult in
                guard engine.activeCallID == target.callID else { return }
                switch target.mode {
                case .transfer: consult ? engine.consult(value) : engine.transfer(to: value)
                case .add: engine.addCall(value)
                }
            }
        }
        .sheet(isPresented: $showVideo) { videoScreen }
        .sheet(isPresented: $showParticipants) { PhoneConferenceParticipants() }
        .confirmationDialog("Switch to video?", isPresented: Binding(
            get: { offeredVideoID != nil },
            set: { if !$0 { offeredVideoID = nil } }
        ), titleVisibility: .visible) {
            Button("Start video") {
                Task {
                    await engine.respondToVideoOffer(true)
                    showVideo = engine.calls.contains(where: { $0.video })
                }
            }
            Button("Keep audio only", role: .cancel) { Task { await engine.respondToVideoOffer(false) } }
        }
        .onChange(of: engine.videoOfferID) { _, offer in offeredVideoID = offer }
        .alert("OpenWebPBX Free Phone", isPresented: Binding(
            get: { model.banner != nil },
            set: { if !$0 { model.banner = nil } }
        )) {
            Button("OK") { model.banner = nil }
        } message: { Text(model.banner ?? "") }
        .onChange(of: engine.calls) { _, calls in
            let videoConnected = calls.contains { $0.video && $0.state == .connected }
            let previouslyConnectedVideo = showVideo
            if !calls.contains(where: { $0.video && $0.state != .ringing }) { showVideo = false }
            if videoConnected && !previouslyConnectedVideo && !videoPrompted {
                videoPrompted = true
                showVideo = true
            }
            if calls.isEmpty {
                videoPrompted = false
                showParticipants = false
            }
            if calls.isEmpty { dtmf = false; destination = nil }
        }
        .onChange(of: scenePhase) { _, phase in
            if phase == .active { model.flushCalls() }
            #if os(iOS)
            if phase == .background { engine.suspendVideoCapture() }
            #endif
        }
        .onChange(of: ringtone, initial: true) { _, value in model.setRingtone(value) }
    }

    private var welcome: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 20) {
                Image("OpenWebPBXLogo")
                    .resizable()
                    .scaledToFit()
                    .frame(maxWidth: 170, maxHeight: 100)
                    .accessibilityHidden(true)
                Text("OpenWebPBX\nFree Phone")
                    .font(.system(.largeTitle, design: .rounded, weight: .bold))
                    .accessibilityAddTraits(.isHeader)
                Text("Use your OpenWeb extension to make calls, find your colleagues and listen to voicemail.")
                    .font(.title3)
                    .foregroundStyle(.secondary)
                Label(PhoneSetup.hostname, systemImage: "lock.shield")
                    .font(.footnote)
                Button { model.showSetup = true } label: {
                    Label("Connect your extension", systemImage: "qrcode")
                        .padding(.vertical, 6)
                }
                .buttonStyle(.borderedProminent)
                PhonePolicyLinks()
            }
            .frame(maxWidth: 490, alignment: .leading)
            .padding(30)
            .frame(maxWidth: .infinity)
        }
    }

    private func header(_ profile: PhoneProfile) -> some View {
        HStack(spacing: 10) {
            Image(systemName: "phone.circle.fill")
                .font(.system(size: 29))
                .foregroundStyle(.indigo)
                .accessibilityHidden(true)
            VStack(alignment: .leading, spacing: 2) {
                Text(profile.label).font(.headline)
                Text("Extension \(profile.account.extensionNumber) · \(engine.registration)")
                    .font(.caption)
                    .foregroundStyle(.secondary)
            }
            Spacer()
            Menu {
                ForEach(model.profiles) { row in
                    Button {
                        model.use(row.id)
                    } label: {
                        Label("\(row.label) · \(row.account.extensionNumber)",
                              systemImage: row.id == model.selectedID ? "checkmark" : "person.crop.circle")
                    }
                }
                Button("Add extension", systemImage: "person.badge.plus") { model.showSetup = true }
            } label: { Label("Extensions", systemImage: "person.crop.circle") }
            .labelStyle(.iconOnly)
            .disabled(!engine.calls.isEmpty)
        }
        .padding(.horizontal, 18)
        .padding(.vertical, 9)
        .background(.regularMaterial)
    }

    private var pages: some View {
        #if os(macOS)
        HStack(spacing: 0) {
            VStack(alignment: .leading, spacing: 8) {
                ForEach(PhonePage.allCases) { page in
                    Button { model.page = page } label: {
                        Label(page.rawValue, systemImage: page.icon)
                            .padding(.horizontal, 12)
                            .padding(.vertical, 9)
                            .frame(maxWidth: .infinity, alignment: .leading)
                            .background(model.page == page ? Color.indigo.opacity(0.16) : .clear,
                                        in: RoundedRectangle(cornerRadius: 10))
                    }
                    .buttonStyle(.plain)
                    .accessibilityAddTraits(model.page == page ? .isSelected : [])
                }
                Spacer()
            }
            .padding(12)
            .frame(width: 168)
            .background(.regularMaterial)
            Divider()
            pageBody(model.page).frame(maxWidth: .infinity, maxHeight: .infinity)
        }
        #else
        TabView(selection: $model.page) {
            ForEach(PhonePage.allCases) { page in
                pageBody(page)
                    .tabItem { Label(page.rawValue, systemImage: page.icon) }
                    .tag(page)
            }
        }
        #endif
    }

    @ViewBuilder
    private func pageBody(_ page: PhonePage) -> some View {
        switch page {
        case .keypad: PhoneKeypad()
        case .contacts: PhoneContacts()
        case .recents: PhoneRecents()
        case .voicemail: PhoneMailbox(isShowing: model.page == .voicemail)
        case .settings: PhoneSettings()
        }
    }

    private func callPanel(_ call: ApplePhoneCall) -> some View {
        let held = engine.isConferenceOnHold || call.state == .held
        let connected = call.state == .connected
        let canHold = held || connected || engine.isConference
        return VStack(alignment: .leading, spacing: 8) {
            HStack {
                VStack(alignment: .leading, spacing: 1) {
                    Text(call.number.isEmpty ? "Unknown caller" : call.number)
                        .font(.headline)
                    let extensionNumber = model.profiles.first(where: { $0.id == call.profileID })?.account.extensionNumber
                    let state = engine.isConference ? "Conference" : call.state.rawValue
                    Text(extensionNumber.map { "\(state) · Extension \($0)" } ?? state)
                        .foregroundStyle(.secondary).font(.caption)
                }
                Spacer()
                if call.incoming && call.state == .ringing {
                    Button("Answer", systemImage: "phone.fill") { model.answer(call, video: false) }
                        .buttonStyle(.borderedProminent)
                        .tint(.green)
                    if call.video {
                        Button("Answer video", systemImage: "video.fill") {
                            model.answer(call, video: true)
                        }
                        .labelStyle(.iconOnly)
                    }
                }
                Button(engine.isConference || engine.isConferenceOnHold ? "End conference" :
                       call.state == .ringing ? "Decline" : "End call", systemImage: "phone.down.fill") {
                    model.hangUp(call)
                }
                .labelStyle(.iconOnly)
                .buttonStyle(.borderedProminent)
                .tint(.red)
                .accessibilityHint("Disconnects this call")
            }
            if call.state != .ringing {
                Button {
                    engine.setHold(!held, id: call.id)
                } label: {
                    Label(held ? "Resume Call" : "Call Hold", systemImage: held ? "play.fill" : "pause.fill")
                        .frame(maxWidth: .infinity)
                }
                .buttonStyle(.bordered)
                .disabled(!canHold)
                ScrollView(.horizontal, showsIndicators: false) {
                    HStack(spacing: 10) {
                        Button(engine.isMuted ? "Unmute" : "Mute",
                               systemImage: engine.isMuted ? "mic.slash.fill" : "mic.fill") {
                            engine.mute(!engine.isMuted, id: call.id)
                        }
                        #if os(iOS)
                        Button(engine.speakerEnabled ? "Earpiece" : "Speaker", systemImage: "speaker.wave.2") {
                            engine.speaker(!engine.speakerEnabled)
                        }
                        #endif
                        Button("Digits", systemImage: "circle.grid.3x3") { dtmf.toggle() }
                        if call.video {
                            Button("Video", systemImage: "video.fill") { showVideo = true }
                        }
                        Menu {
                            Button("Transfer", systemImage: "arrow.turn.up.right") {
                                destination = CallDestination(mode: .transfer, callID: call.id)
                            }
                            .disabled(!engine.canAddCall)
                            Button("Add Call", systemImage: "phone.badge.plus") {
                                destination = CallDestination(mode: .add, callID: call.id)
                            }
                            .disabled(!engine.canAddCall)
                            Button("Transfer now") { engine.completeTransfer() }
                                .disabled(!engine.canCompleteTransfer)
                            if engine.isConsulting {
                                Button("Cancel transfer") { engine.cancelConsultation() }
                            }
                            if !call.video, engine.calls.count == 1, connected,
                               model.profiles.first(where: { $0.id == call.profileID })?.features.contains("video_calls") == true {
                                Button("Turn on video", systemImage: "video") {
                                    Task { await engine.setVideo(true) }
                                }
                            }
                        } label: { Label("Call actions", systemImage: "ellipsis.circle") }
                    }
                    .buttonStyle(.bordered)
                    .font(.subheadline)
                }
            }
            if engine.canMergeCalls {
                Button("Merge Calls for Conference", systemImage: "person.2.fill") { engine.mergeCalls() }
                    .buttonStyle(.borderedProminent)
            }
            if engine.isConference || engine.isConferenceOnHold {
                Button("Participants", systemImage: "person.2") { showParticipants = true }
            }
            ForEach(engine.isConference || engine.isConferenceOnHold ? [] : engine.calls.filter { $0.id != call.id }) { other in
                HStack {
                    Text("\(other.number) · \(other.state.rawValue)").font(.subheadline)
                    Spacer()
                    if other.state == .ringing {
                        Button("Answer") { model.answer(other, video: false) }
                    } else if other.state == .held {
                        Button("Switch") { engine.switchCall(other.id) }
                    }
                    if !engine.isConference {
                        Button("End", systemImage: "phone.down") { model.hangUp(other) }
                            .foregroundStyle(.red)
                    }
                }
            }
            if dtmf && call.state == .connected {
                LazyVGrid(columns: Array(repeating: GridItem(.flexible()), count: 6)) {
                    ForEach(Array("123456789*0#"), id: \.self) { digit in
                        Button(String(digit)) { engine.sendDigit(digit) }
                            .buttonStyle(.bordered)
                            .accessibilityHint("Send this digit to the caller")
                    }
                }
            }
        }
        .padding(.horizontal, 18)
        .padding(.vertical, 10)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(.indigo.opacity(0.07))
    }

    private var videoScreen: some View {
        VStack(spacing: 15) {
            AppleCallVideoSurface(engine: engine)
                .frame(minHeight: 220)
            HStack {
                Button(engine.cameraEnabled ? "Camera off" : "Camera on",
                       systemImage: engine.cameraEnabled ? "video.slash" : "video") {
                    let enabled = !engine.cameraEnabled
                    Task { await engine.turnCamera(enabled) }
                }
                #if os(iOS)
                Button("Flip camera", systemImage: "camera.rotate") { engine.switchCamera() }
                    .disabled(!engine.cameraEnabled)
                #endif
                Button("Audio only") { Task { await engine.setVideo(false) } }
                Button("Back to call") { showVideo = false }
            }
            .padding(.bottom, 14)
        }
        .frame(minWidth: 300, minHeight: 300)
        .padding(18)
    }


}

@MainActor
private struct PhoneConferenceParticipants: View {
    @EnvironmentObject private var engine: ApplePhoneEngine
    @Environment(\.dismiss) private var dismiss

    var body: some View {
        VStack(alignment: .leading, spacing: 14) {
            Text("Participants").font(.title2.bold())
            ForEach(engine.calls) { call in
                HStack {
                    Text(call.number.isEmpty ? "Unknown caller" : call.number)
                    Spacer()
                    let muted = engine.participantMuted(call.id)
                    Button(muted ? "Unmute sound" : "Mute sound") {
                        engine.muteParticipant(call.id, muted: !muted)
                    }
                    .disabled(!engine.isConference)
                    Button("Remove", role: .destructive) { engine.endParticipant(call.id) }
                }
            }
            Button("Done") { dismiss() }
        }
        .padding(22)
        .frame(minWidth: 300, idealWidth: 430)
        .onChange(of: engine.isConference) { _, active in
            if !active && !engine.isConferenceOnHold { dismiss() }
        }
    }
}

struct CallDestination: Identifiable {
    enum Mode { case add, transfer }
    let id = UUID()
    let mode: Mode
    let callID: UUID
}

struct CallDestinationView: View {
    @Environment(\.dismiss) private var dismiss
    let target: CallDestination
    let complete: (String, Bool) -> Void
    @State private var value = ""
    var body: some View {
        VStack(alignment: .leading, spacing: 16) {
            Text(target.mode == .transfer ? "Transfer call" : "Add call").font(.headline)
            TextField("Extension or telephone number", text: $value)
                .textFieldStyle(.roundedBorder)
            if target.mode == .transfer {
                Button("Talk first") { submit(consult: true) }
                    .disabled(value.isEmpty)
            }
            HStack {
                Button("Cancel", role: .cancel) { dismiss() }
                Spacer()
                Button(target.mode == .transfer ? "Transfer now" : "Call") { submit(consult: false) }
                    .buttonStyle(.borderedProminent)
                    .disabled(value.isEmpty)
            }
        }
        .padding(24)
        .frame(minWidth: 290, idealWidth: 360)
    }

    private func submit(consult: Bool) { complete(value, consult); dismiss() }
}

struct PhonePolicyLinks: View {
    var body: some View {
        VStack(alignment: .leading, spacing: 10) {
            Link("Terms", destination: URL(string: "https://openwebpbx.com/terms")!)
            Link("Privacy", destination: URL(string: "https://openwebpbx.com/privacy")!)
            Link("Delete an account", destination: URL(string: "https://openwebpbx.com/delete")!)
        }
        .font(.callout)
    }
}
