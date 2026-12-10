// SPDX-License-Identifier: AGPL-3.0-or-later
import AVFoundation
import Combine
import Foundation
import Network
import linphonesw
#if os(iOS)
import UIKit
#endif

/// All SDK access happens on the main run loop. Linphone configuration is in memory;
/// only the app's Keychain-backed profile store persists credentials.
@MainActor
final class ApplePhoneEngine: ObservableObject {
    @Published private(set) var registration = "Disconnected"
    @Published private(set) var registrationStates: [UUID: String] = [:]
    @Published private(set) var calls: [ApplePhoneCall] = []
    @Published private(set) var activeCallID: UUID?
    @Published private(set) var isMuted = false
    @Published private(set) var speakerEnabled = false
    @Published private(set) var isConference = false
    @Published private(set) var isConferenceOnHold = false
    @Published private(set) var videoOfferID: UUID?
    @Published private(set) var cameraEnabled = false
    @Published private(set) var audioOutputs: [AppleAudioOutput] = []
    @Published private(set) var selectedOutputID: String?
    @Published private(set) var isTransferring = false
    @Published private(set) var isConsulting = false
    @Published var error: String?

    var onCallFinished: ((AppleFinishedCall) -> Void)?

    private(set) var core: Core?
    private var delegate: CoreDelegateStub?
    private var iteration: Timer?
    private let monitor = NWPathMonitor()
    private var networkOnline: Bool?
    private var interfaces: Set<String> = []
    private var networkRecovery: Task<Void, Never>?
    private var retryRegistration: Task<Void, Never>?
    private var retryInterval = 2
    private var selectedProfileID: UUID?
    private var pendingProfiles: ([PhoneProfile], UUID?)?
    private var registrations: [UUID: Registration] = [:]
    private var sessions: [UUID: Session] = [:]
    private var order: [UUID] = []
    private var afterPause: PauseAction?
    private var pauseTimeout: Task<Void, Never>?
    private var resumeAfterLatePause: Set<UUID> = []
    private var transferID: UUID?
    private var transferTimeout: Task<Void, Never>?
    private var consultationID: UUID?
    private var consultationTargetID: UUID?
    private var conference: Conference?
    private var conferenceLegs: Set<UUID> = []
    private var videoTimeout: Task<Void, Never>?
    private var ringtoneURL: URL?
    private var defaultRingtone: String?
    private var remoteSurface: AnyObject?
    private var previewSurface: AnyObject?

    #if os(iOS)
    private var systemAudioCalls = Set<UUID>()
    private var routeObserver: NSObjectProtocol?
    #endif

    private struct Registration {
        var profile: PhoneProfile
        let account: Account
        let auth: AuthInfo
    }

    private struct Session {
        let native: Call
        let profileID: UUID
        let number: String
        let incoming: Bool
        let createdAt = Date()
        var connectedAt: Date?
        var endedLocally = false
        var manuallyHeld = false
    }

    private struct PauseAction {
        let owner: UUID
        let action: () throws -> Void
        let onFailure: ((Error) -> Void)?
    }

    init() {
        monitor.pathUpdateHandler = { [weak self] path in
            let online = path.status == .satisfied
            let interfaces = Set(path.availableInterfaces.filter { path.usesInterfaceType($0.type) }.map(\.name))
            Task { @MainActor [weak self] in
                self?.networkChanged(online: online, interfaces: interfaces)
            }
        }
        monitor.start(queue: DispatchQueue(label: "com.openweb.pbx.network"))
        #if os(iOS)
        routeObserver = NotificationCenter.default.addObserver(
            forName: AVAudioSession.routeChangeNotification, object: nil, queue: .main
        ) { [weak self] _ in
            Task { @MainActor [weak self] in self?.refreshAudioOutputs() }
        }
        #endif
    }

    deinit {
        monitor.cancel()
        iteration?.invalidate()
        #if os(iOS)
        if let routeObserver { NotificationCenter.default.removeObserver(routeObserver) }
        #endif
    }

    var canAddCall: Bool {
        !isConsulting && singleCallReady
    }

    var canMergeCalls: Bool {
        !isConsulting && mergeable
    }

    var canCompleteTransfer: Bool {
        guard !isTransferring, afterPause == nil, sessions.count == 2,
              let original = consultationID, let target = consultationTargetID else { return false }
        return sessions[original]?.native.state == .Paused && sessions[target]?.native.state == .StreamsRunning
    }

    private var singleCallReady: Bool {
        guard !isTransferring, afterPause == nil, !isConference, !isConferenceOnHold,
              sessions.count == 1, let id = activeCallID, let call = sessions[id]?.native else { return false }
        return call.state == .StreamsRunning || call.state == .Paused
    }

    private var mergeable: Bool {
        let legs = sessions.values
        return legs.count == 2 && Set(legs.map(\.profileID)).count == 1 &&
            !isTransferring && !isConference && afterPause == nil &&
            legs.allSatisfy { $0.connectedAt != nil && [.StreamsRunning, .Paused].contains($0.native.state) }
    }

    func connect(_ profile: PhoneProfile) {
        syncProfiles([profile], selected: profile.id)
    }

    func syncProfiles(_ profiles: [PhoneProfile], selected: UUID?) {
        // Account removal would revoke an active call's SIP and media identity.
        guard sessions.isEmpty, core?.calls.isEmpty != false else {
            pendingProfiles = (profiles, selected)
            return
        }
        pendingProfiles = nil
        selectedProfileID = selected
        let profiles = profiles.filter { (try? $0.validate()) != nil }
        guard !profiles.isEmpty else {
            stopCore()
            return
        }
        do {
            let core = try startCore()
            for id in Array(registrations.keys) {
                guard let existing = registrations[id] else { continue }
                if let next = profiles.first(where: { $0.id == id }),
                   sameConnection(existing.profile, next) {
                    registrations[id]?.profile = next
                } else {
                    registrations.removeValue(forKey: id)
                    core.removeAccount(account: existing.account)
                    core.removeAuthInfo(info: existing.auth)
                    registrationStates.removeValue(forKey: id)
                }
            }
            for profile in profiles where registrations[profile.id] == nil {
                do {
                    try addProfile(profile, core: core)
                } catch {
                    registrationStates[profile.id] = "Connection could not be set up"
                }
            }
            core.defaultAccount = selected.flatMap { registrations[$0]?.account }
            refreshRegistration()
        } catch {
            registration = "Phone could not start"
            self.error = "The calling service could not start. Try reconnecting from Accounts."
        }
    }

