import BaanderClient
import Foundation
import Testing

@MainActor
struct HouseholdTests {
    let services = FakeServices()
    let pins = FakePINHashing()

    struct Server: Encodable { var address = "https://music.baander.app" }
    struct Choice: Encodable { let member: String; var pin: String? = nil }
    struct NewPIN: Encodable { let pin: String }
    struct Pairing: Decodable, Sendable {
        struct Code: Decodable { let userCode: String, address: String, qr: [[Bool]] }
        let state: String
        let code: Code?
        let member: String
    }
    struct Members: Decodable {
        struct Member: Decodable { let id: String, name: String, active: Bool, hasPin: Bool, asks: String }
        let pins: Bool
        let members: [Member]
    }
    struct Albums: Decodable, Sendable {
        struct Album: Decodable { let title: String }
        let rows: [Album]
        let loading: Bool
    }
    struct Playing: Decodable, Sendable {
        let kind: String
        let title: String
        let playing: Bool
    }
    struct Send: Decodable, Sendable {
        struct Question: Decodable { let member: String, title: String, secondsLeft: Int }
        let question: Question?
    }

    /// A server on which this person approves the next code, and where everyone has an album of their own.
    private func serve(approvedBy name: String) {
        services.network.respond = { request in
            let member = request.headers.first { $0.name == "Authorization" }?.value.replacingOccurrences(of: "DPoP access-", with: "") ?? ""
            let json = switch URL(string: request.url)?.path {
            case "/api/oauth/device/authorize":
                #"{"device_code":"device","user_code":"BCDF-GHJK","verification_uri":"https://music.baander.app/device","#
                    + #""verification_uri_complete":"https://music.baander.app/device?user_code=BCDF-GHJK","expires_in":900,"interval":1}"#
            case "/api/oauth/token":
                #"{"access_token":"access-\#(name)","refresh_token":"refresh-\#(name)","expires_in":2592000,"token_type":"DPoP"}"#
            case "/api/auth/me": #"{"data":{"publicId":"user_\#(member)","name":"\#(member)"}}"#
            case "/api/albums", "/api/albums/": #"{"data":[{"title":"Album of \#(member)"}],"meta":{"last_page":1,"total":1}}"#
            case "/api/ws/tickets":
                #"{"data":{"ticket":"\#(String(repeating: "a", count: 64))","expiresAt":"2099-01-01T00:00:00+00:00"}}"#
            case "/api/devices", "/api/session/close": #"{"data":{}}"#
            case "/api/songs", "/api/songs/": #"{"data":[{"publicId":"song-9","title":"Tiger","length":200,"available":true}]}"#
            case "/api/stream/delivery": #"{"kind":"original","url":"https://media.baander.app/\#(member)/song-9"}"#
            default: ""
            }
            return json.isEmpty ? nil : (200, [HTTPHeader("Content-Type", "application/json")], Data(json.utf8))
        }
    }

    private func pair(_ name: String, with client: BaanderClient) async throws -> String {
        serve(approvedBy: name)
        for try await pairing in client.watch("members.pair", as: Pairing.self) {
            if let code = pairing.code {
                #expect(code.userCode == "BCDF-GHJK")
                #expect(code.qr.count > 21 && code.qr.allSatisfy { $0.count == code.qr.count })
            }
            if pairing.state == "completed" { return pairing.member }
        }
        throw ServiceError("Nobody signed in.")
    }

    @Test func aHouseholdTakesTurns() async throws {
        let client = BaanderClient(services: services, household: Household(pins: pins))
        try await client.perform("server.set", Server())
        var failure = await #expect(throws: ClientFailure.self) { try await client.perform("library.albums") }
        #expect(failure?.code == "no_active_member")
        let anna = try await pair("anna", with: client)
        let ben = try await pair("ben", with: client)

        try await client.perform("members.choose", Choice(member: anna))
        try await client.perform("members.setPin", NewPIN(pin: "2468"))
        #expect(pins.costs.map(\.memoryKiB) == [19456] && pins.costs.first?.iterations == 2 && pins.costs.first?.lanes == 1)
        var albums = client.watch("library.albums", as: Albums.self).makeAsyncIterator()
        var last = try await albums.next()
        while last?.loading == true { last = try await albums.next() }
        #expect(last?.rows.map(\.title) == ["Album of anna"])

        try await client.perform("members.choose", Choice(member: ben))
        failure = nil
        do {
            while try await albums.next() != nil {}
        } catch let ended as ClientFailure {
            failure = ended
        }
        #expect(failure?.code == "member_changed")
        let next: Albums = try await client.call("library.albums")
        #expect(next.rows.map(\.title) == ["Album of ben"])

        let members: Members = try await client.call("members")
        #expect(members.pins)
        #expect(members.members.map(\.name) == ["anna", "ben"])
        #expect(members.members.map(\.active) == [false, true])
        #expect(members.members.map(\.asks) == ["pin", "nothing"])
        failure = await #expect(throws: ClientFailure.self) { try await client.perform("members.choose", Choice(member: anna)) }
        #expect(failure?.code == "pin_needed")
        try await client.perform("members.unlock", Choice(member: anna, pin: "2468"))
        #expect(try await client.call("library.albums", as: Albums.self).rows.map(\.title) == ["Album of anna"])
        for _ in 1...5 {
            failure = await #expect(throws: ClientFailure.self) { try await client.perform("members.unlock", Choice(member: anna, pin: "1111")) }
        }
        #expect(failure?.code == "pin_locked")
        #expect(failure?.retryAfterSeconds == 60)
    }

