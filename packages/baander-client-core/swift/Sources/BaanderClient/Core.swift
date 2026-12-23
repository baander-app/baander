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
    /// Nil once the client has ended.
    private(set) var client: OpaquePointer?
    private var receivers: [Int64: Receiver] = [:]
    private var keys: [Int64: any PrivateKey] = [:]
    private var wakeUp: Task<Void, Never>?
    private let start = ContinuousClock.now

    init(services: any ClientServices, household: Household?) {
        self.services = services
        pins = household?.pins
        var platform = callbacks()
        platform.context = Unmanaged.passRetained(self).toOpaque()
        platform.key_store_count = Int32(services.keyStores.count)
        client = if let household { create(&platform, for: household) } else { baander_client_create(&platform) }
        precondition(client != nil, "A client needs at least one key store.")
    }

    func end() {
        guard let ending = client else { return }
        client = nil
        baander_client_destroy(ending)
        wakeUp?.cancel()
        let left = receivers.values
        receivers = [:]
        for receiver in left { receiver(.failure(.ended)) }
    }

    func start(_ name: String, _ parameters: Data, watch: Bool, receiver: @escaping Receiver) -> Int64 {
        guard let client else {
            receiver(.failure(.ended))
            return 0
        }
        let id = Data(name.utf8).withBytes { name in
            parameters.withBytes { watch ? baander_client_watch(client, name, $0) : baander_client_call(client, name, $0) }
        }
        receivers[id] = receiver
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
        receivers[id] = receiver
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
            receivers.removeValue(forKey: id)?(result)
        } else {
            receivers[id]?(result)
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

    func open(_ key: any PrivateKey, as id: Int64) -> Data {
        keys[id] = key
        return description(of: key.publicKey)
    }

    func key(_ id: Int64) -> (any PrivateKey)? { keys[id] }
    func closeKey(_ id: Int64) { keys[id] = nil }
}

private func create(_ platform: inout baander_platform, for household: Household) -> OpaquePointer? {
    var hasher = pinHasher()
    return Data(household.deviceName.utf8).withBytes { name in
        withUnsafePointer(to: &hasher) { hasher in
            var table = baander_household()
            table.size = MemoryLayout<baander_household>.size
            table.device_name = name
            table.pin_hasher = household.pins == nil ? nil : hasher
            return baander_client_create_for_household(&platform, &table)
        }
    }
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
