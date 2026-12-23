import BaanderClient
import Foundation

/// The services of an app in memory. A test answers the requests with `respond`.
@MainActor
final class FakeServices: ClientServices {
    let network = FakeNetwork()
    let entries = FakeStorage()
    let keys = FakeKeyStore()
    private(set) var lines: [String] = []

    var networking: any Networking { network }
    var storage: any PrivateStorage { entries }
    var keyStores: [any KeyStore] { [keys] }
    let device = DeviceDescription(name: "Living room", kind: .television)
    func log(_ line: String) { lines.append(line) }
}

@MainActor
final class FakeNetwork: Networking {
    typealias Response = (status: Int, headers: [HTTPHeader], body: Data)

    /// The answer to a request, or nil to leave it open.
    var respond: (HTTPRequest) -> Response? = { _ in nil }
    private(set) var requests: [HTTPRequest] = []
    private(set) var open: [RequestID: HTTPAnswer] = [:]
    private(set) var socket: (request: SocketRequest, events: SocketEvents)?
    private(set) var sent: [String] = []

    /// Whether a request to this path is open.
    func isAsked(_ path: String) -> Bool {
        requests.contains { open[$0.id] != nil && $0.url.contains(path) }
    }

    func start(_ request: HTTPRequest, answer: HTTPAnswer) {
        requests.append(request)
        guard let response = respond(request) else {
            open[request.id] = answer
            return
        }
        answer.head(status: response.status, headers: response.headers)
        answer.body(response.body)
        answer.done()
    }

    func cancel(_ request: RequestID) { open[request] = nil }

    func open(_ request: SocketRequest, events: SocketEvents) { socket = (request, events) }
    func send(_ text: String, on connection: ConnectionID) -> Bool {
        sent.append(text)
        return socket?.request.id == connection
    }
    func close(_ connection: ConnectionID) { socket = nil }
}

@MainActor
final class FakeStorage: PrivateStorage {
    var entries: [String: Data] = [:]

    func read(_ name: String) throws(ServiceError) -> Data? { entries[name] }
    func write(_ data: Data, to name: String) throws(ServiceError) { entries[name] = data }
    func remove(_ name: String) throws(ServiceError) { entries[name] = nil }
    func names(beginningWith prefix: String) -> [String] { entries.keys.filter { $0.hasPrefix(prefix) }.sorted() }
}

@MainActor
final class FakeKeyStore: KeyStore {
    var keys: [String: FakeKey] = [:]
    var state = KeyStoreState(name: "keychain", summary: "Keychain")

    func create(_ name: String) throws(ServiceError) -> any PrivateKey {
        let key = FakeKey()
        keys[name] = key
        return key
    }
    func load(_ name: String) throws(ServiceError) -> (any PrivateKey)? { keys[name] }
    func remove(_ name: String) throws(ServiceError) { keys[name] = nil }
}

@MainActor
final class FakeKey: PrivateKey {
    let publicKey = PublicKey(x: Data(repeating: 0xfb, count: 32), y: Data(repeating: 2, count: 32))
    func signature(for data: Data) throws(ServiceError) -> Data { Data(repeating: 3, count: 64) }
}

/// Stands in for Argon2id: the PIN and the salt again and again.
@MainActor
final class FakePINHashing: PINHashing {
    private(set) var costs: [Argon2Cost] = []

    func argon2id(_ pin: Data, salt: Data, cost: Argon2Cost, count: Int) throws(ServiceError) -> Data {
        costs.append(cost)
        let source = Array(pin + salt)
        return Data((0..<count).map { source[$0 % source.count] })
    }
}
