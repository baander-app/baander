import BaanderClientCore
import Foundation

/// Takes what the server answers to one request. It does nothing any more once the core has cancelled the
/// request or the client is gone.
@MainActor
public struct HTTPAnswer {
    weak var core: Core?
    let id: RequestID

    public func head(status: Int, headers: [HTTPHeader]) {
        guard let client = core?.client else { return }
        withBytes(of: headers.flatMap { [Data($0.name.utf8), Data($0.value.utf8)] }) { parts in
            let pairs = stride(from: 0, to: parts.count, by: 2).map { baander_header(name: parts[$0], value: parts[$0 + 1]) }
            _ = baander_client_http_head(client, id, Int32(status), pairs, pairs.count)
        }
        core?.receivedHead(of: id)
    }

    /// The next part of the body.
    public func body(_ data: Data) {
        core?.received(data, of: id)
    }

    public func done() {
        core?.finished(id, Int32(BAANDER_HTTP_COMPLETE), "")
    }

    /// The reason is the system's words for the problem.
    public func fail(_ problem: HTTPProblem, reason: String) {
        core?.finished(id, problem.rawValue, reason)
    }
}

/// Takes what becomes of one WebSocket. It does nothing any more once the core has closed the connection
/// or the client is gone.
@MainActor
public struct SocketEvents {
    weak var core: Core?
    let id: ConnectionID

    public func opened() {
        guard let client = core?.client else { return }
        _ = baander_client_socket_opened(client, id)
    }

    /// One whole text message.
    public func received(_ text: String) {
        guard let client = core?.client else { return }
        Data(text.utf8).withBytes { _ = baander_client_socket_received(client, id, $0) }
    }

    /// The server has closed the connection.
    public func closed(reason: String) {
        end(failed: false, reason)
    }

    /// The connection never opened or broke.
    public func failed(reason: String) {
        end(failed: true, reason)
    }

    private func end(failed: Bool, _ reason: String) {
        guard let client = core?.client else { return }
        Data(reason.utf8).withBytes { _ = baander_client_socket_ended(client, id, failed ? 1 : 0, $0) }
    }
}

/// Takes what became of one measurement. It does nothing any more once the client is gone.
@MainActor
public struct LoudnessAnswer {
    weak var core: Core?
    let id: Int64

    /// Nil for media that could not be measured, or not now: the core asks again when the song starts the next time.
    public func measured(_ loudness: Loudness?) {
        guard let client = core?.client else { return }
        guard let loudness else {
            _ = baander_client_loudness_measured(client, id, nil)
            return
        }
        var table = baander_loudness()
        table.size = MemoryLayout<baander_loudness>.size
        table.integrated_lufs = loudness.integratedLUFS
        table.sample_peak_dbfs = loudness.samplePeakDBFS
        table.true_peak_dbtp = loudness.truePeakDBTP
        table.sample_rate = Int32(loudness.sampleRate)
        table.channels = Int32(loudness.channels)
        _ = baander_client_loudness_measured(client, id, &table)
    }
}

// MARK: - Bytes

extension Data {
    init(_ bytes: baander_bytes) {
        self = bytes.data.map { Data(bytes: $0, count: bytes.size) } ?? Data()
    }

    func withBytes<Result>(_ body: (baander_bytes) throws -> Result) rethrows -> Result {
        try withUnsafeBytes { try body(baander_bytes(data: $0.baseAddress, size: $0.count)) }
    }
}

extension String {
    init(_ bytes: baander_bytes) {
        self = String(decoding: UnsafeRawBufferPointer(start: bytes.data, count: bytes.size), as: UTF8.self)
    }
}

/// The parts one after the other in one block of memory, valid during the call.
private func withBytes(of parts: [Data], _ body: ([baander_bytes]) -> Void) {
    let joined = parts.reduce(into: Data()) { $0.append($1) }
    joined.withUnsafeBytes { memory in
        var offset = 0
        body(parts.map { part in
            defer { offset += part.count }
            return baander_bytes(data: memory.baseAddress?.advanced(by: offset), size: part.count)
        })
    }
}
