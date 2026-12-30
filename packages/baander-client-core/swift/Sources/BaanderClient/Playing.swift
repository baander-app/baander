import BaanderClientCore
import Foundation

public typealias ItemID = Int64
public typealias BufferID = Int64

/// The app's player. It plays the items the core names; which item, when and how loud is the core's decision.
///
/// One item is the current one. The core opens the next one after the end of the one before it, and has the
/// server make a stream with the picture, the sound and the subtitles that a person chose. A command for an
/// item that is not open does nothing.
@MainActor
public protocol MediaPlaying: AnyObject {
    /// Makes this the current item, in place of any other one. Fails when this player cannot play at all.
    func open(_ item: PlayerItem, paused: Bool, events: PlayerEvents) throws(ServiceError)
    func close(_ item: ItemID)

    func setPaused(_ paused: Bool, _ item: ItemID)
    func seek(_ item: ItemID, to seconds: Double)
    /// The position now, more recent than the last event; seconds.
    func position(of item: ItemID) -> Double
    /// The loudness of the item from 0 to 1 below the player's volume.
    func setLevel(_ level: Double, of item: ItemID)

    // These hold for every item, also for later ones. They start at 1, false and 1.
    func setVolume(_ volume: Double)
    func setMuted(_ muted: Bool)
    /// The pitch stays.
    func setSpeed(_ speed: Double)

    /// The next bytes of a buffer, which is new when nothing was added to it before. Fails when it cannot
    /// keep them, for example on a full disk.
    func add(_ data: Data, to buffer: BufferID) throws(ServiceError)
    /// Takes all bytes out of the buffer, because the media arrives from its beginning again.
    func empty(_ buffer: BufferID)
    /// No more bytes come: the buffer is whole, or its items fail where it ends.
    func end(_ buffer: BufferID, whole: Bool)
    /// Frees the buffer. An item that still reads it fails.
    func drop(_ buffer: BufferID)
}

public struct PlayerItem: Sendable, Equatable {
    public enum Source: Sendable, Equatable {
        /// The address may be signed, so it goes into no log.
        case address(String)
        /// Media that the core requests for the player.
        case buffer(BufferID)
    }

    /// The core uses no number twice.
    public let id: ItemID
    public let source: Source
    /// Where the item begins, in seconds. A buffer has no position before the whole of it has arrived.
    public let start: Double
    /// Its loudness from 0 to 1 below the player's volume.
    public let level: Double
    /// The pictures of a video in a second, for a screen that can show each one equally long.
    public let frameRate: Double?
    /// It starts again at its end, so that only a failure ends it.
    public let loops: Bool
    /// It shows its last picture after its end, where `seek` and `setPaused` go on with it.
    public let staysAtEnd: Bool
    /// It is a video, and neither music nor radio.
    public let isVideo: Bool
}

/// Takes what the player reports about one item. It does nothing any more once the client is gone.
@MainActor
public struct PlayerEvents {
    public enum End: Int32, Sendable {
        /// The media ended, wherever its duration says that it does.
        case finished = 0
        case failed = 1
        /// No sound output could be opened, so another version of the media would not sound either.
        case noOutput = 2
        /// The file names no places, so the player cannot begin or go on in the middle of it. From its beginning it plays.
        case noPlaces = 3
    }

    weak var core: Core?
    let item: ItemID
    let buffer: BufferID?

    /// The item is open and plays, or stands at its start when paused.
    public func started() { report(BAANDER_ITEM_STARTED) }
    /// The item goes on, or stands at its new position when paused, after it was opened or moved.
    public func settled() { report(BAANDER_ITEM_SETTLED) }
    /// Nothing more comes of the item, unless it stays at its end and is moved. Neither `close` nor an item
    /// in its place makes this event.
    public func ended(_ end: End) { report(BAANDER_ITEM_ENDED, Double(end.rawValue)) }
    /// Some times a second while the item plays.
    public func position(_ seconds: Double) { report(BAANDER_ITEM_POSITION, seconds) }
    /// The media's own duration. It can change while the media arrives.
    public func duration(_ seconds: Double) { report(BAANDER_ITEM_DURATION, seconds) }
    /// The system or a key of the device paused the item or let it go on. The core's command makes no event.
    public func paused(_ paused: Bool) { report(BAANDER_ITEM_PAUSED, paused ? 1 : 0) }
    /// Whether the item waits for data.
    public func waiting(_ waiting: Bool) { report(BAANDER_ITEM_WAITING, waiting ? 1 : 0) }
    /// The item is in memory up to here; 0 when that is unknown.
    public func buffered(_ seconds: Double) { report(BAANDER_ITEM_BUFFERED, seconds) }
    /// Bytes of the item arrive. A player that can tell says so, at most once a second, while the item opens or waits.
    /// Without it an item that brings no sound for ten seconds counts as interrupted, and is opened again.
    public func loading() { report(BAANDER_ITEM_LOADING) }
    /// The item needs the bytes of its buffer, once for each buffer.
    public func needsBuffer() {
        if let buffer { core?.report(BAANDER_BUFFER_WANTED, buffer) }
    }