    func disconnect() {
        syncProfiles([], selected: nil)
    }

    func reconnect() {
        guard sessions.isEmpty else {
            error = "Finish your calls before reconnecting."
            return
        }
        guard networkOnline != false else {
            refreshRegistration()
            return
        }
        retryRegistration?.cancel()
        retryRegistration = nil
        retryInterval = 2
        core?.refreshRegisters()
        for id in registrations.keys { registrationStates[id] = "Connecting…" }
        refreshRegistration()
    }

    func dismissError() {
        error = nil
    }

    private func startCore() throws -> Core {
        if let core { return core }
        let factory = Factory.Instance
        let config = try factory.createConfigFromString(data: """
        [sip]
        store_auth_info=0
        auto_net_state_mon=0
        [storage]
        backend=null
        [rtp]
        symmetric=1
        [misc]
        conference_type=local
        """)
        let core = try factory.createCoreWithConfig(config: config, systemContext: nil)
        core.setUserAgent(name: "OpenWebPBX-Apple", version: "1.0.0")
        core.maxCalls = 2
        core.registerOnlyWhenNetworkIsUp = true
        core.verifyServerCertificates(yesno: true)
        core.verifyServerCn(yesno: true)
        try core.setMediaencryption(newValue: .SRTP)
        core.mediaEncryptionMandatory = true
        core.srtpCryptoSuites = "AES_CM_128_HMAC_SHA1_80"
        core.echoCancellationEnabled = true
        core.useRfc2833ForDtmf = true
        core.useInfoForDtmf = false
        core.pushNotificationEnabled = false
        core.disableCallRinging(yesno: true)
        core.videoDisplayEnabled = true
        core.videoCaptureEnabled = false
        core.videoPreviewEnabled = false
        core.preferredFramerate = 15
        let videoPolicy = try factory.createVideoActivationPolicy()
        videoPolicy.automaticallyAccept = false
        videoPolicy.automaticallyInitiate = false
        core.videoActivationPolicy = videoPolicy
        let transports = try factory.createTransports()
        transports.udpPort = 0
        transports.tcpPort = 0
        transports.dtlsPort = 0
        transports.tlsPort = -1
        try core.setTransports(newValue: transports)
        #if os(macOS)
        core.autoIterateEnabled = false
        core.videoDisplayFilter = "MSOSXGLDisplay"
        #else
        core.autoIterateEnabled = true
        #endif

        let delegate = CoreDelegateStub(
            onCallStateChanged: { [weak self] source, call, state, _ in
                // A re-INVITE must be deferred before the SDK returns from this callback.
                // The SDK Core is driven by the iOS main timer or our macOS main timer.
                let deferred = state == .UpdatedByRemote && MainActor.assumeIsolated {
                    guard let self, self.core === source, self.offeredVideo(call), call.currentParams?.videoEnabled != true else { return false }
                    do {
                        try call.deferUpdate()
                        return true
                    } catch {
                        return false
                    }
                }
                DispatchQueue.main.async {
                    guard let self, self.core === source else { return }
                    self.stateChanged(call, state: state, deferredVideo: deferred)
                }
            },
            onTransferStateChanged: { [weak self] source, call, state in
                DispatchQueue.main.async {
                    guard let self, self.core === source else { return }
                    self.transferChanged(call, state: state)
                }
            },
            onAudioDeviceChanged: { [weak self] source, _ in
                DispatchQueue.main.async {
                    guard let self, self.core === source else { return }
                    self.refreshAudioOutputs()
                }
            },
            onAudioDevicesListUpdated: { [weak self] source in
                DispatchQueue.main.async {
                    guard let self, self.core === source else { return }
                    self.refreshAudioOutputs()
                }
            },
            onAccountRegistrationStateChanged: { [weak self] source, account, state, _ in
                DispatchQueue.main.async {
                    guard let self, self.core === source else { return }
                    self.registrationChanged(account, state: state)
                }
            }
        )
        core.addDelegate(delegate: delegate)
        try core.start()
        self.core = core
        self.delegate = delegate
        core.networkReachable = networkOnline ?? true
        defaultRingtone = core.ring
        applyRingtone()
        #if os(macOS)
        let timer = Timer(timeInterval: 0.02, repeats: true) { [weak self] _ in
            MainActor.assumeIsolated { self?.core?.iterate() }
        }
        RunLoop.main.add(timer, forMode: .common)
        iteration = timer
        #endif
        refreshAudioOutputs()
        return core
    }

    private func stopCore() {
        iteration?.invalidate()
        iteration = nil
        retryRegistration?.cancel()
        retryRegistration = nil
        networkRecovery?.cancel()
        let retiring = core
        core = nil
        if let delegate { retiring?.removeDelegate(delegate: delegate) }
        retiring?.stop()
        delegate = nil
        registrations = [:]
        registrationStates = [:]
        registration = "Disconnected"
        audioOutputs = []
        selectedOutputID = nil
    }

