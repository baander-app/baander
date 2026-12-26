import BaanderClientCore
import Foundation

/// What an app does for the client core. Everything runs on the main actor.
@MainActor
public protocol ClientServices: AnyObject {
    var networking: any Networking { get }
    var storage: any PrivateStorage { get }
    /// The places where the app can keep private keys, the preferred one first. At least one.
    var keyStores: [any KeyStore] { get }
    /// Read once, when the client begins. Nil for an app that plays nothing.
    var player: (any MediaPlaying)? { get }
    /// Read once, when the client begins. Nil for an app that cannot measure, where loudness normalization has no effect.
    var loudnessMeter: (any LoudnessMeasuring)? { get }
    var device: DeviceDescription { get }
    /// One line, which never holds a token or a key.
    func log(_ line: String)
}

extension ClientServices {
    public var player: (any MediaPlaying)? { nil }
    public var loudnessMeter: (any LoudnessMeasuring)? { nil }
}

/// What the account's other devices and its list of sign-ins show of this one, and what its player plays.
public struct DeviceDescription: Sendable, Encodable {
    public enum Kind: String, Sendable, Encodable {
        case television = "tv"
        case mobile
        case other = "browser"
    }

    public var name: String
    public var kind: Kind
    /// A player plays nothing of a kind that is not described.
    public var music: PlayableMedia?
    public var video: PlayableMedia?

    public init(name: String, kind: Kind, music: PlayableMedia? = nil, video: PlayableMedia? = nil) {
        self.name = name
        self.kind = kind
        self.music = music
        self.video = video
    }
}

/// A device that several people share, such as a television. Its members sign in with a code that they
/// approve on their phone.
public struct Household {
    /// Nobody can have a PIN without it.
    public let pins: (any PINHashing)?

    public init(pins: (any PINHashing)? = nil) {
        self.pins = pins
    }
}

public struct Argon2Cost: Sendable, Equatable {
    public let memoryKiB: Int
    public let iterations: Int
    public let lanes: Int
}

/// Argon2id of version 1.3 (RFC 9106), from a library of the app's choice: the systems have none.
@MainActor
public protocol PINHashing: AnyObject {
    /// This many bytes of the hash. The core waits for them.
    func argon2id(_ pin: Data, salt: Data, cost: Argon2Cost, count: Int) throws(ServiceError) -> Data
}

// MARK: - Networking

public typealias RequestID = Int64
public typealias ConnectionID = Int64

public struct HTTPRequest: Sendable {
    public let id: RequestID
    public let method: String
    public let url: String
    public let headers: [HTTPHeader]
    public let body: Data
    /// Without it a 3xx answer is delivered like any other.
    public let followsRedirects: Bool
    /// The request fails when nothing is transferred for this long; nil for the system's time.
    public let inactivityTimeout: Duration?
}

public struct HTTPHeader: Sendable, Equatable {
    public let name: String
    public let value: String

    public init(_ name: String, _ value: String) {
        self.name = name
        self.value = value
    }
}

/// Why a request got no whole answer.
public enum HTTPProblem: Int32, Sendable {
    /// No network, no such host, nobody listening, or a certificate that is not trusted.
    case unreachable = 1
    case timedOut = 2
    /// The connection ended inside the answer.
    case interrupted = 3
    /// The answer breaks its protocol.
    case invalid = 4
}

public struct SocketRequest: Sendable {
    public let id: ConnectionID
    public let url: String
    /// The `Origin` header of the handshake.
    public let origin: String
    /// The app may end a connection whose message has more bytes; 0 for no limit.
    public let maximumMessageSize: Int
}

@MainActor
public protocol Networking: AnyObject {
    /// Reports what the server answers to `answer`, now or later.
    func start(_ request: HTTPRequest, answer: HTTPAnswer)
    func cancel(_ request: RequestID)

    /// Opens a WebSocket and reports what becomes of it to `events`.
    func open(_ request: SocketRequest, events: SocketEvents)
    /// Sends one text message. False when the connection did not take it.
    func send(_ text: String, on connection: ConnectionID) -> Bool
    func close(_ connection: ConnectionID)
}

// MARK: - Loudness

/// Measures how loud songs are, so that the core can play them equally loud.
@MainActor
public protocol LoudnessMeasuring: AnyObject {
    /// Has the media decoded away from the main thread and measured with `Loudness.measured`, one after the other,
    /// and reports to `answer`. The address may be signed, so it goes into no log.
    func measure(_ address: String, answer: LoudnessAnswer)
}