    /// This member's playback session as the server tells the device about it.
    private func session(_ revision: Int, _ more: String) -> String {
        #"{"type":"session.snapshot","data":{"schemaVersion":1,"publicId":"session","revision":\#(revision),"media":null,"queue":[],"#
            + #""currentTrackIndex":0,"position":0,"desiredState":"stopped","observedState":"stopped","activeIncarnationId":null,"#
            + #""transfer":null,"destinations":[]\#(more)}}"#
    }

    private func registered(_ revision: Int, as incarnation: String) -> String {
        session(revision, #","commands":[],"endpoint":{"destinationId":"device","incarnationId":"\#(incarnation)","epoch":1,"capability":"secret"}"#)
    }

    private func command(_ type: String, _ revision: Int, for incarnation: String) -> String {
        session(revision, #","transfer":{"attemptId":"attempt","targetIncarnationId":"\#(incarnation)"},"commands":[{"id":"\#(type)","#
            + #""attemptId":"attempt","requestId":"send","revision":\#(revision),"incarnationId":"\#(incarnation)","epoch":1,"type":"\#(type)","#
            + #""expiresAt":"2099-01-01T00:00:00+00:00","payload":{"media":{"kind":"song","publicId":"song-9"},"queue":["song-9"],"#
            + #""currentTrackIndex":0,"position":0,"desiredState":"playing"}}]"#)
    }

    /// Signs a member in, whose session then knows the device.
    private func attend(_ name: String, with client: BaanderClient) async throws -> (member: String, events: SocketEvents) {
        let earlier = services.network.sent.count
        let sockets = services.network.openSockets.count
        let member = try await pair(name, with: client)
        try await until("a connection") { services.network.openSockets.count > sockets }
        let events = try #require(services.network.socket).events
        events.opened()
        try await until("the registration") { services.network.sent.dropFirst(earlier).contains { $0.contains(#""session.endpoint""#) } }
        events.received(registered(1, as: name))
        return (member, events)
    }

    @Test func aSendToAnotherMemberIsAcceptedAndPlays() async throws {
        let player = FakePlayer()
        services.player = player
        services.device.music = PlayableMedia(containers: ["flac"], audioCodecs: ["flac"], transports: ["file"])
        let client = BaanderClient(services: services, household: Household())
        try await client.perform("server.set", Server())
        let anna = try await attend("anna", with: client)
        let ben = try await attend("ben", with: client)
        try await client.perform("members.choose", Choice(member: anna.member))

        var sends = client.watch("members.send", as: Send.self).makeAsyncIterator()
        ben.events.received(command("prepare", 2, for: "ben"))
        var question: Send.Question?
        while question == nil, let send = try await sends.next() { question = send.question }
        #expect(question?.member == ben.member)
        #expect(question?.title == "Switch to ben?")
        #expect(question?.secondsLeft == 30)

        try await client.perform("members.acceptSend")
        let stops = { services.network.sent.first { $0.contains(#""action":"stop""#) } }
        try await until("the end of Anna's session here") { stops() != nil }
        struct Stop: Decodable { let requestId: String }
        let stop = try JSONDecoder().decode(Stop.self, from: Data(try #require(stops()).utf8))
        anna.events.received(session(2, #","commands":[],"requestResult":{"requestId":"\#(stop.requestId)","outcome":"retained"}"#))
        // The device is Anna's again for later sends before Ben's session begins.
        try await until("Anna's registration") { services.network.sent.count { $0.contains(#""session.endpoint""#) } == 3 }
        anna.events.received(registered(3, as: "anna-next"))
        try await until("Ben's answer") { services.network.sent.contains { $0.contains(#""outcome":"prepared""#) } }
        ben.events.received(command("start", 3, for: "ben"))
        try await until("the song") { player.item != nil }
        #expect(player.item?.source == .address("https://media.baander.app/ben/song-9"))
        #expect(!player.isPaused)

        player.events?.started()
        try await until("the start") { services.network.sent.contains { $0.contains(#""outcome":"started""#) } }
        let playing: Playing = try await client.call("playback")
        #expect(playing.kind == "song" && playing.title == "Tiger" && playing.playing)
        let members: Members = try await client.call("members")
        #expect(members.members.map(\.active) == [false, true])

        try await client.perform("live.pause")
        #expect(player.item == nil)
        #expect(services.network.openSockets.isEmpty)
    }

    @Test func anAppWithoutArgon2HasNoPINs() async throws {
        let client = BaanderClient(services: services, household: Household())
        let members: Members = try await client.call("members")
        #expect(!members.pins)
        #expect(members.members.isEmpty)
    }
}
