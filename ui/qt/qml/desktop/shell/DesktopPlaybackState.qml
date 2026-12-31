import QtQuick
import Baander.Desktop.Components

/**
 * What the player bar and its panels show and control. `controller.nowPlaying` says what plays and where; its
 * volume, its place in the queue and its sound are those of the player it names. The controls call this
 * device's players, which hand them to the other device or to the party that plays here.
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
    /** The members of the client core's PlayingItem, which every part of the app shows. */
    readonly property var item: controller && controller.nowPlaying ? controller.nowPlaying : ({})
    readonly property bool remote: root.item.remote === true
    /** Another device plays a video, which has no previous or next track. */
    readonly property bool remoteVideo: root.remote && root.item.kind === "video"
    readonly property bool videoActive: !root.remote && root.item.kind === "video"
    /** A book or an episode, here or on another device. The queue of songs waits behind it. */
    readonly property bool spoken: root.item.kind === "spoken"
    /** The name of the chapter that plays, empty without chapters, and its place in the item, which is then the whole of it. */
    readonly property string chapter: root.item.chapter || ""
    readonly property int chapterIndex: root.item.chapterIndex || 0
    readonly property real chapterStart: root.item.chapterStart || 0
    readonly property real chapterLength: root.item.chapterLength || 0
    /** The server copies or converts the file before it can play. */
    readonly property bool preparing: root.item.preparing === true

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
    readonly property bool radio: root.item.kind === "station"
    /** The station with its logo, country and genres, which `track` leaves out. */
    readonly property var station: root.radio && DesktopRadio.stationId === root.track.stationId ? DesktopRadio.station : null
    readonly property string trackId: {
        if (root.spoken) return "";
        const item = root.track;
        return item && item.publicId ? String(item.publicId) : (item && item.songId ? String(item.songId) : "")
    }
    readonly property string title: root.item.title || ""
    readonly property string artist: root.item.subtitle || ""
    readonly property string album: root.videoActive ? root.describeVideoState() : root.spoken ? root.chapter : (root.item.album || "")
    readonly property string artworkSource: root.item.artworkUrl || ""
    /** What stands in for a missing cover. While nothing plays, none is missing. */
    readonly property string artworkIcon: root.title.length === 0 ? "" : root.radio ? "radio" : root.spoken ? (root.item.episode === true ? "podcasts" : "audiobook") : (root.videoActive || root.remoteVideo ? "movies" : "music")
    readonly property string sourceTitle: !root.radio && !root.spoken && playbackQueue && playbackQueue.sourceTitle ? String(playbackQueue.sourceTitle) : ""
    readonly property var queueTracks: playbackQueue && playbackQueue.queue ? playbackQueue.queue : []
    readonly property int queueCount: queueTracks ? queueTracks.length : 0
    readonly property bool canUndoClearQueue: controller !== null && controller.canUndoClearQueue === true
    /** The song of the queue that plays or is next to play; -1 while something beside the queue plays, behind which it waits. */
    readonly property int currentIndex: {
        if (root.videoActive || root.remoteVideo || root.radio || root.spoken) return -1;
        if (musicEngine && typeof musicEngine.currentIndex === "number" && musicEngine.currentIndex >= 0) return musicEngine.currentIndex;
        if (playbackQueue && typeof playbackQueue.currentIndex === "number") return playbackQueue.currentIndex;
        return 0;
    }
    readonly property bool hasTrack: root.title.length > 0 || root.queueCount > 0
    readonly property bool playing: root.item.playing === true
    readonly property real position: {
        if (root.spoken) return Math.max(0, Number(root.controller.playingPosition) || 0);
        if (root.remote) return Math.max(0, Number(root.session.position) || 0);
        if (root.videoActive) return videoEngine && isFinite(Number(videoEngine.position)) ? Math.max(0, Number(videoEngine.position)) : 0;
        if (musicEngine && musicEngine.position !== undefined && isFinite(Number(musicEngine.position))) return Math.max(0, Number(musicEngine.position));
        return 0;
    }
    readonly property real duration: root.item.duration || 0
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
        if (root.spoken) return root.controller.togglePlaying();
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
        if (root.spoken) return root.controller.playPrevious();
        if (musicEngine && typeof musicEngine.previous === "function") musicEngine.previous();
        else if (playbackQueue && typeof playbackQueue.previous === "function") playbackQueue.previous();
    }

    function playNext() {
        if (root.videoActive) return;
        if (root.spoken) return root.controller.playNext();
        if (musicEngine && typeof musicEngine.next === "function") musicEngine.next();
        else if (playbackQueue && typeof playbackQueue.next === "function") playbackQueue.next();
    }

    function seekTo(seconds) {
        const target = Math.max(0, Math.min(root.duration > 0 ? root.duration : Number.MAX_SAFE_INTEGER, Number(seconds)));
        if (root.spoken) return root.controller.seekPlaying(target);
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
        if (root.controller) root.controller.clearQueue();
    }

    function undoClearQueue() {
        return root.controller ? root.controller.undoClearQueue() : false;
    }

    function syncLyrics() {
        if (!root.musicEngine && !root.playbackQueue) return;
        if (!lyricsModel || typeof lyricsModel.load !== "function") return;
        if (root.radio || root.spoken) {
            if (typeof lyricsModel.clear === "function") lyricsModel.clear();
            return;
        }
        const id = root.trackId;
        if (id.length === 0) return;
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