    private func sameConnection(_ lhs: PhoneProfile, _ rhs: PhoneProfile) -> Bool {
        lhs.sip.server == rhs.sip.server && lhs.sip.port == rhs.sip.port &&
        lhs.sip.domain == rhs.sip.domain && lhs.sip.username == rhs.sip.username &&
        lhs.sip.authUsername == rhs.sip.authUsername && lhs.sip.password == rhs.sip.password &&
        lhs.network?.stunEnabled == rhs.network?.stunEnabled && lhs.network?.stunServer == rhs.network?.stunServer
    }

    private func addProfile(_ profile: PhoneProfile, core: Core) throws {
        try profile.validate()
        let sip = profile.sip
        let factory = Factory.Instance
        let params = try core.createAccountParams()
        params.idkey = profile.id.uuidString
        try params.setIdentityaddress(newValue: factory.createAddress(addr: "sip:\(sip.username)@\(sip.domain)"))
        let proxy = try factory.createAddress(addr: "sip:\(sip.server):\(sip.port);transport=tls")
        try params.setServeraddress(newValue: proxy)
        try params.setRoutesaddresses(newValue: [proxy])
        params.outboundProxyEnabled = true
        params.registerEnabled = true
        params.unregisterAtStopEnabled = true
        params.expires = 300
        params.pushNotificationAllowed = false
        params.remotePushNotificationAllowed = false
        if profile.network?.stunEnabled == true, let server = profile.network?.stunServer, !server.isEmpty {
            let nat = try core.createNatPolicy()
            nat.stunServer = server
            nat.stunEnabled = true
            nat.iceEnabled = false
            params.natPolicy = nat
        }
        let auth = try factory.createAuthInfo(
            username: sip.username, userid: sip.authUsername, passwd: sip.password,
            ha1: nil, realm: sip.domain, domain: sip.domain
        )
        let account = try core.createAccount(params: params)
        core.addAuthInfo(info: auth)
        registrations[profile.id] = Registration(profile: profile, account: account, auth: auth)
        registrationStates[profile.id] = "Connecting…"
        do {
            try core.addAccount(account: account)
        } catch {
            registrations.removeValue(forKey: profile.id)
            core.removeAuthInfo(info: auth)
            throw error
        }
    }

    private func registrationChanged(_ account: Account, state: RegistrationState) {
        guard let key = account.params?.idkey, let id = UUID(uuidString: key),
              registrations[id]?.account === account else { return }
        switch state {
        case .Ok:
            registrationStates[id] = "Connected"
            retryInterval = 2
        case .Cleared:
            registrationStates[id] = "Disconnected"
        case .Failed:
            registrationStates[id] = "Could not connect. Check this account and try again."
            if networkOnline != false, sessions.isEmpty, retryRegistration == nil {
                let wait = retryInterval
                retryInterval = min(wait * 2, 60)
                retryRegistration = Task { [weak self] in
                    try? await Task.sleep(for: .seconds(wait))
                    guard !Task.isCancelled, let self else { return }
                    self.retryRegistration = nil
                    guard self.networkOnline != false, self.sessions.isEmpty else { return }
                    self.core?.refreshRegisters()
                }
            }
        case .Refreshing:
            registrationStates[id] = "Connected"
        case .None, .Progress:
            registrationStates[id] = "Connecting…"
        }
        refreshRegistration()
    }

    private func refreshRegistration() {
        if let id = selectedProfileID {
            registration = networkOnline == false ? "No network connection" : (registrationStates[id] ?? "Disconnected")
        } else {
            registration = "Disconnected"
        }
    }

    private func networkChanged(online: Bool, interfaces newInterfaces: Set<String>) {
        guard online != networkOnline || newInterfaces != interfaces else { return }
        let wasOnline = networkOnline != false
        networkOnline = online
        interfaces = newInterfaces
        networkRecovery?.cancel()
        retryRegistration?.cancel()
        retryRegistration = nil
        if online {
            if wasOnline, sessions.isEmpty { core?.networkReachable = false }
            core?.networkReachable = true
            core?.refreshRegisters()
        } else {
            core?.networkReachable = false
            networkRecovery = Task { [weak self] in
                try? await Task.sleep(for: .seconds(30))
                guard !Task.isCancelled, let self, self.networkOnline == false, !self.sessions.isEmpty else { return }
                self.error = "The connection was lost. Please call again."
                try? self.core?.terminateAllCalls()
            }
        }
        refreshRegistration()
    }

    static func number(_ raw: String) throws -> String {
        let number = raw.filter { !" -()".contains($0) }
        let leadingPlus = number.first == "+"
        let digits = leadingPlus ? number.dropFirst() : number[...]
        guard (1...32).contains(number.count), !digits.isEmpty,
              digits.allSatisfy({ "0123456789*#".contains($0) }),
              !leadingPlus || digits.allSatisfy({ "0123456789".contains($0) }) else {
            throw PhoneCallProblem.message("Enter a phone number or extension.")
        }
        return number
    }

    private func destination(_ raw: String, profile: PhoneProfile) throws -> Address {
        let number = try Self.number(raw).replacingOccurrences(of: "#", with: "%23")
        return try Factory.Instance.createAddress(addr: "sip:\(number)@\(profile.sip.domain)")
    }

    private func showFailure(_ failure: Error, fallback: String) {
        error = (failure as? PhoneCallProblem)?.errorDescription ?? fallback
    }

    private func check(_ condition: Bool, _ message: String) throws {
        guard condition else { throw PhoneCallProblem.message(message) }
    }

    private func microphoneAllowed() async -> Bool {
        let granted = await AVCaptureDevice.requestAccess(for: .audio)
        if !granted { error = "Allow microphone access in Settings to make or answer calls." }
        return granted
    }

    private func cameraAllowed() async -> Bool {
        let granted = await AVCaptureDevice.requestAccess(for: .video)
        if !granted { error = "Allow camera access in Settings to use video calls." }
        return granted
    }

