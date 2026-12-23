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
        let client = BaanderClient(services: services, household: Household(deviceName: "Living room", pins: pins))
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

    @Test func anAppWithoutArgon2HasNoPINs() async throws {
        let client = BaanderClient(services: services, household: Household(deviceName: "Hall"))
        let members: Members = try await client.call("members")
        #expect(!members.pins)
        #expect(members.members.isEmpty)
    }
}
