// SPDX-License-Identifier: AGPL-3.0-or-later
import Foundation
import AVFoundation
import UserNotifications
#if os(iOS)
import UIKit
import CallKit
#endif

@MainActor
final class PhoneIncomingAlerts: NSObject {
    weak var engine: ApplePhoneEngine?
    var ringtone = "System"
    private var offered: Set<UUID> = []
    #if os(iOS)
    private let provider: CXProvider = {
        let config = CXProviderConfiguration()
        config.supportsVideo = true
        config.supportedHandleTypes = [.generic, .phoneNumber]
        config.maximumCallsPerCallGroup = 2
        config.maximumCallGroups = 2
        config.includesCallsInRecents = false
        return CXProvider(configuration: config)
    }()
    private let controller = CXCallController(queue: .main)
    private var managed: Set<UUID> = []
    private var videoAnswers: Set<UUID> = []
    #endif

    override init() {
        super.init()
        #if os(iOS)
        provider.setDelegate(self, queue: .main)
        #else
        let center = UNUserNotificationCenter.current()
        center.delegate = self
        let answer = UNNotificationAction(identifier: "answer", title: "Answer", options: [.foreground])
        let decline = UNNotificationAction(identifier: "decline", title: "Decline", options: [.destructive])
        center.setNotificationCategories([UNNotificationCategory(identifier: "phone-call",
                                                                  actions: [answer, decline],
                                                                  intentIdentifiers: [])])
        #endif
    }

    func requestAuthorization() {
        #if os(macOS)
        Task { _ = try? await UNUserNotificationCenter.current().requestAuthorization(options: [.alert, .sound]) }
        #endif
    }

    func update(_ calls: [ApplePhoneCall]) {
        let ids = Set(calls.map(\.id))
        let gone = offered.subtracting(ids)
        offered.subtract(gone)
        #if os(iOS)
        for id in gone where managed.remove(id) != nil {
            provider.reportCall(with: id, endedAt: Date(), reason: .remoteEnded)
            videoAnswers.remove(id)
        }
        #else
        let ended = calls.filter { !$0.incoming || $0.state != .ringing }.map(\.id)
        let obsolete = (Array(gone) + ended).map(\.uuidString)
        UNUserNotificationCenter.current().removePendingNotificationRequests(withIdentifiers: obsolete)
        UNUserNotificationCenter.current().removeDeliveredNotifications(withIdentifiers: obsolete)
        #endif
        for call in calls where call.incoming && call.state == .ringing {
            guard offered.insert(call.id).inserted else { continue }
            #if os(iOS)
            report(call)
            #else
            let body = UNMutableNotificationContent()
            body.title = "Incoming OpenWeb call"
            body.body = "Open Free Phone to view the caller."
            body.categoryIdentifier = "phone-call"
            body.sound = ringtone == "Silent" ? nil : .default
            let request = UNNotificationRequest(identifier: call.id.uuidString, content: body, trigger: nil)
            Task {
                let center = UNUserNotificationCenter.current()
                try? await center.add(request)
                if engine?.calls.contains(where: { $0.id == call.id && $0.state == .ringing }) != true {
                    center.removeDeliveredNotifications(withIdentifiers: [request.identifier])
                }
            }
            #endif
        }
    }

    func answer(_ call: ApplePhoneCall, video: Bool) {
        #if os(iOS)
        if managed.contains(call.id) {
            if video { videoAnswers.insert(call.id) }
            let transaction = CXTransaction(action: CXAnswerCallAction(call: call.id))
            controller.request(transaction) { [weak self] error in
                if error != nil {
                    Task { @MainActor in self?.handleFailedAnswer(call.id) }
                }
            }
            return
        }
        #endif
        Task { await engine?.answer(call.id, video: video) }
    }

    func end(_ call: ApplePhoneCall) {
        #if os(iOS)
        if managed.contains(call.id) {
            controller.request(CXTransaction(action: CXEndCallAction(call: call.id))) { [weak self] error in
                if error != nil {
                    Task { @MainActor in
                        self?.managed.remove(call.id)
                        self?.provider.reportCall(with: call.id, endedAt: Date(), reason: .failed)
                        self?.engine?.end(call.id)
                    }
                }
            }
            return
        }
        #endif
        engine?.end(call.id)
    }
}