    @discardableResult
    func call(_ number: String, video: Bool = false) async -> Bool {
        guard await microphoneAllowed() else { return false }
        if video, !(await cameraAllowed()) { return false }
        do {
            try check(sessions.isEmpty && core?.calls.isEmpty != false, "Finish your current calls first.")
            guard let profileID = selectedProfileID else {
                throw PhoneCallProblem.message("Choose a connected account.")
            }
            try dial(number, profileID: profileID, video: video)
            return true
        } catch {
            showFailure(error, fallback: "The call could not start.")
            return false
        }
    }

    @discardableResult
    func answer(_ id: UUID? = nil, video: Bool = false, systemAudio: Bool = false) async -> Bool {
        guard await microphoneAllowed() else { return false }
        if video, !(await cameraAllowed()) { return false }
        guard let target = id ?? calls.first(where: { $0.state == .ringing })?.id,
              let incoming = sessions[target], incoming.native.state == .IncomingReceived else {
            error = "That call is no longer ringing."
            return false
        }
        do {
            try check(!isConference && !isConferenceOnHold && !isTransferring, "Finish the current call action first.")
            try check(!video || sessions.count == 1, "Answer with audio while another call is open.")
            let accept = { [self] in
                guard let core, sessions[target]?.native.state == .IncomingReceived else {
                    throw PhoneCallProblem.message("That call is no longer ringing.")
                }
                if video {
                    try check(offeredVideo(incoming.native), "The caller hasn’t offered video.")
                    try ensureVideo(profileID: incoming.profileID)
                }
                #if os(iOS)
                if systemAudio {
                    systemAudioCalls.insert(target)
                    core.callkitEnabled = true
                    core.configureAudioSession()
                }
                #endif
                do {
                    let params = try core.createCallParams(call: incoming.native)
                    configure(params, video: video)
                    if video { core.videoCaptureEnabled = true }
                    try incoming.native.acceptWithParams(params: params)
                    activeCallID = target
                    refreshCalls()
                } catch {
                    if video { stopCamera() }
                    #if os(iOS)
                    if systemAudio {
                        systemAudioCalls.remove(target)
                        if systemAudioCalls.isEmpty { core.callkitEnabled = false }
                    }
                    #endif
                    throw error
                }
            }
            if let activeCallID, activeCallID != target {
                return await withCheckedContinuation { continuation in
                    do {
                        try pauseThen(activeCallID, onFailure: { _ in continuation.resume(returning: false) }) {
                            try accept()
                            continuation.resume(returning: true)
                        }
                    } catch {
                        showFailure(error, fallback: "The ringing call could not be answered.")
                        continuation.resume(returning: false)
                    }
                }
            }
            try accept()
            return true
        } catch {
            showFailure(error, fallback: "The call could not be answered.")
            return false
        }
    }

    private func dial(_ number: String, profileID: UUID, video: Bool = false, consultation: Bool = false) throws {
        guard let core, let registration = registrations[profileID], networkOnline != false,
              [.Ok, .Refreshing].contains(registration.account.state) else {
            throw PhoneCallProblem.message("Wait until this account is connected.")
        }
        if video { try ensureVideo(profileID: profileID) }
        let address = try destination(number, profile: registration.profile)
        let params = try core.createCallParams(call: nil)
        params.account = registration.account
        configure(params, video: video)
        if video { core.videoCaptureEnabled = true }
        error = nil
        guard let outgoing = core.inviteAddressWithParams(addr: address, params: params) else {
            if video { stopCamera() }
            throw PhoneCallProblem.message("The call could not start.")
        }
        let id = track(outgoing, profileID: profileID)
        if consultation { consultationTargetID = id }
        activeCallID = id
        refreshCalls()
    }

    private func configure(_ params: CallParams, video: Bool) {
        params.mediaEncryption = .SRTP
        params.audioEnabled = true
        params.videoEnabled = video
        params.cameraEnabled = video
        if video { params.videoDirection = .SendRecv }
    }

    private func track(_ call: Call, profileID: UUID) -> UUID {
        if let id = sessionID(call) { return id }
        let id = UUID()
        let remote = call.remoteAddress?.username ?? "Unknown caller"
        let number = remote.replacingOccurrences(of: "%23", with: "#")
        sessions[id] = Session(
            native: call, profileID: profileID, number: number,
            incoming: call.dir == .Incoming
        )
        order.append(id)
        return id
    }

    private func sessionID(_ call: Call) -> UUID? {
        sessions.first(where: { $0.value.native.getCobject == call.getCobject })?.key
    }

    private func profileID(_ call: Call) -> UUID? {
        guard call.dir == .Incoming else {
            let value = call.currentParams?.account?.params?.idkey ?? call.params?.account?.params?.idkey
            guard let value, let id = UUID(uuidString: value), registrations[id] != nil else { return nil }
            return id
        }
        guard let target = call.toAddress else { return nil }
        let identity = registrations.filter {
            $0.value.profile.sip.username == target.username &&
            $0.value.profile.sip.domain.caseInsensitiveCompare(target.domain ?? "") == .orderedSame
        }.keys
        return identity.count == 1 ? identity.first : nil
    }

    private func stateChanged(_ call: Call, state: Call.State, deferredVideo: Bool) {
        let id: UUID
        if let tracked = sessionID(call) {
            id = tracked
        } else if [.IncomingReceived, .OutgoingInit].contains(state), let profile = profileID(call) {
            id = track(call, profileID: profile)
        } else {
            if state == .IncomingReceived { try? call.decline(reason: .Forbidden) }
            if state == .Released { applyDeferredProfiles() }
            return
        }

        switch state {
        case .IncomingReceived:
            if activeCallID == nil { activeCallID = id }
        case .Connected, .StreamsRunning:
            if sessions[id]?.connectedAt == nil { sessions[id]?.connectedAt = Date() }
            if activeCallID == nil { activeCallID = id }
            if state == .StreamsRunning, call.currentParams?.videoEnabled != true, sessions.count == 1 { stopCamera() }
        case .Paused:
            if let queued = afterPause, queued.owner == id {
                afterPause = nil
                pauseTimeout?.cancel()
                do { try queued.action() }
                catch {
                    restore(id)
                    queued.onFailure?(error)
                    showFailure(error, fallback: "The call action failed. Your original call is still available.")
                }
            } else if resumeAfterLatePause.remove(id) != nil {
                restore(id)
            }
        case .UpdatedByRemote:
            if deferredVideo { handleVideoOffer(call, id: id) }
        case .Error, .End, .Released:
            finish(id, failed: state == .Error)
        default:
            break
        }
        refreshCalls()
    }

