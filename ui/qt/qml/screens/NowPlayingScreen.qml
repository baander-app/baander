import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The song that plays: its cover at the left, and beside it the names, the place in the song, the controls, and below them
 * the lyrics or the queue. A song without lyrics leaves their room to the queue. The music goes on when the page is left.
 */
FocusScope {
    id: root
    objectName: "songPlayingScreen"

    /** The AppController, whose commands reach whatever plays. */
    property var controller: null
    /** The members of the client core's PlayingItem, which every part of the app shows. */
    property var nowPlaying: ({})
    property var playbackQueue: null
    property var engine: null
    property var lyricsModel: null

    readonly property bool silent: !root.nowPlaying.title
    readonly property bool playing: root.nowPlaying.playing === true
    readonly property string songId: root.nowPlaying.kind === "song" ? root.nowPlaying.id || "" : ""
    readonly property real position: root.controller ? Number(root.controller.playingPosition) || 0 : 0
    readonly property var queueTracks: root.playbackQueue ? root.playbackQueue.queue ?? [] : []
    readonly property int queueIndex: root.engine && root.engine.currentIndex >= 0 ? root.engine.currentIndex
        : root.playbackQueue ? root.playbackQueue.currentIndex ?? 0 : 0

    /** A song waits for a moment when it begins, which is not worth a word. */
    readonly property bool isLate: late.passed && root.nowPlaying.waiting === true
    /** What keeps it from playing. */
    readonly property string statusText: root.nowPlaying.message || (root.nowPlaying.reconnecting === true ? "Waiting for the network…"
        : root.nowPlaying.preparing === true ? "Preparing…" : root.isLate ? "Loading…" : "")

    readonly property var lyricLines: root.lyricsModel ? root.lyricsModel.lines ?? [] : []
    readonly property string plainLyrics: root.lyricsModel ? root.lyricsModel.plainLyrics ?? "" : ""
    readonly property string lyricsState: root.lyricsModel ? root.lyricsModel.state ?? "" : "empty"
    readonly property int currentLine: root.lyricLines.length > 0 ? root.lyricsModel.lineIndexForPosition(root.position) : -1
    /** Whether the song has lyrics, `yes` or `no`. While those of the next song load, the page stays as it is. */
    property string lyricsKnown: ""
    /** Somebody has asked for the queue. */
    property bool wantsQueue: false
    readonly property bool showsQueue: !root.silent && (root.wantsQueue || root.lyricsKnown === "no") && root.queueTracks.length > 0
    readonly property bool showsLyrics: !root.silent && !root.wantsQueue && root.lyricsKnown === "yes"

    readonly property alias artwork: artwork
    readonly property alias titleText: titleLabel
    readonly property alias artistText: artistLabel
    readonly property alias albumText: albumLabel
    readonly property alias volumeLabel: volumeLabel
    readonly property alias placeBar: placeBar
    readonly property alias previousButton: previousButton
    readonly property alias toggleButton: toggleButton
    readonly property alias nextButton: nextButton
    readonly property alias queueButton: queueButton
    readonly property alias volumeButton: volumeButton
    readonly property alias queueList: queueList
    readonly property alias lyricRepeater: lyricRepeater
    readonly property alias timedLyrics: timedLyrics
    readonly property alias plainView: plainView

    function toggle() {
        if (root.controller) root.controller.togglePlaying();
    }

    /** Of the controls the one that had the focus last. */
    property Item lastControl: toggleButton
    property bool wasInQueue: false
    function keepControl(button) {
        root.lastControl = button;
        root.wasInQueue = false;
    }

    function focusControl() {
        if (root.silent) silence.forceActiveFocus();
        else (root.lastControl.visible ? root.lastControl : toggleButton).forceActiveFocus();
    }

    function focusInitial() {
        if (root.showsQueue && root.wasInQueue && queueList.focusCurrent()) return;
        root.focusControl();
    }

    function stepControl(by: int): bool {
        const shown = [previousButton, toggleButton, nextButton, queueButton, volumeButton].filter(button => button.visible);
        const next = shown[shown.indexOf(root.lastControl) + by];
        if (next) next.forceActiveFocus();
        return next !== undefined;
    }

    function focusBelow(): bool {
        if (root.showsQueue) return queueList.focusCurrent();
        if (plainView.scrolls) {
            plainView.forceActiveFocus();
            return true;
        }
        return false;
    }

    /** What had the focus may have gone with the last song. */
    function keepFocus() {
        const focused = root.Window.activeFocusItem;
        if (root.visible && root.activeFocus && (focused === root || focused === silence || !focused.visible || queueList.hasFocus && !root.showsQueue)) root.focusControl();
    }

    function loadLyrics() {
        if (root.lyricsModel && root.songId.length > 0 && root.lyricsModel.songId !== root.songId) root.lyricsModel.load(root.songId);
        root.learnLyrics();
    }

    function learnLyrics() {
        if (["ready", "empty", "error"].includes(root.lyricsState)) {
            root.lyricsKnown = root.lyricLines.length > 0 || root.plainLyrics.trim().length > 0 ? "yes" : "no";
        }
    }

    onSongIdChanged: root.loadLyrics()
    // The state and the lines of the next song do not come at once.
    onLyricsStateChanged: Qt.callLater(root.learnLyrics)
    onLyricLinesChanged: Qt.callLater(root.learnLyrics)
    onPlainLyricsChanged: {
        plainView.place = 0;
        Qt.callLater(root.learnLyrics);
    }
    onShowsQueueChanged: Qt.callLater(root.keepFocus)
    onSilentChanged: Qt.callLater(root.keepFocus)
    onQueueIndexChanged: queueList.followPlayer()
    Component.onCompleted: {
        root.loadLyrics();
        queueList.followPlayer();
    }

    Timer {
        id: late
        property bool passed: false
        interval: 1000
        running: root.nowPlaying.waiting === true
        onRunningChanged: if (late.running) late.passed = false
        onTriggered: late.passed = true
    }

    FocusScope {
        id: silence
        /** What was sent here needs a moment to begin. After that AppRoot takes the focus on to the rail, as there is nothing to press. */
        readonly property bool loading: moment.running
        x: Theme.space.md
        width: root.width - 2 * Theme.space.md
        height: root.height
        visible: root.silent

        Timer {
            id: moment
            interval: 1000
            running: silence.activeFocus
        }

        Column {
            width: parent.width
            spacing: Theme.space.sm

            TypeText {
                width: parent.width
                text: "Now playing"
                typeRole: Theme.text.titleLg
                Accessible.role: Accessible.Heading
                Accessible.name: text
            }

            TypeText {
                width: parent.width
                text: "Nothing is playing."
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
            }
        }
    }

    ArtworkImage {
        id: artwork
        objectName: "nowPlayingArtwork"
        x: Theme.space.md
        width: Math.round(Math.min(root.height * 0.62, (root.width - 2 * Theme.space.md) * 0.45))
        height: artwork.width
        visible: !root.silent
        source: root.nowPlaying.artworkUrl || ""
        standIn: NameLetters.initialOf(root.nowPlaying.title || "")
    }

    Item {
        id: side
        readonly property int gap: Theme.space.sm + Theme.space.xs
        x: artwork.x + artwork.width + Theme.space.xl
        width: root.width - x - Theme.space.md
        height: root.height
        visible: !root.silent

        TypeText {
            id: titleLabel
            objectName: "nowPlayingTitle"
            width: side.width
            text: root.nowPlaying.title || ""
            typeRole: Theme.text.titleLg
            wrapMode: Text.Wrap
            maximumLineCount: 2
            Accessible.role: Accessible.Heading
            Accessible.name: text
        }

        TypeText {
            id: artistLabel
            objectName: "nowPlayingArtist"
            y: titleLabel.height + Theme.space.xs
            width: side.width - (volumeLabel.visible ? volumeLabel.width + Theme.space.sm : 0)
            text: root.statusText || root.nowPlaying.subtitle || ""
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
            visible: text.length > 0
        }

        TypeText {
            id: volumeLabel
            objectName: "nowPlayingVolume"
            anchors.right: side.right
            y: artistLabel.y
            visible: volumeButton.showsValue
            text: volumeButton.valueText
            typeRole: Theme.text.body
            color: Theme.color.foreground
        }

        TypeText {
            id: albumLabel
            objectName: "nowPlayingAlbum"
            y: artistLabel.y + (artistLabel.visible ? artistLabel.height : 0)
            width: side.width
            text: root.nowPlaying.album || ""
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            visible: text.length > 0
        }

        SeekBar {
            id: placeBar
            objectName: "nowPlayingPlace"
            y: albumLabel.y + (albumLabel.visible ? albumLabel.height : 0) + side.gap
            width: side.width
            height: visible ? implicitHeight : 0
            visible: root.nowPlaying.canSeek === true
            position: root.position
            duration: root.nowPlaying.duration || 0
            onSeekRequested: seconds => root.controller.seekPlaying(seconds)
        }

        Flow {
            id: buttons
            y: placeBar.y + placeBar.height + side.gap
            width: side.width
            spacing: Theme.space.sm

            FocusButton {
                id: previousButton
                objectName: "nowPlayingPrevious"
                iconOnly: true
                width: Theme.row.listHeight
                spaceActivates: false
                onActiveFocusChanged: if (previousButton.activeFocus) root.keepControl(previousButton)
                visible: root.nowPlaying.canSkip === true
                text: "Previous"
                icon: "previous"
                onActivated: root.controller.playPrevious()
            }

            FocusButton {
                id: toggleButton
                objectName: "nowPlayingToggle"
                spaceActivates: false
                onActiveFocusChanged: if (toggleButton.activeFocus) root.keepControl(toggleButton)
                text: root.playing ? "Pause" : "Play"
                icon: root.playing ? "pause" : "play"
                variant: "primary"
                onActivated: root.toggle()
            }

            FocusButton {
                id: nextButton
                objectName: "nowPlayingNext"
                iconOnly: true
                width: Theme.row.listHeight
                spaceActivates: false
                onActiveFocusChanged: if (nextButton.activeFocus) root.keepControl(nextButton)
                visible: root.nowPlaying.canSkip === true
                text: "Next"
                icon: "next"
                onActivated: root.controller.playNext()
            }

            FocusButton {
                id: queueButton
                objectName: "nowPlayingQueueButton"
                iconOnly: true
                width: Theme.row.listHeight
                spaceActivates: false
                onActiveFocusChanged: if (queueButton.activeFocus) root.keepControl(queueButton)
                visible: root.queueTracks.length > 0
                text: "Queue"
                icon: "queue"
                checked: root.showsQueue
                // Where the queue has the room of missing lyrics, there is nothing to change to.
                onActivated: {
                    if (root.lyricsKnown === "yes") root.wantsQueue = !root.wantsQueue;
                    else queueList.focusCurrent();
                }
            }

            VolumeButton {
                id: volumeButton
                objectName: "nowPlayingVolumeButton"
                engine: root.engine
                spaceActivates: false
                onActiveFocusChanged: if (volumeButton.activeFocus) root.keepControl(volumeButton)
            }
        }

        Item {
            id: part
            y: buttons.y + buttons.height + side.gap
            width: side.width
            height: side.height - y

            SongList {
                id: queueList
                objectName: "nowPlayingQueue"
                // Its covers stand in line with the names above.
                x: -Theme.space.sm - queueList.ringSpace
                width: part.width + Theme.space.sm + 2 * queueList.ringSpace
                height: part.height
                visible: root.showsQueue
                items: root.queueTracks
                playingIndex: root.queueIndex
                onHasFocusChanged: if (queueList.hasFocus) root.wasInQueue = true
                onCountChanged: queueList.followPlayer()
                onItemActivated: index => root.engine.playAt(index)
                onEmptied: root.focusControl()

                /** While nobody looks through it, the queue begins with the song that plays. */
                function followPlayer() {
                    if (queueList.hasFocus) return;
                    queueList.currentIndex = Math.max(0, root.queueIndex);
                    queueList.scrollTo(queueList.placeOf(root.queueIndex) - queueList.ringSpace);
                }
            }

            Flickable {
                id: timedLyrics
                objectName: "nowPlayingLyrics"
                anchors.fill: parent
                visible: root.showsLyrics && root.lyricLines.length > 0
                clip: true
                interactive: false
                contentHeight: lines.height
                /** Where it scrolls to, which the picture reaches a moment later. */
                readonly property real place: {
                    const line = lyricRepeater.count > root.currentLine && root.currentLine >= 0 ? lyricRepeater.itemAt(root.currentLine) : null;
                    return line ? Math.max(0, Math.min(lines.height - height, line.y - height / 3)) : 0;
                }
                contentY: timedLyrics.place
                Behavior on contentY { NumberAnimation { duration: Motion.move; easing.type: Easing.OutCubic } }

                Column {
                    id: lines
                    width: timedLyrics.width

                    Repeater {
                        id: lyricRepeater
                        model: root.lyricLines

                        TypeText {
                            required property int index
                            required property var modelData
                            readonly property bool current: index === root.currentLine
                            /** An edge would cut the others. */
                            readonly property bool isWhole: y + topPadding >= timedLyrics.place
                                && y + height - bottomPadding <= timedLyrics.place + timedLyrics.height
                            opacity: isWhole ? 1 : 0
                            Behavior on opacity { NumberAnimation { duration: Motion.move } }
                            width: lines.width
                            topPadding: 12
                            bottomPadding: 12
                            text: String(modelData.content)
                            typeRole: Theme.text.title
                            color: current ? Theme.color.foreground : Theme.color.mutedForeground
                            wrapMode: Text.Wrap
                            elide: Text.ElideNone
                        }
                    }
                }
            }

            /** Lyrics without times. A remote scrolls only what has the focus, so they take it where they are longer than their place. */
            FocusScope {
                id: plainView
                objectName: "nowPlayingPlainLyrics"
                readonly property bool scrolls: visible && plainText.height > plainScroll.height
                readonly property real lineStep: plainText.contentHeight / Math.max(1, plainText.lineCount)
                readonly property alias text: plainText
                readonly property alias flickable: plainScroll
                anchors.fill: parent
                visible: root.showsLyrics && root.lyricLines.length === 0
                Accessible.role: Accessible.StaticText
                Accessible.name: root.plainLyrics

                FocusRing {
                    target: plainView
                    radius: Theme.radius.md
                    offset: -strokeWidth
                }

                Flickable {
                    id: plainScroll
                    y: Theme.space.sm
                    width: parent.width
                    // Whole lines, because an edge would cut the last one.
                    height: Math.max(1, Math.floor((parent.height - 2 * y) / plainView.lineStep)) * plainView.lineStep
                    clip: true
                    interactive: false
                    contentHeight: plainText.height
                    Behavior on contentY { NumberAnimation { duration: Motion.move; easing.type: Easing.OutCubic } }

                    TypeText {
                        id: plainText
                        x: plainView.scrolls ? Theme.space.sm : 0
                        width: plainScroll.width - 2 * x
                        text: root.plainLyrics
                        typeRole: Theme.text.body
                        wrapMode: Text.Wrap
                        elide: Text.ElideNone
                    }
                }

                /** Where it scrolls to, which the picture reaches a moment later. */
                property real place: 0
                onPlaceChanged: plainScroll.contentY = place
                function scroll(lines: int): bool {
                    const next = Math.max(0, Math.min(plainText.height - plainScroll.height, plainView.place + lines * plainView.lineStep));
                    if (next === plainView.place) return false;
                    plainView.place = next;
                    return true;
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        const key = event.key;
        event.accepted = true;
        if (key === Qt.Key_Space) {
            if (!event.isAutoRepeat) root.toggle();
        } else if (key === Qt.Key_VolumeUp || key === Qt.Key_Plus) {
            volumeButton.change(0.05);
        } else if (key === Qt.Key_VolumeDown || key === Qt.Key_Minus) {
            volumeButton.change(-0.05);
        } else if (root.silent) {
            event.accepted = false;
        } else if (placeBar.activeFocus) {
            if (key === Qt.Key_Down) root.focusControl();
            else if (key === Qt.Key_Return || key === Qt.Key_Enter) { if (!event.isAutoRepeat) root.toggle(); }
            else event.accepted = false;
        } else if (plainView.activeFocus) {
            if (key === Qt.Key_Down) plainView.scroll(5);
            else if (key === Qt.Key_Up) { if (!plainView.scroll(-5)) root.focusControl(); }
            else event.accepted = false;
        } else if (queueList.hasFocus) {
            if (key === Qt.Key_Up) root.focusControl();
            else event.accepted = false;
        } else {
            if (key === Qt.Key_Left) event.accepted = root.stepControl(-1);
            else if (key === Qt.Key_Right) event.accepted = root.stepControl(1);
            else if (key === Qt.Key_Up && placeBar.visible) placeBar.forceActiveFocus();
            else if (key === Qt.Key_Down) event.accepted = root.focusBelow();
            else event.accepted = false;
        }
    }
}