#if os(iOS)
extension PhoneIncomingAlerts: @preconcurrency CXProviderDelegate {
    private func report(_ call: ApplePhoneCall) {
        let update = CXCallUpdate()
        let type: CXHandle.HandleType = call.number.phoneMatches(#"\A\+?[0-9]{1,32}\z"#) ? .phoneNumber : .generic
        update.remoteHandle = CXHandle(type: type, value: call.number.isEmpty ? "Unknown caller" : call.number)
        update.hasVideo = call.video
        update.supportsHolding = false
        update.supportsGrouping = false
        update.supportsUngrouping = false
        update.supportsDTMF = false
        managed.insert(call.id)
        provider.reportNewIncomingCall(with: call.id, update: update) { [weak self] error in
            let failed = error != nil
            let filtered = (error as NSError?).map {
                $0.domain == CXErrorDomainIncomingCall &&
                ($0.code == CXErrorCodeIncomingCallError.Code.filteredByDoNotDisturb.rawValue ||
                 $0.code == CXErrorCodeIncomingCallError.Code.filteredByBlockList.rawValue)
            } ?? false
            Task { @MainActor in
                guard let self else { return }
                if failed {
                    self.managed.remove(call.id)
                    if filtered { self.engine?.end(call.id) }
                } else if self.engine?.calls.contains(where: { $0.id == call.id }) != true {
                    self.managed.remove(call.id)
                    self.provider.reportCall(with: call.id, endedAt: Date(), reason: .remoteEnded)
                }
            }
        }
    }

    private func handleFailedAnswer(_ id: UUID) {
        guard let call = engine?.calls.first(where: { $0.id == id && $0.state == .ringing }) else { return }
        provider.reportCall(with: id, endedAt: Date(), reason: .failed)
        managed.remove(id)
        let video = videoAnswers.remove(id) != nil
        Task { await engine?.answer(call.id, video: video) }
    }

    func providerDidReset(_ provider: CXProvider) {
        let calls = managed
        managed.removeAll()
        videoAnswers.removeAll()
        for id in calls { engine?.end(id) }
        engine?.activateSystemAudio(false)
    }

    func provider(_ provider: CXProvider, perform action: CXAnswerCallAction) {
        guard managed.contains(action.callUUID), let engine else { action.fail(); return }
        let video = videoAnswers.remove(action.callUUID) != nil
        engine.configureSystemAudio()
        Task {
            if await engine.answer(action.callUUID, video: video, systemAudio: true) {
                action.fulfill()
            } else { action.fail() }
        }
    }

    func provider(_ provider: CXProvider, perform action: CXEndCallAction) {
        managed.remove(action.callUUID)
        videoAnswers.remove(action.callUUID)
        engine?.end(action.callUUID)
        action.fulfill()
    }

    func provider(_ provider: CXProvider, perform action: CXSetMutedCallAction) {
        guard managed.contains(action.callUUID), engine?.mute(action.isMuted, id: action.callUUID) == true else {
            action.fail()
            return
        }
        action.fulfill()
    }

    func provider(_ provider: CXProvider, didActivate audioSession: AVAudioSession) {
        engine?.activateSystemAudio(true)
    }

    func provider(_ provider: CXProvider, didDeactivate audioSession: AVAudioSession) {
        engine?.activateSystemAudio(false)
    }
}
#else
extension PhoneIncomingAlerts: @preconcurrency UNUserNotificationCenterDelegate {
    func userNotificationCenter(_ center: UNUserNotificationCenter, didReceive response: UNNotificationResponse) async {
        guard let id = UUID(uuidString: response.notification.request.identifier),
              let call = engine?.calls.first(where: { $0.id == id && $0.state == .ringing }) else { return }
        switch response.actionIdentifier {
        case "answer": await engine?.answer(call.id)
        case "decline": engine?.end(call.id)
        default: break
        }
    }

    func userNotificationCenter(_ center: UNUserNotificationCenter,
                                willPresent notification: UNNotification) async -> UNNotificationPresentationOptions {
        ringtone == "Silent" ? [.banner] : [.banner, .sound]
    }
}
#endif