    private func finish(_ id: UUID, failed: Bool) {
        guard let session = sessions.removeValue(forKey: id) else { return }
        order.removeAll { $0 == id }
        resumeAfterLatePause.remove(id)
        if let pending = afterPause, pending.owner == id {
            pauseTimeout?.cancel()
            afterPause = nil
            pending.onFailure?(PhoneCallProblem.message("Your original call ended."))
        }
        if transferID == id { clearTransfer() }
        if consultationID == id || consultationTargetID == id { clearConsultation() }
        if videoOfferID == id { clearVideoOffer() }
        if conferenceLegs.remove(id) != nil, conferenceLegs.count < 2 {
            let remaining = conferenceLegs.first
            if conference != nil, let remaining, let other = sessions[remaining]?.native {
                try? core?.removeFromConference(call: other)
            }
            conference = nil
            conferenceLegs = []
            isConference = false
            isConferenceOnHold = false
        }
        #if os(iOS)
        if systemAudioCalls.remove(id) != nil, systemAudioCalls.isEmpty {
            core?.activateAudioSession(activated: false)
            core?.callkitEnabled = false
        }
        #endif
        if activeCallID == id || activeCallID == nil {
            activeCallID = order.first
            if let next = activeCallID { restore(next) }
        }
        if sessions.isEmpty {
            stopCamera()
            applyRingtone()
        }
        if failed && !session.endedLocally { error = callFailure(session.native.reason) }
        refreshCalls()
        onCallFinished?(AppleFinishedCall(
            id: id, profileID: session.profileID, number: session.number, incoming: session.incoming,
            connected: session.connectedAt != nil, endedLocally: session.endedLocally, startedAt: session.createdAt,
            duration: session.connectedAt.map { max(0, Int(Date().timeIntervalSince($0))) } ?? 0
        ))
        applyDeferredProfiles()
    }

    private func applyDeferredProfiles() {
        guard sessions.isEmpty, core?.calls.isEmpty != false, let pendingProfiles else { return }
        syncProfiles(pendingProfiles.0, selected: pendingProfiles.1)
    }

    private func callFailure(_ reason: Reason) -> String {
        switch reason {
        case .Busy: return "The phone you called is busy."
        case .NotFound, .TemporarilyUnavailable: return "The person you called is unavailable."
        case .Forbidden, .Unauthorized: return "Your company’s phone connection did not allow this call."
        case .Declined: return "The other person declined the call."
        case .NotAnswered, .NoResponse: return "There was no answer."
        case .IOError: return "The phone connection was lost. Please try again."
        default: return "The call could not be completed. Please try again."
        }
    }

    private func presentedState(_ call: Call) -> ApplePhoneCall.State {
        switch call.state {
        case .IncomingReceived, .IncomingEarlyMedia:
            return .ringing
        case .OutgoingInit, .OutgoingProgress, .OutgoingRinging, .OutgoingEarlyMedia:
            return .dialing
        case .StreamsRunning, .Updating, .UpdatedByRemote:
            return .connected
        case .Pausing:
            return .holding
        case .Paused:
            return .held
        case .PausedByRemote:
            return .heldByPeer
        default:
            return .connecting
        }
    }

    private func refreshCalls() {
        let updated = order.compactMap { id -> ApplePhoneCall? in
            guard let session = sessions[id] else { return nil }
            return ApplePhoneCall(
                id: id, profileID: session.profileID, number: session.number, state: presentedState(session.native),
                incoming: session.incoming,
                video: session.native.state == .IncomingReceived
                    ? offeredVideo(session.native) : session.native.currentParams?.videoEnabled == true
            )
        }
        if calls != updated { calls = updated }
        isMuted = conference?.microphoneMuted ?? activeCallID.flatMap { sessions[$0]?.native.microphoneMuted } ?? false
        cameraEnabled = core?.videoCaptureEnabled == true &&
            activeCallID.flatMap { sessions[$0]?.native.cameraEnabled } == true
        refreshAudioOutputs()
    }
}

// MARK: - Call actions

extension ApplePhoneEngine {
    func end(_ id: UUID? = nil) {
        guard let id = id ?? activeCallID, let session = sessions[id] else { return }
        do {
            if isConference || isConferenceOnHold {
                try endConference()
                return
            }
            sessions[id]?.endedLocally = true
            if session.native.state == .IncomingReceived {
                try session.native.decline(reason: .Declined)
            } else {
                try session.native.terminate()
            }
        } catch {
            sessions[id]?.endedLocally = false
            showFailure(error, fallback: "The call could not be ended. Try again.")
        }
    }

    func endParticipant(_ id: UUID) {
        guard conferenceLegs.contains(id), let call = sessions[id]?.native else { return }
        do {
            sessions[id]?.endedLocally = true
            try call.terminate()
        } catch {
            sessions[id]?.endedLocally = false
            showFailure(error, fallback: "Could not remove this person from the conference.")
        }
    }

    func participantMuted(_ id: UUID) -> Bool {
        conferenceLegs.contains(id) && sessions[id]?.native.speakerMuted == true
    }

    func muteParticipant(_ id: UUID, muted: Bool) {
        guard isConference, conferenceLegs.contains(id), let call = sessions[id]?.native else { return }
        call.speakerMuted = muted
        objectWillChange.send()
    }

