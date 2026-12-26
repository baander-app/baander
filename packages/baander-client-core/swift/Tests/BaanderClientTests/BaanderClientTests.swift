@testable import BaanderClient
import Foundation
import Testing

@MainActor
struct BaanderClientTests {
    let services = FakeServices()

    struct Server: Encodable { var address = "https://music.baander.app" }
    struct Login: Encodable { var email = "anna@baander.app", password = "secret123" }
    struct Session: Decodable, Sendable {
        struct Account: Decodable { let name: String }
        let signedIn: Bool
        let account: Account?
    }
    struct Albums: Decodable {
        struct Album: Decodable { let title: String }
        let rows: [Album]
        let loading: Bool
    }

    struct Playing: Decodable, Sendable, Equatable {
        let kind: String
        let title: String
        let playing: Bool
        let remote: Bool
    }

    /// A server with one account and one album. It leaves everything else open, also the live connection without `live`.
    private func serve(live: Bool = false) {
        services.network.respond = { request in
            let json = switch URL(string: request.url)?.path {
            case "/api/auth/login":
                #"{"data":{"user":{"publicId":"user_anna","name":"Anna","email":"anna@baander.app","roles":["ROLE_USER"],"#
                    + #""emailVerifiedAt":"2026-01-02T03:04:05Z"},"accessToken":"access","refreshToken":"refresh","expiresIn":900}}"#
            case "/api/albums", "/api/albums/": 
                request.url.contains("page=2")
                    ? #"{"data":[{"title":"Silver"}],"meta":{"last_page":2,"total":2}}"# : #"{"data":[{"title":"Gold"}],"meta":{"last_page":2,"total":2}}"#
            case "/api/devices": #"{"data":{}}"#
            case "/api/songs", "/api/songs/":
                #"{"data":[{"publicId":"song-1","title":"Tiger","length":200,"available":true},"#
                    + #"{"publicId":"song-2","title":"Fernando","length":250,"available":true}]}"#
            case "/api/ws/tickets" where live:
                #"{"data":{"ticket":"\#(String(repeating: "a", count: 64))","expiresAt":"2099-01-01T00:00:00+00:00"}}"#
            default: ""
            }
            return json.isEmpty ? nil : (200, [HTTPHeader("Content-Type", "application/json")], Data(json.utf8))
        }
    }

    private func signedIn(live: Bool = false) async throws -> BaanderClient {
        serve(live: live)
        let client = BaanderClient(services: services)
        try await client.perform("server.set", Server())
        try await client.perform("session.login", Login())
        return client
    }

    @Test func anUnknownNameFails() async {
        let client = BaanderClient(services: services)
        let failure = await #expect(throws: ClientFailure.self) { try await client.perform("nothing") }
        #expect(failure?.code == "unknown_name")
        #expect(failure?.localizedDescription == "The client core has no operation nothing.")
    }

    @Test func aPersonSignsInAndReads() async throws {
        let client = try await signedIn()
        let albums: Albums = try await client.call("library.albums")
        #expect(albums.rows.map(\.title) == ["Gold"])
        #expect(services.network.requests.last { $0.url.contains("/api/albums") }?.headers.contains { $0.name == "DPoP" } == true)
        #expect(services.keys.keys.count == 1)
    }

