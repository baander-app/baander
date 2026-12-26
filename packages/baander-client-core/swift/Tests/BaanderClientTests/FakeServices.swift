import BaanderClient
import Foundation
import Testing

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
    var player: (any MediaPlaying)?
    var loudnessMeter: (any LoudnessMeasuring)?
    var device = DeviceDescription(name: "Living room", kind: .television)
    func log(_ line: String) { lines.append(line) }
}

/// Lets the core work until this is so, for five seconds at most.
@MainActor
func until(_ what: Comment, _ holds: () -> Bool) async throws {
    let end = ContinuousClock.now + .seconds(5)
    while !holds() && .now < end { await Task.yield() }
    try #require(holds(), what)
}

@MainActor
final class FakeNetwork: Networking {
    typealias Response = (status: Int, headers: [HTTPHeader], body: Data)

    /// The answer to a request, or nil to leave it open.
    var respond: (HTTPRequest) -> Response? = { _ in nil }
    private(set) var requests: [HTTPRequest] = []
    private(set) var open: [RequestID: HTTPAnswer] = [:]
    /// The connection that was opened last.
    private(set) var socket: (request: SocketRequest, events: SocketEvents)?
    private(set) var openSockets: Set<ConnectionID> = []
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

    func open(_ request: SocketRequest, events: SocketEvents) {
        socket = (request, events)
        openSockets.insert(request.id)
    }
    func send(_ text: String, on connection: ConnectionID) -> Bool {
        sent.append(text)
        return openSockets.contains(connection)
    }
    func close(_ connection: ConnectionID) { openSockets.remove(connection) }
}

/// A player that opens everything and plays nothing. A test reports what becomes of an item with `events`.
@MainActor
final class FakePlayer: MediaPlaying {
    private(set) var item: PlayerItem?
    private(set) var events: PlayerEvents?
    private(set) var isPaused = false
    private(set) var level = 1.0
    private(set) var buffers: [BufferID: Data] = [:]
    /// Whether each buffer that ended was whole.
    private(set) var ends: [BufferID: Bool] = [:]
    /// No buffer can keep its bytes.
    var isFull = false

    func open(_ item: PlayerItem, paused: Bool, events: PlayerEvents) throws(ServiceError) {
        self.item = item
        self.events = events
        isPaused = paused
        level = item.level
    }
    func close(_ item: ItemID) {
        if self.item?.id == item { self.item = nil }
    }
    func setPaused(_ paused: Bool, _ item: ItemID) { isPaused = paused }
    func seek(_ item: ItemID, to seconds: Double) {}
    func position(of item: ItemID) -> Double { 12 }
    func setLevel(_ level: Double, of item: ItemID) { self.level = level }
    func setVolume(_ volume: Double) {}
    func setMuted(_ muted: Bool) {}
    func setSpeed(_ speed: Double) {}
    func add(_ data: Data, to buffer: BufferID) throws(ServiceError) {
        guard !isFull else { throw ServiceError("The disk is full.") }
        buffers[buffer, default: Data()].append(data)
    }
    func empty(_ buffer: BufferID) { buffers[buffer] = Data() }
    func end(_ buffer: BufferID, whole: Bool) { ends[buffer] = whole }
    func drop(_ buffer: BufferID) { buffers[buffer] = nil }
}

/// Notes what it is to measure. A test answers.
@MainActor
final class FakeLoudnessMeter: LoudnessMeasuring {
    private(set) var asked: [(address: String, answer: LoudnessAnswer)] = []

    func measure(_ address: String, answer: LoudnessAnswer) { asked.append((address, answer)) }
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
