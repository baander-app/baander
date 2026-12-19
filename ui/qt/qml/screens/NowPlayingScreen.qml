import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The now-playing screen: artwork, track details, progress, lyrics and a focusable queue.
 * The MusicEngine supplies position, pause state and the bit-perfect/processed output mode;
 * LyricsModel supplies synced LRC lines or plain lyrics. Play/pause keys toggle wherever focus
 * is, OK on a queue entry plays it, and Back leaves the music running.
 */
FocusScope {
    id: root
    objectName: "nowPlayingScreen"

    property var playbackQueue: null
    property var engine: null
    property var lyricsModel: null
    property string artworkUrl: ""

    property int queueFocusIndex: 0
    property string requestedLyricsSongId: ""
    readonly property string defaultLyricsOffsetSeconds: "-0.15"

    readonly property var currentTrack: {
        if (root.engine && root.engine.currentTrack
                && root.engine.currentTrack.title !== undefined
                && root.engine.currentTrack.title !== null
                && String(root.engine.currentTrack.title).length > 0) {
            return root.engine.currentTrack;
        }
        if (root.playbackQueue && root.playbackQueue.currentTrack) return root.playbackQueue.currentTrack;
        return {};
    }
    readonly property string currentSongId: {
        const track = root.currentTrack;
        return track && track.publicId ? String(track.publicId) : "";
    }
    readonly property string title: {
        const track = root.currentTrack;
        if (track && track.title !== undefined && track.title !== null && String(track.title).length > 0) {
            return String(track.title);
        }
        return root.playbackQueue && root.playbackQueue.currentTitle
            ? root.playbackQueue.currentTitle : "Nothing playing";
    }
    readonly property string artist: {
        const track = root.currentTrack;
        if (track && track.artistName) return String(track.artistName);
        if (track && track.artist) return String(track.artist);
        return root.playbackQueue && root.playbackQueue.currentSubtitle
            ? root.playbackQueue.currentSubtitle : "";
    }
    readonly property string album: {
        const track = root.currentTrack;
        if (track && track.albumName) return String(track.albumName);
        if (track && track.album) return String(track.album);
        return "";
    }
    readonly property string sourceTitle: root.playbackQueue && root.playbackQueue.sourceTitle
        ? root.playbackQueue.sourceTitle : ""
    readonly property var queueTracks: root.playbackQueue && root.playbackQueue.queue
        ? root.playbackQueue.queue : []
    readonly property int queueCount: root.queueTracks.length
    readonly property int currentQueueIndex: {
        if (root.engine && typeof root.engine.currentIndex === "number" && root.engine.currentIndex >= 0) {
            return root.engine.currentIndex;
        }
        return root.playbackQueue && typeof root.playbackQueue.currentIndex === "number"
            ? root.playbackQueue.currentIndex : 0;
    }
    readonly property string resolvedArtworkSource: {
        if (root.artworkUrl.length > 0) return root.artworkUrl;
        const track = root.currentTrack;
        if (!track) return "";
        if (track.artworkUrl) return String(track.artworkUrl);
        if (track.artworkSource) return String(track.artworkSource);
        if (track.coverUrl) return String(track.coverUrl);
        if (track.coverImage && track.coverImage.url) return String(track.coverImage.url);
        if (track.albumCoverUrl) return String(track.albumCoverUrl);
        return "";
    }

    readonly property real screenPosition: root.engine && typeof root.engine.position === "number"
        ? root.engine.position : 0
    property real fallbackVolume: 1.0
    property real volumeStep: 0.05
    readonly property real engineVolume: {
        if (root.engine && typeof root.engine.volume === "number" && isFinite(root.engine.volume)) {
            return Math.max(0, Math.min(1, root.engine.volume));
        }
        return root.fallbackVolume;
    }
    readonly property string volumeText: "Volume " + Math.round(root.engineVolume * 100) + "%"
    readonly property real screenDuration: {
        if (root.engine && typeof root.engine.duration === "number" && root.engine.duration > 0) {
            return root.engine.duration;
        }
        const track = root.currentTrack;
        if (track && typeof track.length === "number" && track.length > 0) return track.length;
        return 0;
    }
    readonly property bool playing: {
        if (root.engine) {
            if (typeof root.engine.paused === "boolean") return !root.engine.paused;
            if (root.playbackQueue) return root.playbackQueue.playing === true;
            return false;
        }
        return root.playbackQueue ? root.playbackQueue.playing === true : false;
    }
    readonly property bool paused: !root.playing
    readonly property real progressFraction: {
        if (!isFinite(root.screenPosition) || !isFinite(root.screenDuration) || root.screenDuration <= 0) return 0;
        return Math.max(0, Math.min(1, root.screenPosition / root.screenDuration));
    }
    readonly property string positionText: root.formatTime(root.screenPosition)
    readonly property string durationText: root.formatTime(root.screenDuration)

    readonly property string outputMode: {
        if (!root.engine) return "";
        if (root.engine.outputMode) return String(root.engine.outputMode);
        if (typeof root.engine.bitPerfect === "boolean") {
            return root.engine.bitPerfect ? "bit-perfect" : "processed";
        }
        return "";
    }
    readonly property bool bitPerfect: root.outputMode === "bit-perfect"
    readonly property string outputModeText: root.outputMode === "bit-perfect" ? "Bit-perfect"
        : (root.outputMode === "processed" ? "Processed" : "")

    readonly property string lyricsState: root.lyricsModel && root.lyricsModel.state
        ? root.lyricsModel.state : (root.lyricsModel ? "ready" : "idle")
    readonly property string lyricsErrorMessage: root.lyricsModel && root.lyricsModel.errorMessage
        ? root.lyricsModel.errorMessage : ""
    readonly property var suppliedLyricLines: root.lyricsModel && root.lyricsModel.lines
        ? root.lyricsModel.lines : []
    readonly property string syncedLyricsText: root.lyricsModel && typeof root.lyricsModel.syncedLyrics === "string"
        ? root.lyricsModel.syncedLyrics : ""
    readonly property string plainLyricsText: root.lyricsModel && typeof root.lyricsModel.plainLyrics === "string"
        ? root.lyricsModel.plainLyrics : ""
    readonly property bool instrumental: root.lyricsModel && root.lyricsModel.instrumental === true
    readonly property var resolvedLyricLines: {
        const supplied = root.suppliedLyricLines;
        if (supplied && supplied.length > 0) return supplied;
        if (root.syncedLyricsText.length > 0) return root.parseLrc(root.syncedLyricsText);
        return [];
    }
    readonly property bool hasSyncedLyrics: root.resolvedLyricLines.length > 0
    readonly property bool hasPlainLyrics: !root.hasSyncedLyrics && root.plainLyricsText.trim().length > 0
    readonly property string lyricsStatusText: {
        if (root.lyricsState === "loading") return "Loading lyrics…";
        if (root.lyricsState === "error") return "Lyrics unavailable";
        if (root.instrumental) return "Instrumental";
        return "No lyrics";
    }
    readonly property int activeLyricIndex: {
        const lines = root.resolvedLyricLines;
        if (!lines || lines.length === 0) return -1;
        const position = root.screenPosition;
        if (root.suppliedLyricLines && root.suppliedLyricLines.length > 0
                && root.lyricsModel && typeof root.lyricsModel.lineIndexForPosition === "function") {
            const fromModel = root.lyricsModel.lineIndexForPosition(position);
            if (typeof fromModel === "number") return fromModel;
        }
        let found = -1;
        for (let i = 0; i < lines.length; ++i) {
            const timestamp = root.lineTimestamp(lines[i]);
            if (typeof timestamp !== "number") continue;
            if (timestamp <= position) found = i;
            else break;
        }
        return found;
    }

    property alias backButton: backControl
    property alias titleText: titleLabel
    property alias subtitleText: subtitleLabel
    property alias albumText: albumLabel
    property alias sourceText: sourceLabel
    property alias queueText: queueLabel
    property alias artworkImage: artworkImage
    property alias progressBar: progressBar
    property alias progressFill: progressFill
    property alias positionLabel: positionLabel
    property alias durationLabel: durationLabel
    property alias playPauseButton: playPauseControl
    property alias volumeDownButton: volumeDownControl
    property alias volumeUpButton: volumeUpControl
    property alias volumeTextLabel: volumeLabel
    property alias outputModeIndicator: outputModeIndicatorLabel
    property alias queueRepeater: queueEntryRepeater
    property alias queueFlickable: queueScroll
    property alias lyricsRepeater: lyricRepeater
    property alias lyricsFlickable: lyricsScroll
    property alias plainLyricsView: plainLyricsLabel
    property alias lyricsStatusView: lyricsStatusLabel

    signal backRequested()
    signal playbackToggled()
    signal queueEntryRequested(int index)

    function formatTime(seconds) {
        if (typeof seconds !== "number" || !isFinite(seconds) || seconds < 0) return "—";
        function pad(value) { return value < 10 ? "0" + value : String(value); }
        const total = Math.round(seconds);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        if (hours > 0) return pad(hours) + ":" + pad(minutes) + ":" + pad(secs);
        return pad(minutes) + ":" + pad(secs);
    }

    function isDescendant(item, ancestor) {
        if (!item || !ancestor) return false;
        let node = item;
        while (node) {
            if (node === ancestor) return true;
            node = node.parent;
        }
        return false;
    }

    function lineTimestamp(line) {
        if (!line) return NaN;
        if (typeof line.timestamp === "number") return line.timestamp;
        if (typeof line.time === "number") return line.time;
        if (typeof line.start === "number") return line.start;
        return NaN;
    }

    function lineContent(line) {
        if (line === null || line === undefined) return "";
        if (typeof line === "string") return line;
        if (line.content !== undefined && line.content !== null) return String(line.content);
        if (line.text !== undefined && line.text !== null) return String(line.text);
        return "";
    }

    function parseLrc(text) {
        const lines = [];
        let offset = parseFloat(root.defaultLyricsOffsetSeconds);
        const rawLines = String(text).split(/\r\n|\n|\r/);
        for (let i = 0; i < rawLines.length; ++i) {
            const line = rawLines[i].trim();
            if (line.length === 0) continue;
            const leading = /^((?:\[[^\]]*\])+)(.*)$/.exec(line);
            if (!leading) continue;
            const tagsText = leading[1];
            const content = leading[2].trim();
            const tags = tagsText.match(/\[([^\]]*)\]/g) || [];
            const timestamps = [];
            for (let t = 0; t < tags.length; ++t) {
                const tag = tags[t].slice(1, -1).trim();
                const time = /^(\d+)\s*:\s*(\d+(?:\s*[.:]\s*\d+)?)\s*$/.exec(tag);
                if (time) {
                    const minutes = parseFloat(time[1]);
                    const seconds = parseFloat(time[2].replace(/\s+/g, "").replace(":", "."));
                    if (isFinite(minutes) && isFinite(seconds)) timestamps.push(minutes * 60 + seconds);
                    continue;
                }
                const info = /^\s*offset\s*:(.*)$/i.exec(tag);
                if (info) {
                    const parsed = parseFloat(info[1].trim());
                    if (isFinite(parsed)) offset = parsed / 1000;
                }
            }
            for (let s = 0; s < timestamps.length; ++s) {
                lines.push({ timestamp: Math.max(0, timestamps[s] + offset), content: content });
            }
        }
        lines.sort(function(a, b) { return a.timestamp - b.timestamp; });
        return lines;
    }

    function syncLyrics() {
        const songId = root.currentSongId;
        if (songId.length === 0 || !root.lyricsModel || typeof root.lyricsModel.load !== "function") return;
        if (root.requestedLyricsSongId === songId) return;
        root.requestedLyricsSongId = songId;
        const loadedId = root.lyricsModel.songId !== undefined ? String(root.lyricsModel.songId) : "";
        const modelState = root.lyricsModel.state !== undefined ? String(root.lyricsModel.state) : "";
        if (loadedId === songId && modelState !== "" && modelState !== "idle") return;
        root.lyricsModel.load(songId);
    }

    function syncPosition() {
        if (root.lyricsModel && typeof root.lyricsModel.setPosition === "function") {
            root.lyricsModel.setPosition(root.screenPosition);
        }
    }

    function togglePlayback() {
        if (root.engine && typeof root.engine.togglePause === "function") {
            root.engine.togglePause();
            root.playbackToggled();
            return;
        }
        if (root.playbackQueue && typeof root.playbackQueue.togglePlaying === "function") {
            root.playbackQueue.togglePlaying();
            root.playbackToggled();
            return;
        }
        root.playbackToggled();
    }

    function setPlayback(playing) {
        if (root.playing === playing) return;
        root.togglePlayback();
    }

    function nextTrack() {
        if (root.engine && typeof root.engine.next === "function") root.engine.next();
        else if (root.playbackQueue && typeof root.playbackQueue.next === "function") root.playbackQueue.next();
    }

    function previousTrack() {
        if (root.engine && typeof root.engine.previous === "function") root.engine.previous();
        else if (root.playbackQueue && typeof root.playbackQueue.previous === "function") root.playbackQueue.previous();
    }

    function playQueueEntry(index) {
        if (index < 0 || index >= root.queueCount) return;
        root.queueEntryRequested(index);
        if (root.engine && typeof root.engine.playAt === "function") {
            root.engine.playAt(index);
            return;
        }
        if (root.playbackQueue && typeof root.playbackQueue.playAt === "function") {
            root.playbackQueue.playAt(index);
        }
    }

    function setVolume(value) {
        if (typeof value !== "number" || !isFinite(value)) return;
        const clamped = Math.max(0, Math.min(1, value));
        if (root.engine) {
            if (typeof root.engine.setVolume === "function") {
                root.engine.setVolume(clamped);
                return;
            }
            if (typeof root.engine.volume === "number") {
                root.engine.volume = clamped;
                return;
            }
        }
        root.fallbackVolume = clamped;
    }

    function adjustVolume(delta) {
        root.setVolume(root.engineVolume + delta);
    }

    function focusVolumeDown() {
        if (volumeDownControl.visible) volumeDownControl.forceActiveFocus();
        else root.focusPlayPause();
    }

    function focusVolumeUp() {
        if (volumeUpControl.visible) volumeUpControl.forceActiveFocus();
        else root.focusPlayPause();
    }

    function focusQueue(index) {
        if (queueEntryRepeater.count === 0) {
            root.focusPlayPause();
            return;
        }
        const clamped = Math.max(0, Math.min(queueEntryRepeater.count - 1, index));
        root.queueFocusIndex = clamped;
        const item = queueEntryRepeater.itemAt(clamped);
        if (!item) return;
        item.forceActiveFocus();
        root.ensureQueueVisible(clamped);
    }

    function ensureQueueVisible(index) {
        const item = queueEntryRepeater.itemAt(index);
        if (!item) return;
        const top = item.y;
        const bottom = top + item.height;
        let y = queueScroll.contentY;
        const margin = Theme.space.xs;
        if (top - margin < y) y = Math.max(0, top - margin);
        else if (bottom + margin > y + queueScroll.height) y = bottom + margin - queueScroll.height;
        const maxY = Math.max(0, queueScroll.contentHeight - queueScroll.height);
        queueScroll.contentY = Math.max(0, Math.min(maxY, y));
    }

    function scrollLyricsToActiveLine() {
        if (!root.hasSyncedLyrics || root.activeLyricIndex < 0) return;
        const item = lyricRepeater.itemAt(root.activeLyricIndex);
        if (!item) return;
        const target = item.y - lyricsScroll.height / 2 + item.height / 2;
        const maxY = Math.max(0, lyricsScroll.contentHeight - lyricsScroll.height);
        lyricsScroll.contentY = Math.max(0, Math.min(maxY, target));
    }

    function focusPlayPause() {
        if (playPauseControl.visible) playPauseControl.forceActiveFocus();
        else root.forceActiveFocus();
    }

    function focusBack() {
        if (backControl.visible) backControl.forceActiveFocus();
        else root.forceActiveFocus();
    }

    function focusInitial() {
        root.queueFocusIndex = Math.max(0, Math.min(Math.max(0, root.queueCount - 1), root.currentQueueIndex));
        root.focusPlayPause();
    }

    function handleRemoteKeyName(name) {
        const active = root.Window.activeFocusItem;
        const onQueue = root.isDescendant(active, queueColumn);
        if (name === "space" || name === "playPause") {
            root.togglePlayback();
            return true;
        }
        if (name === "volumeUp") {
            root.adjustVolume(root.volumeStep);
            return true;
        }
        if (name === "volumeDown") {
            root.adjustVolume(-root.volumeStep);
            return true;
        }
        if (name === "mediaPlay") {
            root.setPlayback(true);
            return true;
        }
        if (name === "mediaPause") {
            root.setPlayback(false);
            return true;
        }
        if (name === "mediaNext") {
            root.nextTrack();
            return true;
        }
        if (name === "mediaPrevious") {
            root.previousTrack();
            return true;
        }
        if (name === "back") {
            root.backRequested();
            return true;
        }
        if (name === "ok") {
            if (onQueue) root.playQueueEntry(root.queueFocusIndex);
            else if (root.isDescendant(active, backControl)) root.backRequested();
            else if (root.isDescendant(active, playPauseControl)) root.togglePlayback();
            else if (root.isDescendant(active, volumeDownControl)) root.adjustVolume(-root.volumeStep);
            else if (root.isDescendant(active, volumeUpControl)) root.adjustVolume(root.volumeStep);
            else root.togglePlayback();
            return true;
        }
        if (name === "left") {
            if (onQueue) root.focusPlayPause();
            else if (root.isDescendant(active, playPauseControl)) root.focusBack();
            else if (root.isDescendant(active, volumeUpControl)) root.focusVolumeDown();
            else if (root.isDescendant(active, volumeDownControl)) root.focusBack();
            return true;
        }
        if (name === "right") {
            if (root.isDescendant(active, backControl)) root.focusPlayPause();
            else if (root.isDescendant(active, playPauseControl)) root.focusQueue(root.queueFocusIndex);
            else if (root.isDescendant(active, volumeDownControl)) root.focusVolumeUp();
            else if (root.isDescendant(active, volumeUpControl)) root.focusPlayPause();
            return true;
        }
        if (name === "up") {
            if (onQueue && root.queueFocusIndex > 0) root.focusQueue(root.queueFocusIndex - 1);
            else if (root.isDescendant(active, playPauseControl)) root.focusBack();
            else if (root.isDescendant(active, backControl)) root.focusVolumeDown();
            else if (root.isDescendant(active, volumeDownControl)
                     || root.isDescendant(active, volumeUpControl)) root.focusBack();
            return true;
        }
        if (name === "down") {
            if (onQueue && root.queueFocusIndex + 1 < root.queueCount) root.focusQueue(root.queueFocusIndex + 1);
            else if (root.isDescendant(active, playPauseControl) || root.isDescendant(active, backControl)) {
                root.focusQueue(root.queueFocusIndex);
            } else if (root.isDescendant(active, volumeDownControl)
                       || root.isDescendant(active, volumeUpControl)) {
                root.focusPlayPause();
            }
            return true;
        }
        return false;
    }

    function handleRemoteKey(key) {
        let name = "";
        if (key === Qt.Key_Left) name = "left";
        else if (key === Qt.Key_Right) name = "right";
        else if (key === Qt.Key_Up) name = "up";
        else if (key === Qt.Key_Down) name = "down";
        else if (key === Qt.Key_Return || key === Qt.Key_Enter) name = "ok";
        else if (key === Qt.Key_Escape || key === Qt.Key_Back || key === Qt.Key_Backspace) name = "back";
        else if (key === Qt.Key_Space) name = "space";
        else if (key === Qt.Key_VolumeUp) name = "volumeUp";
        else if (key === Qt.Key_VolumeDown) name = "volumeDown";
        else if (key === Qt.Key_MediaTogglePlayPause) name = "playPause";
        else if (key === Qt.Key_MediaPlay) name = "mediaPlay";
        else if (key === Qt.Key_MediaPause) name = "mediaPause";
        else if (key === Qt.Key_MediaNext) name = "mediaNext";
        else if (key === Qt.Key_MediaPrevious) name = "mediaPrevious";
        if (name.length === 0) return false;
        return root.handleRemoteKeyName(name);
    }

    onCurrentSongIdChanged: root.syncLyrics()
    onScreenPositionChanged: root.syncPosition()
    onActiveLyricIndexChanged: root.scrollLyricsToActiveLine()
    onQueueCountChanged: {
        root.queueFocusIndex = Math.max(0, Math.min(Math.max(0, root.queueCount - 1), root.queueFocusIndex));
    }

    Component.onCompleted: {
        root.syncLyrics();
        root.syncPosition();
        root.focusInitial();
    }

    Keys.priority: Keys.BeforeItem
    Keys.onPressed: function(event) {
        if (root.handleRemoteKey(event.key)) event.accepted = true;
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Item {
        id: headerRow
        objectName: "nowPlayingHeader"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.leftMargin: Theme.space.md
        anchors.rightMargin: Theme.space.md
        anchors.topMargin: Theme.space.md
        height: Theme.row.listHeight

        Row {
            anchors.left: parent.left
            anchors.verticalCenter: parent.verticalCenter
            spacing: Theme.space.sm

            FocusButton {
                id: backControl
                objectName: "nowPlayingBackButton"
                text: "Back"
                variant: "ghost"
                spaceActivates: false
                onActivated: root.backRequested()
            }

            TypeText {
                height: backControl.height
                text: "Now playing"
                typeRole: Theme.text.label
                color: Theme.color.accentText
                horizontalAlignment: Text.AlignLeft
                verticalAlignment: Text.AlignVCenter
            }

            TypeText {
                id: sourceLabel
                objectName: "nowPlayingSource"
                width: Math.min(root.width * 0.35, implicitWidth)
                height: backControl.height
                visible: text.length > 0
                text: root.sourceTitle
                typeRole: Theme.text.bodySm
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                verticalAlignment: Text.AlignVCenter
                elide: Text.ElideRight
            }
        }

        Rectangle {
            objectName: "nowPlayingOutputModeBadge"
            anchors.right: parent.right
            anchors.verticalCenter: parent.verticalCenter
            visible: root.outputModeText.length > 0
            width: outputModeIndicatorLabel.implicitWidth + 2 * Theme.space.sm
            height: parent.height * 0.72
            radius: Theme.radius.md
            color: root.bitPerfect ? Theme.color.secondary : Theme.color.muted
            border.color: root.bitPerfect ? Theme.color.accentText : Theme.color.border
            border.width: 2

            TypeText {
                id: outputModeIndicatorLabel
                objectName: "outputModeIndicator"
                anchors.centerIn: parent
                text: root.outputModeText
                typeRole: Theme.text.bodySm
                color: root.bitPerfect ? Theme.color.accentText : Theme.color.mutedForeground
                horizontalAlignment: Text.AlignHCenter
                verticalAlignment: Text.AlignVCenter
            }
        }
    }

    Row {
        id: bodyRow
        objectName: "nowPlayingBody"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: headerRow.bottom
        anchors.bottom: parent.bottom
        anchors.leftMargin: Theme.space.md
        anchors.rightMargin: Theme.space.md
        anchors.topMargin: Theme.space.sm
        anchors.bottomMargin: Theme.space.md
        spacing: Theme.space.md

        readonly property real infoWidth: Math.max(320, Math.min(480, root.width * 0.28))
        readonly property real queueWidth: Math.max(300, Math.min(540, root.width * 0.30))
        readonly property real lyricsWidth: Math.max(200, width - infoWidth - queueWidth - 2 * Theme.space.md)

        Column {
            id: infoColumn
            objectName: "nowPlayingInfo"
            width: bodyRow.infoWidth
            height: bodyRow.height
            spacing: Theme.space.xs

            ArtworkImage {
                id: artworkImage
                objectName: "nowPlayingArtwork"
                width: Math.min(infoColumn.width, 300)
                height: width
                source: root.resolvedArtworkSource
            }

            TypeText {
                id: titleLabel
                objectName: "nowPlayingTitle"
                width: infoColumn.width
                text: root.title
                typeRole: Theme.text.title
                color: Theme.color.foreground
                horizontalAlignment: Text.AlignLeft
                elide: Text.ElideRight
            }

            TypeText {
                id: subtitleLabel
                objectName: "nowPlayingSubtitle"
                width: infoColumn.width
                visible: text.length > 0
                text: root.artist
                typeRole: Theme.text.subtitle
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                elide: Text.ElideRight
            }

            TypeText {
                id: albumLabel
                objectName: "nowPlayingAlbum"
                width: infoColumn.width
                visible: text.length > 0
                text: root.album
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                elide: Text.ElideRight
            }

            TypeText {
                id: queueLabel
                objectName: "nowPlayingQueueSummary"
                width: infoColumn.width
                text: root.queueCount === 1 ? "1 track in the queue"
                    : root.queueCount + " tracks in the queue"
                typeRole: Theme.text.bodySm
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
            }

            Item { width: 1; height: Theme.space.xs }

            Rectangle {
                id: progressBar
                objectName: "nowPlayingProgress"
                width: infoColumn.width
                height: 12
                radius: Theme.radius.sm
                color: Theme.color.muted

                Rectangle {
                    id: progressFill
                    objectName: "nowPlayingProgressFill"
                    width: progressBar.width * root.progressFraction
                    height: parent.height
                    radius: Theme.radius.sm
                    color: Theme.color.primary
                }
            }

            Row {
                spacing: Theme.space.sm

                TypeText {
                    id: positionLabel
                    objectName: "nowPlayingPosition"
                    text: root.positionText
                    typeRole: Theme.text.timecode
                    color: Theme.color.foreground
                }

                TypeText {
                    id: durationLabel
                    objectName: "nowPlayingDuration"
                    text: root.durationText
                    typeRole: Theme.text.timecode
                    color: Theme.color.mutedForeground
                }
            }

            Item { width: 1; height: Theme.space.sm }

            FocusButton {
                id: playPauseControl
                objectName: "nowPlayingPlayPauseButton"
                text: root.playing ? "Pause" : "Play"
                variant: "primary"
                spaceActivates: false
                onActivated: root.togglePlayback()
            }

            Row {
                id: volumeRow
                width: infoColumn.width
                spacing: Theme.space.sm

                FocusButton {
                    id: volumeDownControl
                    objectName: "nowPlayingVolumeDown"
                    text: "Volume -"
                    variant: "secondary"
                    spaceActivates: false
                    onActivated: root.adjustVolume(-root.volumeStep)
                }

                FocusButton {
                    id: volumeUpControl
                    objectName: "nowPlayingVolumeUp"
                    text: "Volume +"
                    variant: "secondary"
                    spaceActivates: false
                    onActivated: root.adjustVolume(root.volumeStep)
                }
            }

            TypeText {
                id: volumeLabel
                objectName: "nowPlayingVolume"
                width: infoColumn.width
                text: root.volumeText
                typeRole: Theme.text.bodySm
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
            }
        }

        Item {
            id: lyricsColumn
            objectName: "nowPlayingLyrics"
            width: bodyRow.lyricsWidth
            height: bodyRow.height
            clip: true

            Flickable {
                id: lyricsScroll
                objectName: "nowPlayingLyricsFlickable"
                anchors.fill: parent
                visible: root.hasSyncedLyrics
                clip: true
                interactive: false
                contentWidth: width
                contentHeight: lyricColumn.height + 2 * Theme.space.md

                Column {
                    id: lyricColumn
                    y: Theme.space.md
                    width: lyricsScroll.width
                    spacing: Theme.space.xs

                    Repeater {
                        id: lyricRepeater
                        model: root.resolvedLyricLines

                        delegate: Item {
                            id: lyricLineItem
                            objectName: "lyricLine-" + index
                            width: lyricColumn.width
                            height: lineTextItem.implicitHeight + 2 * Theme.space.xs
                            readonly property int lineIndex: index
                            readonly property bool active: index === root.activeLyricIndex
                            readonly property bool highlighted: active
                            readonly property string lineContent: root.lineContent(modelData)

                            Rectangle {
                                anchors.fill: parent
                                radius: Theme.radius.md
                                color: lyricLineItem.active ? Theme.color.secondary : "transparent"
                            }

                            Rectangle {
                                anchors.left: parent.left
                                anchors.top: parent.top
                                anchors.bottom: parent.bottom
                                width: Theme.focus.ringWidth
                                radius: Theme.focus.ringWidth / 2
                                color: Theme.color.accentText
                                visible: lyricLineItem.active
                            }

                            TypeText {
                                id: lineTextItem
                                objectName: "lyricLineText-" + index
                                anchors.left: parent.left
                                anchors.right: parent.right
                                anchors.leftMargin: Theme.space.sm
                                anchors.rightMargin: Theme.space.sm
                                anchors.verticalCenter: parent.verticalCenter
                                text: lyricLineItem.lineContent
                                typeRole: lyricLineItem.active ? Theme.text.subtitle : Theme.text.body
                                color: lyricLineItem.active ? Theme.color.foreground : Theme.color.mutedForeground
                                horizontalAlignment: Text.AlignLeft
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }
                        }
                    }
                }
            }

            Flickable {
                id: plainLyricsFlickable
                objectName: "nowPlayingPlainLyricsFlickable"
                anchors.fill: parent
                visible: root.hasPlainLyrics
                clip: true
                interactive: false
                contentWidth: width
                contentHeight: plainLyricsLabel.implicitHeight + 2 * Theme.space.md

                TypeText {
                    id: plainLyricsLabel
                    objectName: "plainLyricsText"
                    y: Theme.space.md
                    width: plainLyricsFlickable.width
                    text: root.plainLyricsText
                    typeRole: Theme.text.body
                    color: Theme.color.mutedForeground
                    horizontalAlignment: Text.AlignLeft
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            TypeText {
                id: lyricsStatusLabel
                objectName: "lyricsStatus"
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.verticalCenter: parent.verticalCenter
                visible: !root.hasSyncedLyrics && !root.hasPlainLyrics
                text: root.lyricsStatusText
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignHCenter
                wrapMode: Text.WordWrap
            }
        }

        Column {
            id: queueColumn
            objectName: "nowPlayingQueueColumn"
            width: bodyRow.queueWidth
            height: bodyRow.height
            spacing: Theme.space.xs

            TypeText {
                width: parent.width
                text: "Queue"
                typeRole: Theme.text.label
                color: Theme.color.accentText
                horizontalAlignment: Text.AlignLeft
            }

            Flickable {
                id: queueScroll
                objectName: "nowPlayingQueueFlickable"
                width: parent.width
                height: Math.max(0, parent.height - Theme.space.xl)
                clip: true
                interactive: false
                contentWidth: width
                contentHeight: queueList.height + 2 * Theme.space.xs

                Column {
                    id: queueList
                    y: Theme.space.xs
                    width: queueScroll.width
                    spacing: Theme.space.xs

                    Repeater {
                        id: queueEntryRepeater
                        model: root.queueTracks

                        delegate: Focusable {
                            id: queueItem
                            objectName: "queueEntry-" + index
                            width: queueList.width
                            height: Theme.row.listHeight
                            radius: Theme.radius.md
                            spaceActivates: false

                            readonly property int queueIndex: index
                            readonly property bool current: queueItem.queueIndex === root.currentQueueIndex
                            readonly property bool highlighted: current

                            onActivated: root.playQueueEntry(queueItem.queueIndex)
                            onActiveFocusChanged: {
                                if (activeFocus) root.queueFocusIndex = queueItem.queueIndex;
                            }

                            Rectangle {
                                anchors.fill: parent
                                radius: Theme.radius.md
                                color: queueItem.current ? Theme.color.secondary
                                    : (queueItem.activeFocus ? Theme.color.highlight : "transparent")
                            }

                            Rectangle {
                                anchors.left: parent.left
                                anchors.top: parent.top
                                anchors.bottom: parent.bottom
                                width: Theme.focus.ringWidth
                                radius: Theme.focus.ringWidth / 2
                                color: Theme.color.accentText
                                visible: queueItem.current
                            }

                            Row {
                                anchors.fill: parent
                                anchors.leftMargin: Theme.space.sm
                                anchors.rightMargin: Theme.space.sm
                                spacing: Theme.space.sm

                                TypeText {
                                    width: Theme.space.xl
                                    height: parent.height
                                    text: String(queueItem.queueIndex + 1)
                                    typeRole: Theme.text.monoSm
                                    color: queueItem.current ? Theme.color.accentText : Theme.color.mutedForeground
                                    verticalAlignment: Text.AlignVCenter
                                }

                                Column {
                                    width: Math.max(0, parent.width - Theme.space.xl - Theme.space.sm)
                                    anchors.verticalCenter: parent.verticalCenter
                                    spacing: 0

                                    TypeText {
                                        width: parent.width
                                        text: modelData && modelData.title ? String(modelData.title) : ""
                                        typeRole: Theme.text.body
                                        color: Theme.color.foreground
                                        horizontalAlignment: Text.AlignLeft
                                        elide: Text.ElideRight
                                    }

                                    TypeText {
                                        width: parent.width
                                        visible: text.length > 0
                                        text: modelData && modelData.subtitle
                                            ? String(modelData.subtitle)
                                            : (modelData && modelData.artistName ? String(modelData.artistName) : "")
                                        typeRole: Theme.text.bodySm
                                        color: Theme.color.mutedForeground
                                        horizontalAlignment: Text.AlignLeft
                                        elide: Text.ElideRight
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}