    private func endConference() throws {
        let legs = conferenceLegs
        for id in legs { sessions[id]?.endedLocally = true }
        if isConferenceOnHold {
            var failure: Error?
            for id in legs {
                do {
                    try sessions[id]?.native.terminate()
                } catch {
                    sessions[id]?.endedLocally = false
                    failure = error
                }
            }
            if let failure { throw failure }
        } else {
            do {
                try core?.terminateConference()
            } catch {
                for id in legs { sessions[id]?.endedLocally = false }
                throw error
            }
        }
    }

    @discardableResult
    func setHold(_ held: Bool, id: UUID? = nil) -> Bool {
        guard let id = id ?? activeCallID, let session = sessions[id] else { return false }
        do {
            try check(!isTransferring && afterPause == nil, "Wait for the current call action to finish.")
            if isConference || isConferenceOnHold {
                try holdConference(held)
            } else if held {
                try check(session.native.state == .StreamsRunning, "Wait until your call connects.")
                try session.native.pause()
                sessions[id]?.manuallyHeld = true
            } else {
                try check(session.native.state == .Paused, "This call is not on hold.")
                try check(!sessions.contains(where: { $0.key != id && $0.value.native.state == .StreamsRunning }),
                          "Select this call to switch conversations.")
                try session.native.resume()
                sessions[id]?.manuallyHeld = false
                activeCallID = id
            }
            refreshCalls()
            return true
        } catch {
            showFailure(error, fallback: held ? "Could not place the call on hold." : "Could not resume the call.")
            return false
        }
    }

    func switchCall(_ id: UUID) {
        guard let session = sessions[id], id != activeCallID, session.native.state == .Paused else { return }
        do {
            try check(!isConference && !isConferenceOnHold && !isTransferring, "Finish the current call action first.")
            let select = { [self] in
                guard let chosen = sessions[id], chosen.native.state == .Paused else {
                    throw PhoneCallProblem.message("That call is no longer on hold.")
                }
                try chosen.native.resume()
                sessions[id]?.manuallyHeld = false
                activeCallID = id
                refreshCalls()
            }
            if let old = activeCallID { try pauseThen(old, action: select) }
            else { try select() }
        } catch {
            showFailure(error, fallback: "Could not switch calls.")
        }
    }

    private func pauseThen(_ id: UUID, onFailure: ((Error) -> Void)? = nil, action: @escaping () throws -> Void) throws {
        try check(afterPause == nil && !isTransferring, "Wait for the current call action to finish.")
        guard let session = sessions[id] else { throw PhoneCallProblem.message("That call has ended.") }
        if session.native.state == .Paused {
            try action()
            return
        }
        try check(session.native.state == .StreamsRunning, "Wait until your current call connects.")
        afterPause = PauseAction(owner: id, action: action, onFailure: onFailure)
        do {
            try session.native.pause()
        } catch {
            afterPause = nil
            throw error
        }
        pauseTimeout?.cancel()
        pauseTimeout = Task { [weak self] in
            try? await Task.sleep(for: .seconds(8))
            guard !Task.isCancelled, let self, let pending = self.afterPause, pending.owner == id else { return }
            self.afterPause = nil
            if self.consultationID == id { self.clearConsultation() }
            self.resumeAfterLatePause.insert(id)
            let failure = PhoneCallProblem.message("The call could not be put on hold. Try again.")
            pending.onFailure?(failure)
            self.showFailure(failure, fallback: "Could not place the call on hold.")
            self.restore(id)
        }
        refreshCalls()
    }

    private func restore(_ id: UUID) {
        guard let session = sessions[id], !session.manuallyHeld, !isConferenceOnHold,
              session.native.state == .Paused else { return }
        try? session.native.resume()
    }

    func addCall(_ number: String) {
        secondCall(number, consultation: false)
    }

    func consult(_ number: String) {
        secondCall(number, consultation: true)
    }

    private func secondCall(_ number: String, consultation: Bool) {
        guard let id = activeCallID, let session = sessions[id] else { return }
        do {
            try check(canAddCall, "Wait until your current call connects.")
            _ = try Self.number(number)
            if consultation {
                consultationID = id
                isConsulting = true
            }
            try pauseThen(id, onFailure: { [weak self] _ in
                if consultation { self?.clearConsultation() }
            }) { [self] in
                guard sessions.count == 1, activeCallID == id, sessions[id] != nil else {
                    throw PhoneCallProblem.message("Your call changed. Choose Add Call again.")
                }
                try dial(number, profileID: session.profileID, consultation: consultation)
            }
        } catch {
            if consultation { clearConsultation() }
            showFailure(error, fallback: "The second call could not start. Your original call is still available.")
        }
    }

    func transfer(to number: String) {
        guard let id = activeCallID, let session = sessions[id], let profile = registrations[session.profileID]?.profile else { return }
        do {
            try check(canAddCall, "Wait until your current call connects.")
            let address = try destination(number, profile: profile)
            try startTransfer(id) { try session.native.transferTo(referTo: address) }
        } catch {
            showFailure(error, fallback: "The transfer could not start.")
        }
    }

    func completeTransfer() {
        guard canCompleteTransfer, let id = consultationID, let target = consultationTargetID,
              let original = sessions[id], let second = sessions[target] else {
            error = "Wait until the other person answers."
            return
        }
        do {
            try startTransfer(id) { try original.native.transferToAnother(dest: second.native) }
        } catch {
            showFailure(error, fallback: "The transfer could not start.")
        }
    }

    func cancelConsultation() {
        guard !isTransferring, let id = consultationID else { return }
        let target = consultationTargetID
        clearConsultation()
        if afterPause?.owner == id {
            afterPause = nil
            pauseTimeout?.cancel()
            resumeAfterLatePause.insert(id)
        }
        activeCallID = id
        sessions[id]?.manuallyHeld = false
        if let target { end(target) }
        restore(id)
        refreshCalls()
    }

