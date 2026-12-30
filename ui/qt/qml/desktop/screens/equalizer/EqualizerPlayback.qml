import QtQuick

/**
 * Read/write playback projection of the shared AppController for the equalizer screen,
 * visualizer and fullscreen lyrics overlay. The desktop screens module cannot import the
 * shell module, so this carries the subset those surfaces need without depending on it.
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

    readonly property var session: root.controller && root.controller.playbackSession ? root.controller.playbackSession : null
    /** The members of the client core's PlayingItem, which every part of the app shows. */
    readonly property var item: root.controller && root.controller.nowPlaying ? root.controller.nowPlaying : ({})
    /** A radio station, which this device plays itself and which has no lyrics. */
    readonly property bool radio: root.item.kind === "station"
    /** A book or an episode, which has no lyrics. */
    readonly property bool spoken: root.item.kind === "spoken"
    /** Another device plays: the state is that device's, and the engine hands it the controls. */
    readonly property bool remote: root.item.remote === true

    readonly property var queueTrack: playbackQueue && playbackQueue.currentTrack ? playbackQueue.currentTrack : ({})
    readonly property var track: {
        if (root.musicEngine && root.musicEngine.currentTrack
                && root.musicEngine.currentTrack.title !== undefined
                && root.musicEngine.currentTrack.title !== null
                && String(root.musicEngine.currentTrack.title).length > 0) {
            return root.musicEngine.currentTrack;
        }
        return root.queueTrack;
    }
    readonly property string trackId: {
        if (root.spoken) return "";
        const item = root.track;
        if (!item) return "";
        if (item.publicId) return String(item.publicId);
        if (item.songId) return String(item.songId);
        return "";
    }
    readonly property string title: root.item.title || ""
    readonly property string artist: root.item.subtitle || ""
    readonly property string album: root.item.album || ""
    readonly property string artworkSource: root.item.artworkUrl || ""
    readonly property int queueCount: playbackQueue && playbackQueue.queue ? playbackQueue.queue.length : 0
    readonly property bool hasTrack: root.title.length > 0 || root.queueCount > 0
    readonly property bool playing: root.item.playing === true
    readonly property string state: root.musicEngine && root.musicEngine.state !== undefined ? String(root.musicEngine.state) : "idle"
    readonly property real position: {
        if (root.spoken) return Math.max(0, Number(root.controller.playingPosition) || 0);
        if (root.remote) return Math.max(0, Number(root.session.position) || 0);
        if (root.musicEngine && root.musicEngine.position !== undefined && isFinite(Number(root.musicEngine.position))) {
            return Math.max(0, Number(root.musicEngine.position));
        }
        return 0;
    }
    readonly property real duration: root.item.duration || 0
    readonly property real volume: {
        if (root.remote) return root.session.volume >= 0 ? root.session.volume : 1;
        if (root.musicEngine && typeof root.musicEngine.volume === "number" && isFinite(root.musicEngine.volume)) {
            return Math.max(0, Math.min(1, root.musicEngine.volume));
        }
        return root.fallbackVolume;
    }
    readonly property bool engineMutes: !root.remote && root.musicEngine !== null && typeof root.musicEngine.toggleMute === "function"
    readonly property bool muted: root.volume <= 0.0001
        || (root.engineMutes && root.musicEngine && root.musicEngine.muted === true)
    readonly property string outputMode: root.musicEngine && root.musicEngine.outputMode !== undefined ? String(root.musicEngine.outputMode) : ""
    readonly property bool bitPerfect: root.musicEngine ? root.musicEngine.bitPerfect === true : false
    readonly property var soundStages: root.musicEngine && root.musicEngine.soundStages !== undefined ? root.musicEngine.soundStages : []
    readonly property real normalizationGainDb: root.musicEngine && root.musicEngine.normalizationGainDb !== undefined
        ? Number(root.musicEngine.normalizationGainDb) : 0
    readonly property var unavailableSettings: root.musicEngine && root.musicEngine.unavailableSettings !== undefined
        ? root.musicEngine.unavailableSettings : []
    readonly property bool crossfadeActive: root.musicEngine ? root.musicEngine.crossfadeActive === true : false
    readonly property real crossfadeProgress: root.musicEngine && root.musicEngine.crossfadeProgress !== undefined
        ? Number(root.musicEngine.crossfadeProgress) : 0
    readonly property int currentIndex: root.musicEngine && typeof root.musicEngine.currentIndex === "number"
        ? root.musicEngine.currentIndex : 0

    readonly property string lyricsState: root.lyricsModel && root.lyricsModel.state !== undefined
        ? String(root.lyricsModel.state) : (root.lyricsModel ? "ready" : "idle")
    readonly property string lyricsError: root.lyricsModel && root.lyricsModel.errorMessage
        ? String(root.lyricsModel.errorMessage) : ""
    readonly property string plainLyrics: root.lyricsModel && root.lyricsModel.plainLyrics !== undefined
        ? String(root.lyricsModel.plainLyrics) : ""
    readonly property var lyricLines: {
        if (root.lyricsModel && root.lyricsModel.lines && root.lyricsModel.lines.length > 0) return root.lyricsModel.lines;
        return [];
    }
    readonly property bool instrumental: root.lyricsModel ? root.lyricsModel.instrumental === true : false
    readonly property bool hasLyrics: root.lyricLines.length > 0 || root.plainLyrics.trim().length > 0
    readonly property int activeLyricIndex: {
        if (!root.lyricsModel) return -1;
        if (root.lyricLines.length === 0) return -1;
        if (typeof root.lyricsModel.currentLine === "number" && root.lyricsModel.currentLine >= 0) return root.lyricsModel.currentLine;
        if (typeof root.lyricsModel.lineIndexForPosition === "function") {
            const value = root.lyricsModel.lineIndexForPosition(root.position);
            if (typeof value === "number") return value;
        }
        return -1;
    }

    onPositionChanged: if (root.remote) root.syncLyricsPosition()
    onTrackIdChanged: Qt.callLater(root.syncLyrics)
    Component.onCompleted: {
        root.syncLyrics();
        root.syncLyricsPosition();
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

    function formatTime(seconds) {
        if (typeof seconds !== "number" || !isFinite(seconds) || seconds < 0) return "0:00";
        const total = Math.max(0, Math.floor(seconds));
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const pad = function(value) { return value < 10 ? "0" + value : String(value); };
        if (hours > 0) return hours + ":" + pad(minutes) + ":" + pad(secs);
        return minutes + ":" + pad(secs);
    }

    function lyricLineText(line) {
        if (line === null || line === undefined) return "";
        if (typeof line === "string") return line;
        if (line.content !== undefined) return String(line.content);
        if (line.text !== undefined) return String(line.text);
        if (line.line !== undefined) return String(line.line);
        return String(line);
    }

    function lyricLineTimestamp(line) {
        if (!line || typeof line !== "object") return -1;
        if (typeof line.timestamp === "number" && isFinite(line.timestamp)) return line.timestamp;
        if (typeof line.time === "number" && isFinite(line.time)) return line.time;
        return -1;
    }

    function togglePlayPause() {
        if (!root.hasTrack) return;
        if (root.spoken) return root.controller.togglePlaying();
        if (root.musicEngine && typeof root.musicEngine.togglePause === "function") {
            root.musicEngine.togglePause();
            return;
        }
        if (root.playbackQueue && typeof root.playbackQueue.togglePlaying === "function") {
            root.playbackQueue.togglePlaying();
        }
    }

    function playPrevious() {
        if (root.spoken) return root.controller.playPrevious();
        if (root.musicEngine && typeof root.musicEngine.previous === "function") root.musicEngine.previous();
        else if (root.playbackQueue && typeof root.playbackQueue.previous === "function") root.playbackQueue.previous();
    }

    function playNext() {
        if (root.spoken) return root.controller.playNext();
        if (root.musicEngine && typeof root.musicEngine.next === "function") root.musicEngine.next();
        else if (root.playbackQueue && typeof root.playbackQueue.next === "function") root.playbackQueue.next();
    }

    function seekTo(seconds) {
        const target = Math.max(0, Math.min(root.duration > 0 ? root.duration : Number.MAX_VALUE, Number(seconds)));
        if (!isFinite(target)) return;
        if (root.spoken) return root.controller.seekPlaying(target);
        if (root.musicEngine && typeof root.musicEngine.seek === "function") root.musicEngine.seek(target);
        else if (root.playbackQueue && typeof root.playbackQueue.seek === "function") root.playbackQueue.seek(target);
    }

    function setVolume(value) {
        const level = Math.max(0, Math.min(1, Number(value)));
        if (isFinite(level)) root.fallbackVolume = level;
        if (root.musicEngine && typeof root.musicEngine.setVolume === "function") root.musicEngine.setVolume(level);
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

    function syncLyrics() {
        if (!root.lyricsModel || typeof root.lyricsModel.load !== "function") return;
        const id = root.trackId;
        if (id.length === 0 || root.radio) return;
        const loadedId = root.lyricsModel.songId !== undefined ? String(root.lyricsModel.songId) : "";
        const state = root.lyricsModel.state !== undefined ? String(root.lyricsModel.state) : "";
        if (loadedId !== id || state === "idle") root.lyricsModel.load(id);
        root.syncLyricsPosition();
    }

    function syncLyricsPosition() {
        if (!root.lyricsModel || typeof root.lyricsModel.setPosition !== "function") return;
        root.lyricsModel.setPosition(root.position);
    }

    function reloadLyrics() {
        if (!root.lyricsModel) return;
        if (typeof root.lyricsModel.reload === "function") root.lyricsModel.reload();
        else if (typeof root.lyricsModel.load === "function" && root.trackId.length > 0) root.lyricsModel.load(root.trackId);
    }
}
