// SPDX-License-Identifier: AGPL-3.0-or-later
import Foundation

struct ApplePhoneCall: Identifiable, Equatable {
    enum State: String {
        case ringing = "Incoming call"
        case dialing = "Calling"
        case connecting = "Connecting"
        case connected = "Connected"
        case holding = "Placing on hold"
        case held = "On hold"
        case heldByPeer = "Held by the other person"
    }

    let id: UUID
    let profileID: UUID
    let number: String
    let state: State
    let incoming: Bool
    let video: Bool
}

struct AppleFinishedCall {
    let id: UUID
    let profileID: UUID
    let number: String
    let incoming: Bool
    let connected: Bool
    let endedLocally: Bool
    let startedAt: Date
    let duration: Int
}

struct AppleAudioOutput: Identifiable, Equatable {
    let id: String
    let name: String
}

enum PhoneCallProblem: LocalizedError {
    case message(String)

    var errorDescription: String? {
        switch self {
        case .message(let message): return message
        }
    }
}
