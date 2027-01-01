import QtQuick
import Baander.Theme
import Baander.Components
import Baander.Desktop.Components

/**
 * What plays beside the music queue: a book or an episode, with the place in its chapter, the chapters, the speed and the
 * sleep timer, or a radio station. Chapters, speeds and times open below the buttons, and Back closes them first.
 *
 * An episode whose file the server has yet to get says how far that is, with a button that pauses or tries again.
 * Back ends the wait with the page.
 */
FocusScope {
    id: root
    objectName: "spokenNowPlayingScreen"
    /** The AppController, which steers what plays. */
    property var controller: null
    /** The names of the client core for the member who listens. */
    property var client: null
    /** The MusicEngine, for the volume. */
    property var engine: null

    /** The members of the client core's PlayingItem. */
    readonly property var item: root.controller?.nowPlaying ?? ({})
    readonly property bool isStation: root.item.kind === "station"
    readonly property bool hasChapters: !root.isStation && (root.item.chapter || "").length > 0
    readonly property real position: root.controller?.playingPosition ?? 0
    readonly property var spoken: spokenWatch.state || ({})
    readonly property var sleep: root.spoken.sleep || null
    /** The episode whose file the server gets, or could not get; null for what is open. */
    readonly property var getting: root.isStation ? null : root.spoken.getting || null
    readonly property bool isOpen: root.getting === null
    readonly property string rateText: root.textOf(root.spoken.rate || 1)
    readonly property string sleepText: root.sleep === null ? "Sleep timer" : root.sleep.minutes === null ? "Sleep timer: end of chapter"
        : "Sleep timer: " + root.sleep.minutesLeft + (root.sleep.minutesLeft === 1 ? " minute left" : " minutes left")
    readonly property string stationId: root.isStation ? String(root.item.id || "").replace(/^radio:/, "") : ""
    readonly property bool starred: starsRead.rows.some(station => station.publicId === root.stationId)
    /** What a listener should know before the name of the author or the station's country. */
    readonly property string status: !root.isOpen ? (root.getting.failed ? "" : root.getting.text) : root.item.preparing ? "Preparing…" : root.item.reconnecting ? "Waiting for the network…"
        : root.item.waiting && late.passed ? "Loading…" : ""
    property string refusal: ""
    readonly property string problem: root.refusal || (root.isOpen ? root.item.message || "" : root.getting.failed ? root.getting.message : "")

    /** What stands below the buttons: `chapters`, `speed`, `sleep`, or nothing. */
    property string part: ""

    /** Where that begins, and where it ends. */
    readonly property real partTop: column.height + Theme.space.xs
    readonly property real partEnd: root.partTop + (root.part === "chapters" ? chapterList.height : root.part === "speed" ? speeds.height
        : root.part === "sleep" ? sleepTimes.height : 0)
    readonly property bool isInPart: chapterList.hasFocus || [...speeds.controls(), ...sleepTimes.controls()].some(control => control?.activeFocus)
    /** How far the page has moved up so that all of it is seen. */
    readonly property real scrolled: root.isInPart ? Math.max(0, root.partEnd - root.height) : 0

    readonly property alias artwork: artwork
    readonly property alias seekBar: seekBar
    readonly property alias playButton: playButton
    readonly property alias chaptersButton: chaptersButton
    readonly property alias speedButton: speedButton
    readonly property alias sleepButton: sleepButton
    readonly property alias musicButton: musicButton
    readonly property alias starButton: starButton
    readonly property alias volumeButton: volumeButton
    readonly property alias chapterList: chapterList
    readonly property alias speeds: speeds
    readonly property alias sleepTimes: sleepTimes
    readonly property alias titleText: titleLabel
    readonly property alias subtitleText: subtitleLabel
    readonly property alias chapterText: chapterLabel
    readonly property alias wholeText: wholeLabel
    readonly property alias problemText: problemLabel

    function textOf(rate: real): string {
        return Number(rate.toFixed(2)) + "×";
    }

    function call(name, parameters) {
        actions.call(name, parameters || {}, answer => { root.refusal = answer.ok ? "" : answer.error; });
    }

    /** Everything that takes the focus, but for the chapters. */
    function controls() {
        return [seekBar, previousButton, backButton, playButton, forwardButton, nextButton, chaptersButton, speedButton, sleepButton, musicButton,
            starButton, volumeButton, ...speeds.controls(), ...sleepTimes.controls()];
    }

    function toolOf(part) {
        return part === "chapters" ? chaptersButton : part === "speed" ? speedButton : sleepButton;
    }

    function togglePart(part) {
        if (root.part === part) return root.closePart();
        root.part = part;
        if (part === "chapters") {
            chapterList.showCurrent();
            chapterList.focusCurrent();
        } else {
            (part === "speed" ? speeds : sleepTimes).focusInitial();
        }
    }

    /** The button that opened it gets the focus back. */
    function closePart() {
        const tool = root.toolOf(root.part);
        root.part = "";
        tool.forceActiveFocus();
    }

    function focusInitial() {
        playButton.forceActiveFocus();
    }

    /** A control can go with another item, such as the chapters of a book. */
    function keepFocus() {
        if (root.part === "chapters" && !root.hasChapters || root.part.length > 0 && (root.isStation || !root.isOpen)) root.part = "";
        if (root.visible && root.activeFocus && !chapterList.hasFocus && !root.controls().some(control => control.visible && control.activeFocus)) root.focusInitial();
    }

    onItemChanged: Qt.callLater(root.keepFocus)
    onIsOpenChanged: Qt.callLater(root.keepFocus)

    ClientWatch {
        id: spokenWatch
        client: root.client
        name: "spoken"
    }

    ClientRead {
        id: starsRead
        client: root.client
        name: root.isStation ? "radio.starredStations" : ""
    }

    ClientActions {
        id: actions
        client: root.client
    }

    // Without the percentage, which would have it spoken again and again.
    DesktopAnnouncement {
        item: titleLabel
        text: root.getting?.message ?? ""
    }

    Timer {
        id: late
        /** It waits for longer than the moment that every start takes. */
        property bool passed: false
        interval: 1000
        running: root.item.waiting === true
        onRunningChanged: if (late.running) late.passed = false
        onTriggered: late.passed = true
    }

    ArtworkImage {
        id: artwork
        objectName: "spokenArtwork"
        x: Theme.space.md
        // On a narrow screen the five buttons beside it need their line first.
        width: Math.min(Math.round(root.height * 0.62), Math.round((root.width - 2 * Theme.space.md) * 0.45),
                        root.width - 2 * Theme.space.md - Theme.space.xl - 5 * Theme.row.listHeight - 4 * Theme.space.sm)
        height: width
        whole: true
        source: root.item.artworkUrl || ""
        icon: root.isStation ? "radio" : root.item.episode ? ListeningTiles.podcastIcon : ListeningTiles.bookIcon
    }

    /** What stands beside the picture. It makes room for what opens below its buttons while that has the focus. */
    Item {
        id: view
        /** The rings of the focus reach out of the column. */
        readonly property int margin: Theme.space.sm
        x: artwork.x + artwork.width + Theme.space.xl - view.margin
        y: -Theme.safeArea.vertical
        width: root.width - x - Theme.space.md + view.margin
        height: root.height + 2 * Theme.safeArea.vertical
        clip: true

        Item {
            id: side
            y: Theme.safeArea.vertical - root.scrolled
            width: view.width
            Behavior on y { NumberAnimation { duration: Motion.move; easing.type: Easing.OutCubic } }

            Column {
                id: column
                x: view.margin
                width: side.width - 2 * view.margin

                TypeText {
                    id: titleLabel
                    objectName: "spokenTitle"
                    width: parent.width
                    text: root.item.title || ""
                    typeRole: Theme.text.titleLg
                    wrapMode: Text.Wrap
                    maximumLineCount: 2
                    Accessible.role: Accessible.Heading
                    Accessible.name: text
                }

                TypeText {
                    id: subtitleLabel
                    objectName: "spokenSubtitle"
                    width: parent.width - (volumeLabel.visible ? volumeLabel.width + Theme.space.sm : 0)
                    text: root.status || root.item.subtitle || ""
                    color: Theme.color.mutedForeground
                }

                TypeText {
                    id: chapterLabel
                    objectName: "spokenChapter"
                    width: parent.width
                    visible: root.isStation || root.hasChapters
                    topPadding: Theme.space.xs
                    text: root.isStation ? "Live" : root.item.chapter || ""
                    typeRole: root.isStation ? Theme.text.bodySm : Theme.text.subtitle
                    color: root.isStation ? Theme.color.mutedForeground : Theme.color.foreground
                }

                Item { width: 1; height: Theme.space.sm }

                SeekBar {
                    id: seekBar
                    objectName: "spokenSeekBar"
                    width: parent.width
                    visible: !root.isStation && root.isOpen
                    label: root.hasChapters ? "Position in the chapter" : "Position"
                    position: Math.max(0, root.position - (root.item.chapterStart || 0))
                    duration: root.item.chapterLength || root.item.duration || 0
                    onSeekRequested: seconds => root.controller.seekPlaying((root.item.chapterStart || 0) + seconds)
                }

                TypeText {
                    id: wholeLabel
                    objectName: "spokenWhole"
                    width: parent.width
                    visible: root.hasChapters && root.item.duration > 0
                    topPadding: Theme.space.xs
                    text: seekBar.clock(root.position) + " of " + seekBar.clock(root.item.duration || 0)
                    typeRole: Theme.text.monoSm
                    color: Theme.color.mutedForeground
                    horizontalAlignment: Text.AlignRight
                }

                Item { width: 1; height: Theme.space.sm }

                Row {
                    spacing: Theme.space.sm

                    Transport {
                        id: previousButton
                        objectName: "spokenPrevious"
                        visible: root.item.canSkip === true
                        text: "Previous chapter"
                        icon: "previous"
                        onActivated: root.controller.playPrevious()
                    }

                    SkipButton {
                        id: backButton
                        objectName: "spokenBack"
                        seconds: root.spoken.skipBack || 0
                        arrow: "rotate-ccw"
                        text: "Back " + seconds + " seconds"
                        onActivated: root.call("spoken.skipBack")
                    }

                    FocusButton {
                        id: playButton
                        objectName: "spokenPlayPause"
                        text: root.item.playing ? "Pause" : root.getting?.failed ? "Try again" : "Play"
                        icon: root.item.playing ? "pause" : "play"
                        variant: "primary"
                        spaceActivates: false
                        iconOnly: column.width < 200 + 4 * (Theme.row.listHeight + Theme.space.sm)
                        width: iconOnly ? Theme.row.listHeight : Math.max(200, implicitWidth)
                        onActivated: root.controller.togglePlaying()
                    }

                    SkipButton {
                        id: forwardButton
                        objectName: "spokenForward"
                        seconds: root.spoken.skipForward || 0
                        arrow: "rotate-cw"
                        text: "Forward " + seconds + " seconds"
                        onActivated: root.call("spoken.skipForward")
                    }

                    Transport {
                        id: nextButton
                        objectName: "spokenNext"
                        visible: root.item.canSkip === true
                        text: "Next chapter"
                        icon: "next"
                        onActivated: root.controller.playNext()
                    }
                }

                Item { width: 1; height: Theme.space.sm }

                Flow {
                    id: tools
                    width: parent.width
                    spacing: 12

                    FocusButton {
                        id: starButton
                        objectName: "stationStar"
                        visible: root.isStation
                        text: root.starred ? "Remove from starred" : "Add to starred"
                        icon: "star"
                        onActivated: root.call(root.starred ? "radio.unstar" : "radio.star", { stationId: root.stationId })
                    }

                    Tool {
                        id: chaptersButton
                        part: "chapters"
                        visible: root.hasChapters
                        text: "Chapters"
                        icon: "chapters"
                        iconOnly: true
                        width: Theme.row.listHeight
                    }

                    Tool {
                        id: speedButton
                        part: "speed"
                        visible: !root.isStation && root.isOpen
                        text: root.rateText
                        icon: "speed"
                        Accessible.name: "Speed: " + root.rateText
                    }

                    Tool {
                        id: sleepButton
                        part: "sleep"
                        visible: !root.isStation && root.isOpen
                        text: root.sleep === null ? "Off" : root.sleep.minutes === null ? "Chapter" : root.sleep.minutesLeft + " min"
                        icon: "sleep"
                        variant: root.sleep === null ? "secondary" : "primary"
                        Accessible.name: root.sleepText
                    }

                    Transport {
                        id: musicButton
                        objectName: "spokenBackToMusic"
                        visible: !root.isStation && root.spoken.canReturnToMusic === true
                        text: "Back to music"
                        icon: "list-music"
                        onActivated: root.call("spoken.returnToMusic")
                    }

                    VolumeButton {
                        id: volumeButton
                        objectName: "spokenVolume"
                        engine: root.engine
                    }
                }

                ControlHint {
                    controls: root.activeFocus ? [previousButton, backButton, forwardButton, nextButton, chaptersButton, speedButton, sleepButton, musicButton, volumeButton] : []
                }

                TypeText {
                    id: problemLabel
                    objectName: "spokenProblem"
                    width: parent.width
                    visible: text.length > 0
                    topPadding: Theme.space.xs
                    text: root.problem
                    typeRole: Theme.text.bodySm
                    color: Theme.color.stateDestructive
                    wrapMode: Text.Wrap
                    maximumLineCount: 3
                }
            }

            TypeText {
                id: volumeLabel
                objectName: "spokenVolumeValue"
                anchors.right: column.right
                y: subtitleLabel.y
                visible: volumeButton.showsValue
                text: volumeButton.valueText
            }

            ChapterList {
                id: chapterList
                objectName: "spokenChapters"
                x: column.x - ringSpace
                y: root.partTop
                width: column.width + 2 * ringSpace
                // Without much room below the buttons it still shows five chapters, and the page scrolls.
                height: Math.max(root.height - y, Math.min(5, chapters.length) * step + 2 * ringSpace)
                visible: root.part === "chapters"
                chapters: (root.spoken.chapters || []).map((chapter, index) => ({
                    number: index + 1, name: chapter.name, start: chapter.start, startText: seekBar.clock(chapter.start)
                }))
                current: root.item.chapterIndex ?? -1
                playing: true
                onChapterPressed: chapter => root.call("spoken.playChapter", { chapter: chapter.number - 1 })
                onExited: key => { if (key === Qt.Key_Up) chaptersButton.forceActiveFocus(); }
            }

            SpeechSpeeds {
                id: speeds
                x: column.x
                y: root.partTop
                width: column.width
                visible: root.part === "speed"
                rate: root.spoken.rate || 1
                slowest: root.spoken.slowest || 0.5
                fastest: root.spoken.fastest || 3
                textOf: root.textOf
                onChosen: rate => root.call("spoken.setRate", { rate: rate })
            }

            SleepTimes {
                id: sleepTimes
                x: column.x
                y: root.partTop
                width: column.width
                visible: root.part === "sleep"
                minutes: root.spoken.sleepMinutes || []
                chosen: root.sleep === null ? 0 : root.sleep.minutes ?? -1
                hasChapters: root.hasChapters
                onSelected: minutes => {
                    if (minutes === 0) root.call("spoken.stayAwake");
                    else if (minutes < 0) root.call("spoken.sleepAtChapterEnd");
                    else root.call("spoken.sleepAfter", { minutes: minutes });
                    root.closePart();
                }
            }
        }
    }

    Keys.onPressed: event => {
        const isBack = [Qt.Key_Escape, Qt.Key_Back, Qt.Key_Backspace].includes(event.key);
        if (isBack && root.part.length > 0) {
            root.closePart();
            event.accepted = true;
            return;
        }
        // The key goes on, and the page with it.
        if (isBack && !root.isOpen && !event.isAutoRepeat) actions.call("spoken.stopGetting");
        const louder = [Qt.Key_VolumeUp, Qt.Key_Plus].includes(event.key);
        if (louder || event.key === Qt.Key_VolumeDown || event.key === Qt.Key_Minus) {
            volumeButton.change(louder ? 0.05 : -0.05);
            event.accepted = true;
            return;
        }
        if (event.key === Qt.Key_Space) {
            if (!event.isAutoRepeat) root.controller.togglePlaying();
            event.accepted = true;
            return;
        }
        const from = root.controls().find(control => control.visible && control.activeFocus);
        if (!from) return;
        const next = Arrows.next(from, root.controls(), event.key, true);
        if (next) next.forceActiveFocus();
        else if (event.key === Qt.Key_Down && chapterList.visible) chapterList.focusCurrent();
        else if (from === seekBar && (event.key === Qt.Key_Return || event.key === Qt.Key_Enter)) root.controller.togglePlaying();
        else if (event.key !== Qt.Key_Up && event.key !== Qt.Key_Down) return;
        event.accepted = true;
    }

    component Transport: FocusButton {
        iconOnly: true
        spaceActivates: false
        width: Theme.row.listHeight
    }

    component Tool: FocusButton {
        id: tool
        property string part: ""
        objectName: "spokenTool-" + tool.part
        spaceActivates: false
        horizontalPadding: 20
        Accessible.expandable: true
        Accessible.expanded: root.part === tool.part
        onActivated: root.togglePart(tool.part)
    }

    /** The arrow goes round the number of seconds. */
    component SkipButton: Transport {
        id: skip
        property int seconds: 0
        property string arrow: ""
        visible: !root.isStation && root.isOpen

        Icon {
            anchors.centerIn: parent
            name: skip.arrow
            size: 56
            color: skip.foregroundColor
        }

        TypeText {
            anchors.centerIn: parent
            anchors.verticalCenterOffset: 2
            text: String(skip.seconds)
            typeRole: Theme.text.caption
            fontWeight: Theme.font.weightSemiBold
            color: skip.foregroundColor
        }
    }
}
