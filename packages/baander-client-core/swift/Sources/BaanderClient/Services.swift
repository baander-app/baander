import Foundation

/// What an app does for the client core. Everything runs on the main actor.
@MainActor
public protocol ClientServices: AnyObject {
    var networking: any Networking { get }
    var storage: any PrivateStorage { get }
    /// The places where the app can keep private keys, the preferred one first. At least one.
    var keyStores: [any KeyStore] { get }
    /// One line, which never holds a token or a key.
    func log(_ line: String)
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
