// SPDX-License-Identifier: AGPL-3.0-or-later
import Foundation

struct PhoneContact: Decodable, Identifiable, Sendable {
    let id: String
    let name: String
    let number: String
    let status: String?

    var isExtension: Bool { id == "extension:" + number }
}

struct PhoneCallRecord: Codable, Identifiable, Equatable, Sendable {
    let id: UUID
    let number: String
    let name: String?
    let direction: String
    let startedAt: String
    let duration: Int
    let answered: Bool

    enum CodingKeys: String, CodingKey {
        case id, number, name, direction, startedAt = "started_at", duration, answered
    }

    init(id: UUID, number: String, incoming: Bool, connected: Bool, startedAt: Date, duration: Int) {
        self.id = id
        self.number = number.phoneMatches(#"\A\+?[0-9*#]{1,32}\z"#) ? number : ""
        self.name = nil
        self.direction = incoming ? (connected ? "incoming" : "missed") : "outgoing"
        self.startedAt = ISO8601DateFormatter().string(from: startedAt)
        self.duration = min(max(duration, 0), 86_400)
        self.answered = connected
    }

    // The PBX's call writer validates lowercase UUID text.
    func encode(to encoder: Encoder) throws {
        var values = encoder.container(keyedBy: CodingKeys.self)
        try values.encode(id.uuidString.lowercased(), forKey: .id)
        try values.encode(number, forKey: .number)
        try values.encodeIfPresent(name, forKey: .name)
        try values.encode(direction, forKey: .direction)
        try values.encode(startedAt, forKey: .startedAt)
        try values.encode(duration, forKey: .duration)
        try values.encode(answered, forKey: .answered)
    }
}

struct PhoneVoicemail: Decodable, Identifiable, Sendable {
    let id: UUID
    let callerName: String
    let callerNumber: String
    let createdAt: String
    let duration: Int
    let read: Bool

    enum CodingKeys: String, CodingKey {
        case id, callerName = "caller_name", callerNumber = "caller_number"
        case createdAt = "created_at", duration, read
    }
}

struct PhoneAvailability: Decodable, Sendable {
    struct Queue: Decodable, Identifiable, Sendable {
        var id: String { number }
        let name: String
        let number: String
        let joined: Bool
        let receiving: Bool
        let receivingReason: String

        enum CodingKeys: String, CodingKey {
            case name, number, joined, receiving, receivingReason = "receiving_reason"
        }
    }

    let status: String
    let statuses: [String]
    let temporaryUntil: String?
    let queues: [Queue]

    enum CodingKeys: String, CodingKey {
        case status, statuses, temporaryUntil = "temporary_until", queues
    }
}
