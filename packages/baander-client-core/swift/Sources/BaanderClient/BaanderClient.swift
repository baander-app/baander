import Foundation

/// Bånder's client core. It holds the rules of a client: an app names what it wants and shows what it gets.
///
/// The names and the shapes of their values are in the package's README. A value decodes into a type of the
/// app's choice.
@MainActor
public final class BaanderClient {
    private let core: Core

    /// The client of one person on their own device, or with a household the one of a device that several
    /// people share.
    ///
    /// The names of a server's data belong to the member who uses the shared device. They fail with
    /// `no_active_member` while nobody does, and with `member_changed` when that member's turn ends.
    public init(services: any ClientServices, household: Household? = nil) {
        core = Core(services: services, household: household)
    }

    deinit {
        // The last reference may go on any thread, and the core ends on its own.
        Task { @MainActor [core] in core.end() }
    }

    /// Carries out the operation with this name, or reads the present value of a state.
    public func call<Value: Decodable>(
        _ name: String, _ parameters: some Encodable = NoParameters(), as type: Value.Type = Value.self
    ) async throws -> Value {
        try decode(try await answer(name, parameters).json)
    }

    /// Carries out an operation whose value does not matter.
    public func perform(_ name: String, _ parameters: some Encodable = NoParameters()) async throws {
        _ = try await answer(name, parameters)
    }

    /// Reads bytes such as a picture, with their media type.
    public func data(_ name: String, _ parameters: some Encodable = NoParameters()) async throws -> (data: Data, type: String) {
        let answer = try await answer(name, parameters)
        return (answer.body, answer.bodyType)
    }

    /// Carries out an operation that takes bytes, such as a picture to upload.
    public func upload<Value: Decodable>(
        _ name: String, _ parameters: some Encodable = NoParameters(), data: Data, type: String
    ) async throws -> Value {
        let parameters = try JSONEncoder().encode(parameters)
        return try decode(try await received { [core] in core.call(name, parameters, body: data, type: type, receiver: $0) }.json)
    }

    /// Follows a state: its present value, then every change, until the failure that ends it.
    public func watch<Value: Decodable & Sendable>(
        _ name: String, _ parameters: some Encodable = NoParameters(), as type: Value.Type = Value.self
    ) -> Watch<Value> {
        let watch = WatchedState()
        let values = AsyncThrowingStream<Value, any Error>(bufferingPolicy: .unbounded) { continuation in
            do {
                let id = core.start(name, try JSONEncoder().encode(parameters), watch: true) { result in
                    do {
                        continuation.yield(try decode(try result.get().json))
                    } catch {
                        continuation.finish(throwing: error)
                    }
                }
                watch.tell = { [weak core] in core?.tell(id, $0) }
                continuation.onTermination = { [weak core] _ in
                    Task { @MainActor in core?.cancel(id) }
                }
            } catch {
                continuation.finish(throwing: error)
            }
        }
        return Watch(values: values, state: watch)
    }

    private func answer(_ name: String, _ parameters: some Encodable) async throws -> Core.Value {
        let parameters = try JSONEncoder().encode(parameters)
        return try await received { [core] in core.start(name, parameters, watch: false, receiver: $0) }
    }

    private func received(_ start: (@escaping Core.Receiver) -> Int64) async throws -> Core.Value {
        let pending = Pending()
        return try await withTaskCancellationHandler {
            try await withCheckedThrowingContinuation { continuation in
                pending.continuation = continuation
                pending.id = start { pending.finish(with: $0.mapError { $0 }) }
                if Task.isCancelled { pending.cancel(in: core) }
            }
        } onCancel: {
            Task { @MainActor [core] in pending.cancel(in: core) }
        }
    }
}

/// A call that waits for its one answer, which may be that its task was cancelled.
@MainActor
private final class Pending {
    var continuation: CheckedContinuation<Core.Value, any Error>?
    var id: Int64 = 0

    func finish(with result: Result<Core.Value, any Error>) {
        continuation?.resume(with: result)
        continuation = nil
    }

    func cancel(in core: Core) {
        guard continuation != nil else { return }
        core.cancel(id)
        finish(with: .failure(CancellationError()))
    }
}

private func decode<Value: Decodable>(_ json: Data) throws -> Value {
    try JSONDecoder().decode(Value.self, from: json)
}

public struct NoParameters: Encodable {
    public init() {}
}

/// Why an operation failed.
public struct ClientFailure: Error, Decodable, Equatable, Sendable {
    /// One or more sentences to show.
    public let message: String
    /// `server_unreachable` for example, or the server's own code.
    public let code: String
    public let status: Int?
    public let reason: String?
    public let retryAfterSeconds: Int?

    static let ended = ClientFailure(message: "The client has ended.", code: "client_ended", status: nil, reason: nil, retryAfterSeconds: nil)
}

extension ClientFailure {
    init(json: Data) {
        self = (try? JSONDecoder().decode(ClientFailure.self, from: json))
            ?? ClientFailure(message: String(decoding: json, as: UTF8.self), code: "internal_error", status: nil, reason: nil, retryAfterSeconds: nil)
    }
}

extension ClientFailure: LocalizedError {
    public var errorDescription: String? { message }
}
