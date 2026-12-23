import BaanderClient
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

    /// A server with one account and one album. It leaves everything else open.
    private func serve() {
        services.network.respond = { request in
            let json = switch URL(string: request.url)?.path {
            case "/api/auth/login":
                #"{"data":{"user":{"publicId":"user_anna","name":"Anna","email":"anna@baander.app","roles":["ROLE_USER"],"#
                    + #""emailVerifiedAt":"2026-01-02T03:04:05Z"},"accessToken":"access","refreshToken":"refresh","expiresIn":900}}"#
            case "/api/albums", "/api/albums/": 
                request.url.contains("page=2")
                    ? #"{"data":[{"title":"Silver"}],"meta":{"last_page":2,"total":2}}"# : #"{"data":[{"title":"Gold"}],"meta":{"last_page":2,"total":2}}"#
            default: ""
            }
            return json.isEmpty ? nil : (200, [HTTPHeader("Content-Type", "application/json")], Data(json.utf8))
        }
    }

    private func signedIn() async throws -> BaanderClient {
        serve()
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