    @Test func aCallLeavesNothingBehind() async {
        final class Screen {}
        serve()
        let core = Core(services: services, household: nil)
        weak var left: Screen?
        await withCheckedContinuation { answered in
            let screen = Screen()
            left = screen
            _ = core.start("session", Data(), watch: false) { result in
                withExtendedLifetime(screen) { #expect(throws: Never.self) { try result.get() } }
                answered.resume()
            }
        }
        #expect(left == nil)
        core.end()
    }

    @Test func aWatchGivesThePresentValueAndEachChange() async throws {
        serve()
        let client = BaanderClient(services: services)
        try await client.perform("server.set", Server())
        var sessions = client.watch("session", as: Session.self).makeAsyncIterator()
        #expect(try await sessions.next()?.signedIn == false)
        try await client.perform("session.login", Login())
        var last = try await sessions.next()
        while last?.signedIn == false { last = try await sessions.next() }
        #expect(last?.account?.name == "Anna")
    }

    @Test func aWatchedListGrowsByItsNextPart() async throws {
        let client = try await signedIn()
        let watch = client.watch("library.albums", as: Albums.self)
        var albums = watch.makeAsyncIterator()
        var last = try await albums.next()
        #expect(last?.loading == true)
        while last?.loading == true { last = try await albums.next() }
        #expect(last?.rows.map(\.title) == ["Gold"])
        watch.more()
        while last?.rows.count == 1 { last = try await albums.next() }
        #expect(last?.rows.map(\.title) == ["Gold", "Silver"])
    }

    /// The account's playback session as the server tells this device about it. The kitchen plays.
    private func snapshot(revision: Int, track: Int, state: String, endpoint: String = "") -> String {
        let kitchen = #"{"destinationId":"device-1","name":"Kitchen","kind":"tv","capabilities":["song","volume"],"incarnationId":"kitchen","#
            + #""epoch":1,"observedState":"\#(state)","position":12,"available":true}"#
        return #"{"type":"session.snapshot","data":{"schemaVersion":1,"publicId":"session","revision":\#(revision),"#
            + #""media":{"kind":"song","publicId":"song-\#(track + 1)"},"queue":["song-1","song-2"],"currentTrackIndex":\#(track),"position":12,"#
            + #""desiredState":"\#(state)","observedState":"\#(state)","activeIncarnationId":"kitchen","transfer":null,"#
            + #""destinations":[\#(kitchen)],"commands":[]\#(endpoint)}}"#
    }

    @Test func aRemoteControlFollowsPlaybackThroughItsStates() async throws {
        let client = try await signedIn(live: true)
        try await until("a connection") { services.network.socket != nil }
        let socket = try #require(services.network.socket)
        socket.events.opened()
        try await until("the registration") { services.network.sent.contains { $0.contains("session.endpoint") } }
        let device = try #require(services.network.requests.first { $0.url.hasSuffix("/api/devices") })
        #expect(String(decoding: device.body, as: UTF8.self).contains(#""name":"Living room""#))
        #expect(services.network.sent.contains { $0.contains(#""capabilities":[]"#) && !$0.contains("Living room") })

        var states = client.watch("playback", as: Playing.self).makeAsyncIterator()
        #expect(try await states.next() == Playing(kind: "", title: "", playing: false, remote: false))
        let endpoint = #","endpoint":{"destinationId":"device-2","incarnationId":"living-room","epoch":1,"capability":"secret"}"#
        socket.events.received(snapshot(revision: 1, track: 0, state: "playing", endpoint: endpoint))
        var last = try await states.next()
        while last?.title != "Tiger" { last = try await states.next() }
        #expect(last == Playing(kind: "song", title: "Tiger", playing: true, remote: true))

        try await client.perform("playback.pause")
        try await until("the pause") { services.network.isAsked("/api/session/control") }
        socket.events.received(snapshot(revision: 2, track: 0, state: "paused"))
        while last?.playing != false { last = try await states.next() }
        #expect(last?.title == "Tiger")
        socket.events.received(snapshot(revision: 3, track: 1, state: "playing"))
        while last?.title != "Fernando" || last?.playing != true { last = try await states.next() }

        let failure = await #expect(throws: ClientFailure.self) { try await client.perform("queue.start") }
        #expect(failure?.code == "unknown_name")
    }

    struct Queue: Encodable {
        struct Track: Encodable { var publicId = "song-1", title = "Tiger", length = 200 }
        var sourceId = "album-1", name = "Gold", tracks = [Track()], index = 0
    }

    /// An app that plays a song which the server has to encode. The answer to the encode stays open.
    private func playsAnEncode(on player: FakePlayer) async throws -> (client: BaanderClient, buffer: BufferID, encode: HTTPAnswer) {
        services.player = player
        services.device.music = PlayableMedia(containers: ["ogg"], audioCodecs: ["opus"], transports: ["file"])
        let client = try await signedIn()
        let answered = services.network.respond
        services.network.respond = {
            $0.url.contains("/api/stream/delivery")
                ? (200, [HTTPHeader("Content-Type", "application/json")], Data(#"{"kind":"encoded"}"#.utf8)) : answered($0)
        }
        try await client.perform("queue.start", Queue())
        try await until("an item") { player.item != nil }
        guard case .buffer(let buffer) = player.item?.source else { throw ServiceError("The item has no buffer.") }
        player.events?.needsBuffer()
        try await until("the encode") { services.network.isAsked("/api/stream/track") }
        let request = try #require(services.network.requests.last { $0.url.contains("/api/stream/track") })
        return (client, buffer, try #require(services.network.open[request.id]))
    }

    @Test func mediaOfTheServerFillsTheBufferOfThePlayer() async throws {
        let player = FakePlayer()
        let (client, buffer, encode) = try await playsAnEncode(on: player)
        encode.head(status: 200, headers: [])
        encode.body(Data("Ogg".utf8))
        encode.body(Data("S".utf8))
        #expect(player.buffers[buffer] == nil, "The core has not said yet where the body goes.")
        encode.done()
        try await until("the whole song") { player.ends[buffer] == true }
        #expect(player.buffers[buffer] == Data("OggS".utf8))
        player.events?.started()
        var states = client.watch("playback", as: Playing.self).makeAsyncIterator()
        while let state = try await states.next(), !state.playing {}
        #expect(player.isPaused == false)
    }

    @Test func aBufferThatCannotKeepItsBytesFails() async throws {
        let player = FakePlayer()
        player.isFull = true
        let (client, buffer, encode) = try await playsAnEncode(on: player)
        encode.head(status: 200, headers: [])
        encode.body(Data("Ogg".utf8))
        encode.done()
        try await until("the reason") { services.lines.contains("The disk is full.") }
        try await until("the end of the buffer") { player.ends[buffer] == false }
        withExtendedLifetime(client) {}
    }

    @Test func decodedSamplesAreMeasured() throws {
        let loudness = try #require(Loudness.measured(sampleRate: 48_000, channels: 2, from: tone))
        #expect(abs(loudness.integratedLUFS + 6) < 0.2)
        #expect(loudness.sampleRate == 48_000)
        #expect(loudness.channels == 2)
        let broken = Loudness.measured(sampleRate: 48_000, channels: 2, from: { _ = tone($0); return false })
        #expect(broken == nil)
        let silent = Loudness.measured(sampleRate: 48_000, channels: 2, from: { _ in true })
        #expect(silent == nil)
    }

    @Test func aSongThatIsTooLoudPlaysQuieterOnceItIsMeasured() async throws {
        let player = FakePlayer()
        let meter = FakeLoudnessMeter()
        services.player = player
        services.loudnessMeter = meter
        services.device.music = PlayableMedia(containers: ["flac"], audioCodecs: ["flac"], transports: ["file"])
        let client = try await signedIn()
        let answered = services.network.respond
        services.network.respond = {
            $0.url.contains("/api/stream/delivery")
                ? (200, [HTTPHeader("Content-Type", "application/json")],
                   Data(#"{"kind":"original","url":"https://media.baander.app/song-1"}"#.utf8)) : answered($0)
        }
        try await until("the settings of the sound") { services.network.isAsked("/api/user/audio-preferences") }
        let settings = try #require(services.network.requests.last { $0.url.contains("/api/user/audio-preferences") })
        let preferences = try #require(services.network.open[settings.id])
        preferences.head(status: 200, headers: [HTTPHeader("Content-Type", "application/json")])
        preferences.body(Data(#"{"data":{"payload":{"enabled":false,"normalizationEnabled":true},"version":1}}"#.utf8))
        preferences.done()
        try await client.perform("queue.start", Queue())
        try await until("a measurement") { !meter.asked.isEmpty }
        #expect(meter.asked.first?.address == "https://media.baander.app/song-1")
        #expect(player.item?.isVideo == false)
        #expect(player.level == 1)
        meter.asked.first?.answer.measured(Loudness.measured(sampleRate: 48_000, channels: 2, from: tone))
        try await until("the lower level") { player.level < 0.5 }
        withExtendedLifetime(client) {}
    }

    @Test func aCancelledCallEndsItsRequest() async throws {
        let client = try await signedIn()
        services.network.respond = { _ in nil }
        let read = Task { try await client.call("library.albums", as: Albums.self) }
        while !services.network.isAsked("/api/albums") { await Task.yield() }
        read.cancel()
        await #expect(throws: CancellationError.self) { try await read.value }
        while services.network.isAsked("/api/albums") { await Task.yield() }
    }

    @Test func aRequestThatIsOpenWhenTheClientGoesEndsWithoutEffect() async throws {
        var client: BaanderClient? = try await signedIn()
        while !services.network.isAsked("/api/ws/tickets") { await Task.yield() }
        let answers = Array(services.network.open.values)
        #expect(client != nil)
        client = nil
        while !services.network.open.isEmpty { await Task.yield() }
        let count = services.network.requests.count
        for answer in answers {
            answer.head(status: 201, headers: [])
            answer.body(Data("{}".utf8))
            answer.done()
        }
        #expect(services.network.requests.count == count)
        #expect(services.lines.isEmpty)
    }
}

/// Half a second of a tone at half of full scale, in stereo.
private func tone(_ sink: SampleSink) -> Bool {
    let samples = (0..<24_000).flatMap { frame in
        let value = Float(0.5 * sin(2 * Double.pi * 997 * Double(frame) / 48_000))
        return [value, value]
    }
    samples.withUnsafeBufferPointer { sink.write($0) }
    return true
}