    private func report(_ event: Int, _ value: Double = 0) {
        core?.report(event, item, value)
    }
}

/// What a player plays, in FFmpeg's names. The server picks a version of the media by it.
public struct PlayableMedia: Sendable, Encodable {
    public var containers: [String]
    public var videoCodecs: [String]
    public var audioCodecs: [String]
    /// What the sound output decodes itself.
    public var passthroughAudioCodecs: [String]
    public var transports: [String]
    public var pixelFormats: [String]
    public var maxWidth: Int?
    public var maxHeight: Int?
    public var maxAudioChannels: Int?
    public var maxBitDepth: Int
    public var supportsHdr: Bool

    public init(
        containers: [String], videoCodecs: [String] = [], audioCodecs: [String], passthroughAudioCodecs: [String] = [],
        transports: [String], pixelFormats: [String] = [], maxWidth: Int? = nil, maxHeight: Int? = nil,
        maxAudioChannels: Int? = nil, maxBitDepth: Int = 8, supportsHdr: Bool = false
    ) {
        self.containers = containers
        self.videoCodecs = videoCodecs
        self.audioCodecs = audioCodecs
        self.passthroughAudioCodecs = passthroughAudioCodecs
        self.transports = transports
        self.pixelFormats = pixelFormats
        self.maxWidth = maxWidth
        self.maxHeight = maxHeight
        self.maxAudioChannels = maxAudioChannels
        self.maxBitDepth = maxBitDepth
        self.supportsHdr = supportsHdr
    }
}

/// The functions that every player has. The abilities are none.
nonisolated func playerCallbacks() -> baander_player {
    var player = baander_player()
    player.size = MemoryLayout<baander_player>.size
    player.open = { context, item, paused, output in
        guard let item = item?.pointee else { return Int32(BAANDER_FAILED) }
        let opened = PlayerItem(
            id: item.id,
            source: item.buffer != 0 ? .buffer(item.buffer) : .address(String(item.url)),
            start: item.start,
            level: item.level,
            frameRate: item.frame_rate > 0 ? item.frame_rate : nil,
            loops: item.loops != 0,
            staysAtEnd: item.stays_at_end != 0,
            isVideo: item.video != 0
        )
        let buffer = item.buffer != 0 ? item.buffer : nil
        return answer(output) { () throws(ServiceError) in
            try on(context) { core throws(ServiceError) in
                try core.player?.open(opened, paused: paused != 0, events: PlayerEvents(core: core, item: opened.id, buffer: buffer))
            }
            return Data()
        }
    }
    player.close = { context, item in on(context) { $0.player?.close(item) } }
    player.set_paused = { context, item, paused in on(context) { $0.player?.setPaused(paused != 0, item) } }
    player.seek = { context, item, seconds in on(context) { $0.player?.seek(item, to: seconds) } }
    player.position = { context, item in on(context) { $0.player?.position(of: item) ?? 0 } }
    player.set_level = { context, item, level in on(context) { $0.player?.setLevel(level, of: item) } }
    player.set_volume = { context, volume in on(context) { $0.player?.setVolume(volume) } }
    player.set_muted = { context, muted in on(context) { $0.player?.setMuted(muted != 0) } }
    player.set_speed = { context, speed in on(context) { $0.player?.setSpeed(speed) } }
    player.end_buffer = { context, buffer, whole in on(context) { $0.player?.end(buffer, whole: whole != 0) } }
    player.drop_buffer = { context, buffer in on(context) { $0.player?.drop(buffer) } }
    return player
}
