import BaanderClientCore
import Foundation

/// The context of the core's callbacks. The core holds it until the client has ended.
@MainActor
final class Core {
    typealias Receiver = (Result<Value, ClientFailure>) -> Void

    struct Value {
        let json: Data
        let body: Data
        let bodyType: String
    }

    let services: any ClientServices
    let pins: (any PINHashing)?
    let player: (any MediaPlaying)?
    let loudnessMeter: (any LoudnessMeasuring)?
    /// Nil once the client has ended.
    private(set) var client: OpaquePointer?
    /// What still waits: a call for its one answer, a watch for the failure that ends it.
    private var receivers: [Int64: (receive: Receiver, isWatch: Bool)] = [:]
    private var keys: [Int64: any PrivateKey] = [:]
    private var fillings: [RequestID: Filling] = [:]
    private var wakeUp: Task<Void, Never>?
    private let start = ContinuousClock.now

    /// A request that can fill a buffer of the player. Between its head and the core's word where the body
    /// goes, what arrives of it waits here.
    private struct Filling {
        let buffer: BufferID
        var hasHead = false
        var goesIntoBuffer: Bool?
        var waiting: [@MainActor (Core) -> Void] = []

        var waits: Bool { hasHead && goesIntoBuffer == nil }
    }

    init(services: any ClientServices, household: Household?) {
        self.services = services
        pins = household?.pins
        player = services.player
        loudnessMeter = services.loudnessMeter
        var platform = callbacks()
        if loudnessMeter == nil { platform.measure_loudness = nil }
        platform.context = Unmanaged.passRetained(self).toOpaque()
        platform.key_store_count = Int32(services.keyStores.count)
        var table = playerCallbacks()
        client = encoded(services.device).withBytes { device in
            withUnsafePointer(to: &table) { table in
                platform.device = device
                platform.player = player == nil ? nil : table
                return if let household { create(&platform, for: household) } else { baander_client_create(&platform) }
            }
        }
        precondition(client != nil, "A client needs at least one key store.")
    }

    func end() {
        guard let ending = client else { return }
        client = nil
        baander_client_destroy(ending)
        wakeUp?.cancel()
        let left = receivers.values
        receivers = [:]
        for receiver in left { receiver.receive(.failure(.ended)) }
    }

    func start(_ name: String, _ parameters: Data, watch: Bool, receiver: @escaping Receiver) -> Int64 {
        guard let client else {
            receiver(.failure(.ended))
            return 0
        }
        let id = Data(name.utf8).withBytes { name in
            parameters.withBytes { watch ? baander_client_watch(client, name, $0) : baander_client_call(client, name, $0) }
        }
        receivers[id] = (receiver, watch)
        return id
    }

    func call(_ name: String, _ parameters: Data, body: Data, type: String, receiver: @escaping Receiver) -> Int64 {
        guard let client else {
            receiver(.failure(.ended))
            return 0
        }
        let id = Data(name.utf8).withBytes { name in
            parameters.withBytes { parameters in
                body.withBytes { body in
                    Data(type.utf8).withBytes { baander_client_call_with_body(client, name, parameters, body, $0) }
                }
            }
        }
        receivers[id] = (receiver, false)
        return id
    }

    func tell(_ id: Int64, _ command: Int) {
        if let client { baander_client_watch_tell(client, id, Int32(command)) }
    }

    func cancel(_ id: Int64) {
        receivers[id] = nil
        if let client { baander_client_cancel(client, id) }
    }

    // MARK: What the core asks

    func received(_ id: Int64, _ result: Result<Value, ClientFailure>) {
        if case .failure(let failure) = result {
            if id == 0 { services.log(failure.message) }
            receivers.removeValue(forKey: id)?.receive(result)
        } else if let receiver = receivers[id] {
            if !receiver.isWatch { receivers[id] = nil }
            receiver.receive(result)
        }
    }

    var monotonicMilliseconds: Int64 { milliseconds(start.duration(to: .now)) }