/// How loud a whole track is, by ITU-R BS.1770-4.
public struct Loudness: Sendable, Equatable {
    public let integratedLUFS: Double
    public let samplePeakDBFS: Double
    public let truePeakDBTP: Double
    public let sampleRate: Int
    public let channels: Int

    /// Measures decoded samples, on any thread. The source writes them to its sink in parts of any length on the
    /// same thread, and answers false when it could not read all of the media.
    ///
    /// Nil for such a source, for less than 400 ms, and for a sample rate or a number of channels that the meter
    /// does not take. It takes six channels at most, and the app mixes wider sound down to stereo.
    public static func measured(sampleRate: Int, channels: Int, from source: @escaping (SampleSink) -> Bool) -> Loudness? {
        let samples = Samples(source: source)
        var loudness = baander_loudness()
        loudness.size = MemoryLayout<baander_loudness>.size
        let status = withExtendedLifetime(samples) {
            baander_measure_loudness(Int32(sampleRate), Int32(channels), { context, sink in
                guard let context, let sink else { return 0 }
                return Unmanaged<Samples>.fromOpaque(context).takeUnretainedValue().source(SampleSink(sink: sink)) ? 1 : 0
            }, Unmanaged.passUnretained(samples).toOpaque(), &loudness)
        }
        guard status == Int32(BAANDER_DONE) else { return nil }
        return Loudness(
            integratedLUFS: loudness.integrated_lufs,
            samplePeakDBFS: loudness.sample_peak_dbfs,
            truePeakDBTP: loudness.true_peak_dbtp,
            sampleRate: Int(loudness.sample_rate),
            channels: Int(loudness.channels)
        )
    }

    private final class Samples {
        let source: (SampleSink) -> Bool

        init(source: @escaping (SampleSink) -> Bool) {
            self.source = source
        }
    }
}

/// Takes decoded samples during the call that got it, and not after it.
public struct SampleSink {
    let sink: OpaquePointer

    /// Adds whole frames of samples at full scale 1.0, interleaved in the order L, R, C, LFE, Ls, Rs.
    public func write(_ samples: UnsafeBufferPointer<Float>) {
        baander_sample_sink_write(sink, samples.baseAddress, samples.count)
    }
}

// MARK: - Storage and keys

/// A failure with its reason in words for a person.
public struct ServiceError: Error, Sendable {
    public let reason: String

    public init(_ reason: String) {
        self.reason = reason
    }
}

/// Small named entries that outlive the app and that only this user can read, `logouts/a.json` for example.
@MainActor
public protocol PrivateStorage: AnyObject {
    /// Nil when there is no such entry.
    func read(_ name: String) throws(ServiceError) -> Data?
    /// Replaces the whole entry. When it fails or is cut off, the earlier one stays.
    func write(_ data: Data, to name: String) throws(ServiceError)
    /// An entry that does not exist counts as removed.
    func remove(_ name: String) throws(ServiceError)
    /// The full names of the entries whose name begins with this.
    func names(beginningWith prefix: String) -> [String]
}

public struct KeyStoreState: Sendable, Encodable {
    /// Stored sessions name the store of their key by it, so it stays the same for good.
    public var name: String
    public var usable: Bool
    /// Something is wrong that a person can mend.
    public var faulty: Bool
    /// What a settings page calls the store, or why it is not usable.
    public var summary: String

    public init(name: String, usable: Bool = true, faulty: Bool = false, summary: String) {
        self.name = name
        self.usable = usable
        self.faulty = faulty
        self.summary = summary
    }
}

/// The public half of a P-256 key, as the Secure Enclave has them.
public struct PublicKey: Sendable {
    let x: Data
    let y: Data

    /// The coordinates, 32 bytes each. They are the last 64 bytes of the X9.63 form.
    public init(x: Data, y: Data) {
        self.x = x
        self.y = y
    }
}

@MainActor
public protocol PrivateKey: AnyObject {
    var publicKey: PublicKey { get }
    /// The 64 bytes of r and s of an ECDSA signature with SHA-256.
    func signature(for data: Data) throws(ServiceError) -> Data
}

@MainActor
public protocol KeyStore: AnyObject {
    var state: KeyStoreState { get }
    func create(_ name: String) throws(ServiceError) -> any PrivateKey
    /// Nil when there is no such key.
    func load(_ name: String) throws(ServiceError) -> (any PrivateKey)?
    /// A key that does not exist counts as removed.
    func remove(_ name: String) throws(ServiceError)
}