    private func startTransfer(_ id: UUID, action: () throws -> Void) throws {
        transferID = id
        isTransferring = true
        error = nil
        do {
            try action()
        } catch {
            clearTransfer()
            throw error
        }
        transferTimeout?.cancel()
        transferTimeout = Task { [weak self] in
            try? await Task.sleep(for: .seconds(30))
            guard !Task.isCancelled, let self, self.transferID == id else { return }
            self.clearTransfer()
            self.error = "The transfer was not confirmed. Check the call before trying again."
        }
    }

    private func transferChanged(_ call: Call, state: Call.State) {
        guard let transferID, sessionID(call) == transferID else { return }
        switch state {
        case .Connected, .StreamsRunning, .End:
            clearTransfer()
            clearConsultation()
        case .Error:
            clearTransfer()
            error = "The transfer did not complete. Your call is still available."
        default:
            break
        }
    }

    private func clearTransfer() {
        transferID = nil
        isTransferring = false
        transferTimeout?.cancel()
    }

    private func clearConsultation() {
        consultationID = nil
        consultationTargetID = nil
        isConsulting = false
    }

    func mergeCalls() {
        do {
            try check(canMergeCalls, "Two connected calls on the same account are needed to merge.")
            try joinConference()
        } catch {
            showFailure(error, fallback: "Could not merge these calls. You can continue either call.")
        }
    }

    private func joinConference() throws {
        guard let core else { return }
        let params = try core.createConferenceParams(conference: nil)
        params.audioEnabled = true
        params.videoEnabled = false
        params.localParticipantEnabled = true
        params.oneParticipantConferenceEnabled = true
        let group = try core.createConferenceWithParams(params: params)
        var added: [Call] = []
        do {
            for id in order {
                guard let session = sessions[id] else { continue }
                try group.addParticipant(call: session.native)
                added.append(session.native)
            }
            if !group.isIn {
                try check(group.enter() == 0, "Could not join the merged call.")
            }
        } catch {
            for call in added { try? core.removeFromConference(call: call) }
            if let id = activeCallID { restore(id) }
            throw error
        }
        stopCamera()
        conference = group
        conferenceLegs = Set(order)
        isConference = true
        isConferenceOnHold = false
        for id in order { sessions[id]?.manuallyHeld = false }
        refreshCalls()
    }

    private func holdConference(_ held: Bool) throws {
        if held, let conference, let core {
            try check(conference.isIn, "Wait until the conference connects.")
            try check(conference.leave() == 0, "Could not put the conference on hold.")
            isConference = false
            isConferenceOnHold = true
            self.conference = nil
            for id in conferenceLegs {
                guard let session = sessions[id] else { continue }
                try core.removeFromConference(call: session.native)
                if session.native.state == .StreamsRunning { try session.native.pause() }
            }
        } else if !held && isConferenceOnHold {
            try check(mergeable, "Wait until both calls are on hold.")
            try joinConference()
        }
    }

    @discardableResult
    func mute(_ muted: Bool, id: UUID? = nil) -> Bool {
        if let conference {
            conference.microphoneMuted = muted
        } else if let id = id ?? activeCallID, let call = sessions[id]?.native {
            call.microphoneMuted = muted
        } else {
            return false
        }
        refreshCalls()
        return true
    }

    func sendDigit(_ digit: Character) {
        guard "0123456789*#".contains(digit), let value = digit.asciiValue,
              let id = activeCallID, let call = sessions[id]?.native, call.state == .StreamsRunning else { return }
        do {
            try call.sendDtmf(dtmf: CChar(value))
        } catch {
            showFailure(error, fallback: "The keypad tone could not be sent.")
        }
    }
}

// MARK: - Audio routing

extension ApplePhoneEngine {
    func speaker(_ enabled: Bool) {
        #if os(iOS)
        guard activeCallID != nil else { return }
        do {
            try AVAudioSession.sharedInstance().overrideOutputAudioPort(enabled ? .speaker : .none)
            refreshAudioOutputs()
        } catch {
            showFailure(error, fallback: "The audio output could not be changed.")
        }
        #else
        if enabled {
            if let device = core?.extendedAudioDevices.first(where: { $0.type == .Speaker }) {
                selectOutput(device.id)
            }
        } else if let device = core?.defaultOutputAudioDevice {
            selectOutput(device.id)
        }
        #endif
    }

    func selectOutput(_ id: String) {
        guard let device = core?.extendedAudioDevices.first(where: {
            $0.id == id && $0.hasCapability(capability: .CapabilityPlay)
        }) else { return }
        #if os(iOS)
        if [.Speaker, .Earpiece].contains(device.type) {
            speaker(device.type == .Speaker)
            return
        }
        #endif
        core?.outputAudioDevice = device
        conference?.outputAudioDevice = device
        for session in sessions.values { session.native.outputAudioDevice = device }
        refreshAudioOutputs()
    }

    private func refreshAudioOutputs() {
        audioOutputs = core?.extendedAudioDevices.filter { $0.hasCapability(capability: .CapabilityPlay) }
            .map { AppleAudioOutput(id: $0.id, name: $0.deviceName) } ?? []
        let current = activeCallID.flatMap { sessions[$0]?.native.outputAudioDevice } ?? core?.outputAudioDevice
        selectedOutputID = current?.id
        #if os(iOS)
        let outputs = AVAudioSession.sharedInstance().currentRoute.outputs
        speakerEnabled = outputs.contains { $0.portType == .builtInSpeaker }
        let atEar = outputs.contains { $0.portType == .builtInReceiver }
        let audioCalling = calls.contains { !$0.video && [.connected, .dialing, .connecting].contains($0.state) }
        let useProximity = atEar && audioCalling
        if UIDevice.current.isProximityMonitoringEnabled != useProximity {
            UIDevice.current.isProximityMonitoringEnabled = useProximity
        }
        #else
        speakerEnabled = current?.type == .Speaker
        #endif
    }