    func wake(at time: Int64) {
        wakeUp?.cancel()
        wakeUp = nil
        guard time != Int64.max else { return }
        let instant = start.advanced(by: .milliseconds(time))
        wakeUp = Task { [weak self] in
            if instant > .now { try? await Task.sleep(until: instant, clock: .continuous) }
            guard !Task.isCancelled, let client = self?.client else { return }
            baander_client_run(client)
        }
    }

    // MARK: Requests

    func start(_ request: HTTPRequest, filling buffer: BufferID) {
        if buffer != 0 { fillings[request.id] = Filling(buffer: buffer) }
        services.networking.start(request, answer: HTTPAnswer(core: self, id: request.id))
    }

    func cancelRequest(_ id: RequestID) {
        fillings[id] = nil
        services.networking.cancel(id)
    }

    func receivedHead(of id: RequestID) {
        fillings[id]?.hasHead = true
    }

    func receive(_ id: RequestID, intoBuffer: Bool) {
        guard let filling = fillings[id] else { return }
        fillings[id]?.goesIntoBuffer = intoBuffer
        fillings[id]?.waiting = []
        if intoBuffer { player?.empty(filling.buffer) }
        for step in filling.waiting { step(self) }
    }

    func received(_ data: Data, of id: RequestID) {
        guard let client else { return }
        guard let filling = fillings[id] else { return data.withBytes { _ = baander_client_http_body(client, id, $0) } }
        if filling.waits {
            fillings[id]?.waiting.append { $0.received(data, of: id) }
        } else if filling.goesIntoBuffer == true {
            do throws(ServiceError) {
                try player?.add(data, to: filling.buffer)
                report(BAANDER_BUFFER_GREW, filling.buffer)
            } catch {
                services.log(error.reason)
                report(BAANDER_BUFFER_FAILED, filling.buffer)
            }
        } else {
            data.withBytes { _ = baander_client_http_body(client, id, $0) }
        }
    }

    func finished(_ id: RequestID, _ error: Int32, _ detail: String) {
        guard let client else { return }
        if fillings[id]?.waits == true {
            fillings[id]?.waiting.append { $0.finished(id, error, detail) }
            return
        }
        fillings[id] = nil
        Data(detail.utf8).withBytes { _ = baander_client_http_done(client, id, error, $0) }
    }

    func report(_ event: Int, _ id: Int64, _ value: Double = 0) {
        if let client { _ = baander_client_player_event(client, Int32(event), id, value) }
    }

    func measure(_ address: String, as id: Int64) {
        loudnessMeter?.measure(address, answer: LoudnessAnswer(core: self, id: id))
    }

    // MARK: Keys

    func open(_ key: any PrivateKey, as id: Int64) -> Data {
        keys[id] = key
        return description(of: key.publicKey)
    }

    func key(_ id: Int64) -> (any PrivateKey)? { keys[id] }
    func closeKey(_ id: Int64) { keys[id] = nil }
}

private func create(_ platform: inout baander_platform, for household: Household) -> OpaquePointer? {
    guard household.pins != nil else { return baander_client_create_for_household(&platform, nil) }
    var hasher = pinHasher()
    return baander_client_create_for_household(&platform, &hasher)
}

private func milliseconds(_ duration: Duration) -> Int64 {
    duration.components.seconds * 1000 + duration.components.attoseconds / 1_000_000_000_000_000
}

private func description(of key: PublicKey) -> Data {
    let jwk = ["kty": "EC", "crv": "P-256", "x": base64URL(key.x), "y": base64URL(key.y)]
    struct Description: Encodable {
        let algorithm: String
        let jwk: [String: String]
    }
    return encoded(Description(algorithm: "ES256", jwk: jwk))
}

private func base64URL(_ data: Data) -> String {
    data.base64EncodedString().replacing("+", with: "-").replacing("/", with: "_").replacing("=", with: "")
}

/// Values of this package's own, which always encode.
func encoded(_ value: some Encodable) -> Data {
    do { return try JSONEncoder().encode(value) } catch { preconditionFailure("\(error)") }
}
