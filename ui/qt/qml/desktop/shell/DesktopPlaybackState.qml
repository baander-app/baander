import QtQuick
import Baander.Desktop.Components

/**
 * Read/write projection of the shared AppController playback objects (PlaybackQueue,
 * MusicEngine, VideoPlaybackEngine and LyricsModel) for the desktop shell panels and bar.
 *
 * While another device plays the account's session, the state comes from `playbackSession`. The
 * controls still call the music engine, which hands them to that device; the queue is its queue.
 * A party that plays on this device comes first: its song or video is in the engines, and they hand
 * the controls to the party.
 */
QtObject {
    id: root
    property var controller: null
    property real fallbackVolume: 1.0
    property real previousVolume: 1.0

    readonly property var playbackQueue: controller && controller.playbackQueue !== undefined ? controller.playbackQueue : null
    readonly property var musicEngine: controller && controller.musicEngine !== undefined ? controller.musicEngine : null
    readonly property var videoEngine: controller && controller.videoEngine !== undefined ? controller.videoEngine : null
    readonly property var lyricsModel: controller && controller.lyricsModel !== undefined ? controller.lyricsModel : null

    readonly property var session: controller && controller.playbackSession ? controller.playbackSession : null
    readonly property var party: controller && controller.party ? controller.party : null
    readonly property bool remote: root.session !== null && root.session.remote === true
        && !(root.party !== null && root.party.playsHere === true)
        // A radio stream always plays here, and the engine keeps its controls.
        && !(root.musicEngine !== null && root.musicEngine.radioActive === true)
    /** Another device plays a video, which has no previous or next track. */
    readonly property bool remoteVideo: root.remote && root.session.remoteKind === "video"

    readonly property bool videoActive: {
        if (root.remote) return false;
        if (!controller || controller.playerOpen !== true || !videoEngine) return false;
        if (videoEngine.title !== undefined && String(videoEngine.title).length > 0) return true;
        return videoEngine.state === "playing" || videoEngine.state === "paused"
            || videoEngine.state === "loading" || videoEngine.state === "negotiating";
    }

    readonly property var queueTrack: playbackQueue && playbackQueue.currentTrack ? playbackQueue.currentTrack : ({})
    readonly property var track: {
        if (musicEngine && musicEngine.currentTrack
                && musicEngine.currentTrack.title !== undefined
                && musicEngine.currentTrack.title !== null
                && String(musicEngine.currentTrack.title).length > 0) {
            return musicEngine.currentTrack;
        }
        return queueTrack;
    }
    /** `track` is a radio station, which has no position, neighbours or lyrics. */
    readonly property bool radio: !root.videoActive && root.track.isRadio === true
    /** The station with its logo, country and genres, which `track` leaves out. */
    readonly property var station: root.radio && DesktopRadio.stationId === root.track.stationId ? DesktopRadio.station : null
    readonly property string trackId: {
        const item = root.track;
        return item && item.publicId ? String(item.publicId) : (item && item.songId ? String(item.songId) : "")
    }
    readonly property string title: {
        if (root.remoteVideo) return String(root.session.videoTitle);
        if (root.videoActive) return String(videoEngine.title !== undefined ? videoEngine.title : "");
        const item = root.track;
        if (item && item.title !== undefined && item.title !== null && String(item.title).length > 0) return String(item.title);
        if (root.playbackQueue && root.playbackQueue.currentTitle) return String(root.playbackQueue.currentTitle);
        return "";
    }
    readonly property string artist: {
        if (root.remoteVideo) return "Video";
        if (root.videoActive) return "Video";
        if (root.station) return String(root.station.placeText || "");
        const item = root.track;
        if (item && item.artistName) return String(item.artistName);
        if (item && item.artist) return String(item.artist);
        if (item && item.subtitle) return String(item.subtitle);
        if (root.playbackQueue && root.playbackQueue.currentSubtitle) return String(root.playbackQueue.currentSubtitle);
        return "";
    }
    readonly property string album: {
        if (root.remoteVideo) return "";
        if (root.videoActive) return root.describeVideoState();
        const item = root.track;
        if (item && item.albumName) return String(item.albumName);
        if (item && item.album) return String(item.album);
        return "";
    }
    readonly property string artworkSource: {
        if (root.remoteVideo) return "";
        if (root.videoActive) {
            if (videoEngine && videoEngine.posterUrl) return String(videoEngine.posterUrl);
        }
        const item = root.track;
        if (!item) return "";
        if (item.artworkUrl) return String(item.artworkUrl);
        if (item.artworkSource) return String(item.artworkSource);
        if (item.coverUrl) return String(item.coverUrl);
        if (item.albumCoverUrl) return String(item.albumCoverUrl);
        if (item.coverImage && item.coverImage.url) return String(item.coverImage.url);
        if (item.posterUrl) return String(item.posterUrl);
        if (root.station && root.station.logo) return String(root.station.logo);
        return "";
    }
    readonly property string artworkIcon: root.radio ? "radio" : (root.videoActive || root.remoteVideo ? "movies" : "music")
    readonly property string sourceTitle: !root.radio && playbackQueue && playbackQueue.sourceTitle ? String(playbackQueue.sourceTitle) : ""
    readonly property var queueTracks: playbackQueue && playbackQueue.queue ? playbackQueue.queue : []
    readonly property int queueCount: queueTracks ? queueTracks.length : 0
    readonly property int currentIndex: {
        if (root.videoActive) return -1;
        if (musicEngine && typeof musicEngine.currentIndex === "number" && musicEngine.currentIndex >= 0) return musicEngine.currentIndex;
        if (playbackQueue && typeof playbackQueue.currentIndex === "number") return playbackQueue.currentIndex;
        return 0;
    }
    readonly property bool hasTrack: root.title.length > 0 || root.queueCount > 0
    readonly property bool playing: {
        if (!root.hasTrack) return false;
        if (root.remote) return root.session.playing === true;
        if (root.videoActive) {
            if (videoEngine && typeof videoEngine.paused === "boolean") return !videoEngine.paused;
            return videoEngine && (videoEngine.state === "playing" || videoEngine.state === "negotiating" || videoEngine.state === "loading");
        }
        if (musicEngine && musicEngine.state !== undefined) return musicEngine.state === "playing" || musicEngine.state === "loading";
        return playbackQueue ? playbackQueue.playing === true : false;
    }
    readonly property real position: {
        if (root.remote) return Math.max(0, Number(root.session.position) || 0);
        if (root.videoActive) return videoEngine && isFinite(Number(videoEngine.position)) ? Math.max(0, Number(videoEngine.position)) : 0;
        if (musicEngine && musicEngine.position !== undefined && isFinite(Number(musicEngine.position))) return Math.max(0, Number(musicEngine.position));
        return 0;
    }
    readonly property real duration: {
        if (root.remote) return Math.max(0, Number(root.session.duration) || 0);
        if (root.videoActive) return videoEngine && isFinite(Number(videoEngine.duration)) ? Math.max(0, Number(videoEngine.duration)) : 0;
        if (musicEngine && isFinite(Number(musicEngine.duration)) && Number(musicEngine.duration) > 0) return Number(musicEngine.duration);
        const item = root.track;
        if (item && isFinite(Number(item.length)) && Number(item.length) > 0) return Number(item.length);
        if (item && isFinite(Number(item.duration)) && Number(item.duration) > 0) return Number(item.duration);
        return 0;
    }
    readonly property real volume: {
        if (root.remote) return root.session.volume >= 0 ? root.session.volume : 1;
        const engine = root.videoActive ? root.videoEngine : root.musicEngine;
        if (engine && typeof engine.volume === "number" && isFinite(engine.volume)) return Math.max(0, Math.min(1, engine.volume));
        return root.fallbackVolume;
    }
    readonly property bool engineMutes: !root.remote && !root.videoActive && root.musicEngine !== null
        && typeof root.musicEngine.toggleMute === "function"
    readonly property bool muted: root.volume <= 0.0001
        || (root.engineMutes && root.musicEngine && root.musicEngine.muted === true)
    readonly property bool shuffle: root.musicEngine !== null && root.musicEngine.shuffle === true
    /** `off`, `all` or `one`. */
    readonly property string repeat: root.musicEngine && root.musicEngine.repeat ? String(root.musicEngine.repeat) : "off"
    /** An interrupted track is being connected again. */
    readonly property bool recovering: !root.remote && !root.videoActive && root.musicEngine !== null && root.musicEngine.recovering === true
    readonly property string errorText: !root.remote && !root.videoActive && root.musicEngine && root.musicEngine.state === "error"
        ? String(root.musicEngine.errorMessage || "The track could not be played.") : ""
    readonly property string outputMode: musicEngine && musicEngine.outputMode !== undefined ? String(musicEngine.outputMode) : ""
    readonly property string outputModeText: root.outputMode === "bit-perfect" ? "Bit-perfect"
        : (root.outputMode === "processed" ? "Processed" : "")
    onPositionChanged: if (root.remote) root.syncLyricsPosition()
    onTrackIdChanged: {
        Qt.callLater(root.syncLyrics)
    }
    Component.onCompleted: {
        root.syncLyrics()
        root.syncLyricsPosition()
    }

    readonly property string lyricsState: lyricsModel && lyricsModel.state !== undefined ? String(lyricsModel.state) : (lyricsModel ? "ready" : "idle")
    readonly property string lyricsError: lyricsModel && lyricsModel.errorMessage ? String(lyricsModel.errorMessage) : ""
    readonly property string plainLyrics: lyricsModel && lyricsModel.plainLyrics !== undefined ? String(lyricsModel.plainLyrics) : ""
    readonly property string syncedLyrics: lyricsModel && lyricsModel.syncedLyrics !== undefined ? String(lyricsModel.syncedLyrics) : ""
    readonly property var lyricLines: {
        if (lyricsModel && lyricsModel.lines && lyricsModel.lines.length > 0) return lyricsModel.lines;
        return [];
    }
    readonly property bool instrumental: lyricsModel && lyricsModel.instrumental === true
    readonly property bool hasLyrics: lyricLines.length > 0 || plainLyrics.trim().length > 0
    readonly property int activeLyricIndex: {
        if (!lyricsModel) return -1;
        if (lyricLines.length === 0) return -1;
        if (typeof lyricsModel.currentLine === "number" && lyricsModel.currentLine >= 0) return lyricsModel.currentLine;
        if (typeof lyricsModel.lineIndexForPosition === "function") {
            const fromModel = lyricsModel.lineIndexForPosition(root.position);
            if (typeof fromModel === "number") return fromModel;
        }
        return -1;
    }

    property QtObject controllerConnection: Connections {
        target: root.controller
        enabled: root.controller !== null
        ignoreUnknownSignals: true
        function onPlayerOpenChanged() { root.syncLyrics() }
    }
    property QtObject queueConnection: Connections {
        target: root.playbackQueue
        enabled: root.playbackQueue !== null
        ignoreUnknownSignals: true
        function onCurrentIndexChanged() { Qt.callLater(root.syncLyrics) }
        function onQueueChanged() { Qt.callLater(root.syncLyrics) }
    }
    property QtObject engineConnection: Connections {
        target: root.musicEngine
        enabled: root.musicEngine !== null
        ignoreUnknownSignals: true
        function onPositionChanged() { root.syncLyricsPosition() }
        function onStateChanged() { root.syncLyrics() }
    }
    property QtObject videoConnection: Connections {
        target: root.videoEngine
        enabled: root.videoEngine !== null
        ignoreUnknownSignals: true
        function onPositionChanged() {
            if (root.lyricsModel && typeof root.lyricsModel.setPosition === "function") root.lyricsModel.setPosition(root.position)
        }
    }

    function describeVideoState() {
        if (!root.videoEngine) return "";
        const state = root.videoEngine.state !== undefined ? String(root.videoEngine.state) : "";
        if (state === "playing") return "Playing";
        if (state === "paused") return "Paused";
        if (state === "loading" || state === "negotiating") return "Loading";
        return state;
    }

    function formatTime(seconds) {
        if (typeof seconds !== "number" || !isFinite(seconds) || seconds < 0) return "0:00";
        const total = Math.round(seconds);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const pad = value => value < 10 ? "0" + value : String(value);
        if (hours > 0) return hours + ":" + pad(minutes) + ":" + pad(secs);
        return minutes + ":" + pad(secs);
    }

    function lyricLineText(line) {
        if (line === null || line === undefined) return "";
        if (typeof line === "string") return line;
        if (line.content !== undefined && line.content !== null) return String(line.content);
        if (line.text !== undefined) return String(line.text);
        if (line.line !== undefined) return String(line.line);
        return String(line);
    }

    /** Where a synced line starts, in seconds, or -1 for a line without a time. */
    function lyricLineTimestamp(line) {
        return line && typeof line.timestamp === "number" ? line.timestamp : -1;
    }

    function togglePlayPause() {
        if (!root.hasTrack) return;
        if (root.videoActive) {
            if (videoEngine && typeof videoEngine.togglePause === "function") videoEngine.togglePause();
            return;
        }
        if (root.station && DesktopRadio.state === "failed") {
            DesktopRadio.play(root.station);
            return;
        }
        if (musicEngine && typeof musicEngine.togglePause === "function") {
            musicEngine.togglePause();
            return;
        }
        if (playbackQueue && typeof playbackQueue.togglePlaying === "function") playbackQueue.togglePlaying();
    }

    function playPrevious() {
        if (root.videoActive) return;
        if (musicEngine && typeof musicEngine.previous === "function") musicEngine.previous();
        else if (playbackQueue && typeof playbackQueue.previous === "function") playbackQueue.previous();
    }

    function playNext() {
        if (root.videoActive) return;
        if (musicEngine && typeof musicEngine.next === "function") musicEngine.next();
        else if (playbackQueue && typeof playbackQueue.next === "function") playbackQueue.next();
    }

    function seekTo(seconds) {
        const target = Math.max(0, Math.min(root.duration > 0 ? root.duration : Number.MAX_SAFE_INTEGER, Number(seconds)));
        if (root.videoActive) {
            if (videoEngine && typeof videoEngine.seek === "function") videoEngine.seek(target);
            return;
        }
        if (musicEngine && typeof musicEngine.seek === "function") musicEngine.seek(target);
        else if (playbackQueue && typeof playbackQueue.seek === "function") playbackQueue.seek(target);
    }

    function setVolume(value) {
        const level = Math.max(0, Math.min(1, Number(value)));
        if (isFinite(level)) root.fallbackVolume = level;
        const engine = root.videoActive ? videoEngine : (musicEngine && typeof musicEngine.setVolume === "function" ? musicEngine : videoEngine);
        if (engine && typeof engine.setVolume === "function") engine.setVolume(level);
    }

    function toggleShuffle() {
        if (root.musicEngine && typeof root.musicEngine.toggleShuffle === "function") root.musicEngine.toggleShuffle();
    }

    function toggleRepeat() {
        if (root.musicEngine && typeof root.musicEngine.toggleRepeat === "function") root.musicEngine.toggleRepeat();
    }

    function toggleMute() {
        // At volume 0 there is nothing to mute, so the button brings the last volume back.
        if (root.engineMutes && (root.volume > 0.0001 || root.musicEngine.muted === true)) root.musicEngine.toggleMute();
        else if (root.muted) root.setVolume(root.previousVolume > 0 ? root.previousVolume : 1.0);
        else {
            root.previousVolume = root.volume > 0 ? root.volume : 1.0;
            root.setVolume(0);
        }
    }

    function playQueueIndex(index) {
        if (musicEngine && typeof musicEngine.playAt === "function") musicEngine.playAt(index);
        else if (playbackQueue && typeof playbackQueue.playAt === "function") playbackQueue.playAt(index);
    }

    function removeFromQueue(index) {
        if (root.musicEngine) root.musicEngine.removeFromQueue(index);
    }

    function moveInQueue(from, to) {
        if (root.musicEngine) root.musicEngine.moveInQueue(from, to);
    }

    function clearQueue() {
        if (root.musicEngine) root.musicEngine.clearQueue();
    }

    function syncLyrics() {
        if (!root.musicEngine && !root.playbackQueue) return;
        if (!lyricsModel || typeof lyricsModel.load !== "function") return;
        const id = root.trackId;
        if (id.length === 0) return;
        if (root.radio) {
            if (typeof lyricsModel.clear === "function") lyricsModel.clear();
            return;
        }
        const loadedId = lyricsModel.songId !== undefined ? String(lyricsModel.songId) : "";
        const state = lyricsModel.state !== undefined ? String(lyricsModel.state) : "";
        if (loadedId !== id || state === "idle") lyricsModel.load(id);
    }

    function syncLyricsPosition() {
        if (!lyricsModel || typeof lyricsModel.setPosition !== "function") return;
        lyricsModel.setPosition(root.position);
    }

    function reloadLyrics() {
        if (!lyricsModel) return;
        if (typeof lyricsModel.reload === "function") lyricsModel.reload();
        else if (typeof lyricsModel.load === "function" && root.trackId.length > 0 && !root.radio) lyricsModel.load(root.trackId);
    }
}