    #if os(iOS)
    func configureSystemAudio() {
        core?.configureAudioSession()
    }

    func activateSystemAudio(_ activated: Bool) {
        core?.activateAudioSession(activated: activated)
        refreshAudioOutputs()
    }
    #endif

    func setRingtone(_ file: URL?) {
        ringtoneURL = file
        applyRingtone()
    }

    private func applyRingtone() {
        guard let core, sessions.isEmpty else { return }
        #if os(macOS)
        core.ring = ringtoneURL?.path ?? defaultRingtone
        core.disableCallRinging(yesno: ringtoneURL == nil)
        #else
        core.disableCallRinging(yesno: true)
        #endif
    }
}

// MARK: - Video

extension ApplePhoneEngine {
    private func ensureVideo(profileID: UUID) throws {
        try check(registrations[profileID]?.profile.features.contains("video_calls") == true && core?.videoSupported() == true,
                  "Video calls are unavailable for this account. You can still make audio calls.")
    }

    private func offeredVideo(_ call: Call) -> Bool {
        guard let params = call.remoteParams else { return false }
        return params.videoEnabled && [.SendOnly, .SendRecv, .RecvOnly].contains(params.videoDirection)
    }

    func setVideo(_ enabled: Bool) async {
        guard let id = activeCallID else { return }
        if enabled, !(await cameraAllowed()) { return }
        guard let core, let session = sessions[id], activeCallID == id else { return }
        do {
            try check(sessions.count == 1 && session.native.state == .StreamsRunning && !isConference,
                      "Video is available in a connected call with one person.")
            if enabled { try ensureVideo(profileID: session.profileID) }
            let params = try core.createCallParams(call: session.native)
            configure(params, video: enabled)
            if enabled {
                core.videoCaptureEnabled = true
                session.native.cameraEnabled = true
            } else {
                stopCamera()
            }
            try session.native.update(params: params)
        } catch {
            if enabled { stopCamera() }
            showFailure(error, fallback: "The video setting could not be changed.")
        }
    }

    func turnCamera(_ enabled: Bool) async {
        guard let id = activeCallID else { return }
        if enabled, !(await cameraAllowed()) { return }
        guard let core, id == activeCallID, let call = sessions[id]?.native,
              call.currentParams?.videoEnabled == true else { return }
        if enabled {
            core.videoCaptureEnabled = true
            call.cameraEnabled = true
            core.videoPreviewEnabled = previewSurface != nil
        } else {
            stopCamera()
        }
        refreshCalls()
    }

    func suspendVideoCapture() {
        stopCamera()
        refreshCalls()
    }

    func switchCamera() {
        guard let core, let call = activeCallID.flatMap({ sessions[$0]?.native }),
              call.cameraEnabled, call.currentParams?.videoEnabled == true else { return }
        let devices = core.videoDevicesList.filter { !$0.lowercased().contains("static") }
        guard devices.count > 1, let current = devices.firstIndex(where: { $0 == core.videoDevice }) else { return }
        do {
            try core.setVideodevice(newValue: devices[(current + 1) % devices.count])
        } catch {
            showFailure(error, fallback: "The camera could not be changed.")
        }
    }

    private func stopCamera() {
        for session in sessions.values { session.native.cameraEnabled = false }
        core?.videoCaptureEnabled = false
        core?.videoPreviewEnabled = false
        cameraEnabled = false
    }

    private func handleVideoOffer(_ call: Call, id: UUID) {
        guard let profile = sessions[id]?.profileID, call.state == .UpdatedByRemote else { return }
        do {
            try ensureVideo(profileID: profile)
            try check(sessions.count == 1 && !isConference, "Video requires a one-to-one call.")
        } catch {
            acceptVideoOffer(id, video: false)
            return
        }
        clearVideoOffer()
        videoOfferID = id
        videoTimeout = Task { [weak self] in
            try? await Task.sleep(for: .seconds(15))
            guard !Task.isCancelled else { return }
            self?.acceptVideoOffer(id, video: false)
        }
    }

    /// The caller can offer video, but sending camera frames always needs local permission.
    func respondToVideoOffer(_ enabled: Bool) async {
        guard let id = videoOfferID else { return }
        let granted = enabled ? await cameraAllowed() : false
        guard videoOfferID == id else { return }
        acceptVideoOffer(id, video: granted)
    }

    private func acceptVideoOffer(_ id: UUID, video: Bool) {
        guard let core, let session = sessions[id], session.native.state == .UpdatedByRemote else { return }
        clearVideoOffer()
        do {
            let params = try core.createCallParams(call: session.native)
            configure(params, video: video)
            if video { core.videoCaptureEnabled = true }
            try session.native.acceptUpdate(params: params)
        } catch {
            if video { stopCamera() }
            showFailure(error, fallback: "Could not respond to the video request.")
        }
    }

    private func clearVideoOffer() {
        videoTimeout?.cancel()
        videoOfferID = nil
    }

    func attachVideo(remote: AnyObject, preview: AnyObject) {
        guard let core else { return }
        remoteSurface = remote
        previewSurface = preview
        core.nativeVideoWindowId = Unmanaged.passUnretained(remote).toOpaque()
        core.nativePreviewWindowId = Unmanaged.passUnretained(preview).toOpaque()
        core.videoPreviewEnabled = core.videoCaptureEnabled
    }

    func detachVideo(remote: AnyObject) {
        guard remoteSurface === remote else { return }
        core?.videoPreviewEnabled = false
        core?.nativePreviewWindowId = nil
        core?.nativeVideoWindowId = nil
        remoteSurface = nil
        previewSurface = nil
    }
}
