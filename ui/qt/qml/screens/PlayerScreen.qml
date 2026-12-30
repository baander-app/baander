pragma ComponentBehavior: Bound

import QtQuick
import Baander.Theme
import Baander.Components

/**
 * A film on the whole screen. While nothing lies over it Left and Right seek and OK pauses, and each key brings the title and
 * one console at the lower edge, which go by themselves while the film plays. Back takes them away before it leaves the film.
 * The keys come from this window, or as messages from mpv's own window below it, which has the keyboard then.
 */
FocusScope {
    id: root
    objectName: "playerScreen"

    property var engine: null
    property var session: null
    property var discMenu: null
    property bool handlesDiscTitles: true
    /** False while the desktop shell, which plays with the same engine, is the one in use. */
    property bool handlesEngineMessages: true
    /** Something lies over the film, such as a PIN, and the keys that mpv's window sends are not for the film. */
    property bool covered: false
    property string title: ""
    /** What the server knows of the film, see AppController::playerFacts. */
    property var facts: ({})
    property string creditWarning: ""
    /** Why the film does not play. */
    property string errorMessage: ""
    property real seekStepSeconds: 10
    property real volumeStep: 0.05
    /** How long the controls stay after the last key. */
    property int hideAfterMs: 4000

    property bool controlsShown: false
    /** The choices that are open: `tracks`, `quality`, or empty for none. */
    property string choices: ""
    /** The arrows change the volume. */
    property bool volumeOpen: false
    /** The notice that a person has had the time to read. The session keeps it. */
    property string readNotice: ""
    /** What the bar shows. It stands still while it is hidden, because each change has the window drawn again. */
    property real shownPosition: 0
    property real shownBuffered: 0
    /** Which episodes there are beside this one. The buttons stay while the next title is read, and with them the focus. */
    property bool offersPrevious: false
    property bool offersNext: false

    readonly property string shownTitle: root.facts?.name || root.title || root.session?.title || root.engine?.title || ""
    readonly property string titleLine: root.facts?.line ?? ""
    readonly property string engineState: String(root.engine?.state ?? "")
    readonly property string waitCause: String(root.engine?.waiting?.cause ?? "")
    readonly property bool failed: root.errorMessage.length > 0
    readonly property bool plays: root.engine?.paused !== true && root.engineState !== "ended"
    /** On its way to the first picture. */
    readonly property bool opening: String(root.session?.state ?? "") === "loading" || root.waitCause === "start"
        || root.engineState === "negotiating" || root.engineState === "loading"
    readonly property bool waiting: root.opening || root.waitCause.length > 0
    /** It stands still where a person can see it, whoever paused it. */
    readonly property bool rests: root.visible && !root.plays && !root.opening && !root.failed && !root.discMenuVisible
    readonly property real position: Number(root.engine?.position ?? 0)
    readonly property real duration: Number(root.engine?.duration ?? 0)
    readonly property real volume: Math.max(0, Math.min(1, Number(root.engine?.volume ?? 1)))
    readonly property string notice: root.menuLost ? "The disc menu stopped working. Close the film, then open the disc menu again."
        : String(root.session?.notice || root.session?.qualityMessage || "")
    readonly property bool menuLost: root.discMenu?.lostDuringTitle === true
    readonly property bool discMenuVisible: root.discMenu?.overlayVisible === true && !root.menuLost
    readonly property bool discTitlePlaying: root.discMenu?.titlePlaying === true
    /** What can be done only now: `cancel` for the episode that begins by itself, `skip` for the intro, or empty. */
    readonly property string beside: root.session?.countdownVisible === true ? "cancel" : root.session?.skipIntroVisible === true ? "skip" : ""
    readonly property bool overFilm: !root.failed && !root.discMenuVisible
    readonly property bool consoleOpen: root.controlsShown && root.choices.length === 0 && root.overFilm
    /** How much of the film the controls cover from below. */
    readonly property real coveredShare: root.visible && root.consoleOpen && root.height > 0 ? consoleBar.height / root.height : 0
    readonly property bool titleOpen: root.consoleOpen || (!root.failed && root.choices.length === 0
        && (root.discMenuVisible ? discMenuOverlayItem.loading : root.opening))
    /** The controls do not go by themselves now. */
    readonly property bool stays: !root.plays || root.waiting || root.choices.length > 0 || root.volumeOpen || seekBarItem.steered

    readonly property var trackGroups: [
        { kind: "sound", title: "Sound", options: root.optionsOf(root.session?.audioTracks) },
        { kind: "subtitles", title: "Subtitles", options: [{ key: "off", label: "Off" }].concat(root.optionsOf(root.session?.subtitleTracks)) }
    ].filter(group => group.options.length > 0)
    readonly property var qualityGroups: [{ kind: "quality", title: "", options: root.optionsOf(root.session?.qualityOptions) }]

    readonly property alias titleText: titleLabel
    readonly property alias titleLineText: titleLineLabel
    readonly property alias creditWarningLabel: creditWarningLabel
    readonly property alias titleBar: titleBar
    readonly property alias consoleBar: consoleBar
    readonly property alias seekBar: seekBarItem
    readonly property alias pauseButton: pauseControl
    readonly property alias previousButton: previousControl
    readonly property alias nextButton: nextControl
    readonly property alias tracksButton: tracksControl
    readonly property alias qualityButton: qualityControl
    readonly property alias volumeButton: volumeControl
    readonly property alias discMenuButton: discMenuControl
    readonly property alias pointerBackButton: pointerBackControl
    readonly property alias choicesPanel: choicesPanelItem
    readonly property alias volumeCard: volumeCardItem
    readonly property alias volumeText: volumeLabel
    readonly property alias skipIntroButton: skipIntroControl
    readonly property alias countdownCard: countdownCardItem
    readonly property alias countdownCancelButton: countdownCancelControl
    readonly property alias countdownTitleText: countdownTitleLabel
    readonly property alias countdownSecondsText: countdownSecondsLabel
    readonly property alias noticeCard: noticeCardItem
    readonly property alias noticeText: noticeLabel
    readonly property alias waitingNotice: waitingNoticeItem
    readonly property alias waitingText: waitingLabel
    readonly property alias failure: failureItem
    readonly property alias discMenuOverlay: discMenuOverlayItem
    readonly property alias videoSurface: videoSurfaceItem

    signal backRequested()
    signal retryRequested()
    /** The episode before this one with -1, the one after it with 1. */
    signal episodeRequested(int direction)
    signal discFeatureRequested()
    signal titlePlaybackRequested(var request)

    function optionsOf(list: var): var {
        const options = [];
        for (let i = 0; i < (list?.length ?? 0); ++i) {
            if (list[i]?.key) options.push({ key: String(list[i].key), label: String(list[i].label || list[i].title || list[i].language || list[i].key) });
        }
        return options;
    }

    /** Subtitles stand above the controls. */
    function raiseSubtitles() {
        root.engine?.raiseSubtitles(root.coveredShare);
    }

    onCoveredShareChanged: root.raiseSubtitles()
    onEngineChanged: root.raiseSubtitles()

    // What has the focus.

    function holds(item: Item): bool {
        for (let one = root.Window.activeFocusItem; one; one = one.parent) {
            if (one === item) return true;
        }
        return false;
    }

    function besideButton(): var {
        return root.beside === "cancel" ? countdownCancelControl : root.beside === "skip" ? skipIntroControl : null;
    }

    function focusInitial() {
        if (!root.visible) return;
        if (root.failed) failureItem.focusInitial();
        else if (root.discMenuVisible && discMenuOverlayItem.failed) discMenuOverlayItem.focusInitial();
        else if (root.discMenuVisible) picture.forceActiveFocus();
        else if (root.choices.length > 0) choicesPanelItem.focusInitial();
        else if (root.beside === "cancel" || (root.beside === "skip" && !root.controlsShown)) root.besideButton().forceActiveFocus();
        else if (root.controlsShown) pauseControl.forceActiveFocus();
        else picture.forceActiveFocus();
    }

    /** Whether nothing that a person sees has the focus. */
    function isFocusLost(): bool {
        const item = root.Window.activeFocusItem;
        return item === null || item === root || !item.visible || !item.enabled;
    }

    /** What had the focus may have gone, or the page below the film has taken it. A question that lies over the film keeps it. */
    function keepFocus() {
        if (!root.visible || !root.isFocusLost()) return;
        // The control that had it last, if that is still there.
        root.forceActiveFocus();
        if (root.isFocusLost()) root.focusInitial();
    }

    /** The controls from the top to the bottom, each line from the left to the right. */
    function lines(): var {
        const lines = [];
        if (root.beside.length > 0) lines.push([root.besideButton()]);
        if (root.consoleOpen) lines.push([seekBarItem], consoleBar.buttons.filter(button => button.visible));
        return lines;
    }

    /** Moves the focus to what lies in that direction, and nowhere from the edge. */
    function moveFocus(across: int, down: int) {
        const lines = root.lines();
        const at = lines.findIndex(line => line.some(item => root.holds(item)));
        if (at < 0) return root.focusInitial();
        const line = lines[at];
        const place = line.findIndex(item => root.holds(item));
        if (across !== 0) return line[place + across]?.forceActiveFocus();
        const next = lines[at + down];
        if (next === undefined) return;
        (next.includes(consoleBar.lastButton) ? consoleBar.lastButton : next[0]).forceActiveFocus();
    }

    function pressFocused() {
        for (let one = root.Window.activeFocusItem; one && one !== root; one = one.parent) {
            if (typeof one.activated === "function") return one.activated();
        }
    }

    // The controls.

    function touch() {
        hideTimer.stop();
        if (root.controlsShown && !root.stays) hideTimer.start();
    }

    /** `place` is the control that gets the focus, null to leave it where it is. */
    function showControls(place: Item) {
        root.controlsShown = true;
        root.touch();
        if (place !== null) place.forceActiveFocus();
    }

    function hideControls() {
        const hadFocus = root.activeFocus;
        root.volumeOpen = false;
        root.choices = "";
        root.controlsShown = false;
        if (hadFocus) root.focusInitial();
    }

    function openChoices(kind: string) {
        root.volumeOpen = false;
        root.choices = kind;
        choicesPanelItem.focusInitial();
    }

    function closeChoices() {
        const left = root.choices === "quality" ? qualityControl : tracksControl;
        root.choices = "";
        root.showControls(left.available ? left : pauseControl);
    }

    function choose(kind: string, key: string) {
        if (kind === "sound") root.session.selectAudioTrack(key);
        else if (kind === "subtitles") root.session.selectSubtitleTrack(key);
        else root.session.selectQuality(key);
    }

    function openVolume() {
        root.volumeOpen = true;
        volumeCardItem.forceActiveFocus();
    }

    function closeVolume() {
        root.volumeOpen = false;
        root.showControls(volumeControl);
    }

    function pointerMoved() {
        pointerRests.restart();
        if (!root.overFilm || root.choices.length > 0) return;
        root.showControls(root.controlsShown || root.beside.length > 0 ? null : pauseControl);
    }

    // The film.

    function togglePause() {
        root.engine?.togglePause();
        root.touch();
    }

    function setVolume(volume: real) {
        root.engine?.setVolume(Math.max(0, Math.min(1, volume)));
        volumeRests.restart();
        root.touch();
    }

    /** From a title of a disc, and from a pop-up menu over one, the way out leads through the disc's own menu. */
    function requestLeave() {
        if (!root.failed && root.returnToDiscMenu()) return;
        root.discMenu?.close();
        root.backRequested();
    }

    // The disc's menu.

    function returnToDiscMenu(): bool {
        return root.discTitlePlaying && root.discMenu.returnToMenu(Math.max(0, root.position)) === true;
    }

    function startDiscTitle(request: var) {
        if (!request) return;
        root.titlePlaybackRequested(request);
        if (!root.handlesDiscTitles) return;
        if (root.session) root.session.openRequest(request);
        else root.engine?.playVideo(request);
    }

    // The keys.

    function handleBack() {
        if (root.choices.length > 0) root.closeChoices();
        else if (root.volumeOpen) root.closeVolume();
        else if (root.controlsShown) root.hideControls();
        else root.requestLeave();
    }

    function handleVolumeKey(name: string) {
        if (name === "left") root.setVolume(root.volume - root.volumeStep);
        else if (name === "right") root.setVolume(root.volume + root.volumeStep);
        else root.closeVolume();
    }

    /** A key while only the film is there, or beside it what can be done only now. */
    function handleFilmKey(name: string) {
        if (name === "left" || name === "right") {
            root.engine?.seekRelative(name === "right" ? root.seekStepSeconds : -root.seekStepSeconds);
            root.showControls(seekBarItem);
        } else if (name === "enter" && root.beside.length > 0) {
            root.besideButton().activated();
        } else {
            if (name === "enter") root.togglePause();
            root.showControls(pauseControl);
        }
    }

    function handleConsoleKey(name: string) {
        if (name === "up" || name === "down") root.moveFocus(0, name === "down" ? 1 : -1);
        else if (name === "enter" && seekBarItem.activeFocus) root.togglePause();
        else if (name === "enter") root.pressFocused();
        else if (seekBarItem.activeFocus) seekBarItem.step(name === "right" ? 1 : -1);
        else root.moveFocus(name === "right" ? 1 : -1, 0);
    }

    function handleRemoteKey(name: string): bool {
        if (name === "volumeUp" || name === "volumeDown") {
            root.setVolume(root.volume + (name === "volumeUp" ? root.volumeStep : -root.volumeStep));
            return true;
        }
        if (name === "pointer") {
            root.pointerMoved();
            return true;
        }
        if (root.failed) return failureItem.handleKey(name);
        if (root.discMenuVisible) return discMenuOverlayItem.handleKey(name);
        root.touch();
        const known = ["left", "right", "up", "down", "enter"].includes(name);
        if (name === "space" || name === "playPause") root.togglePause();
        else if (name === "mediaPlay" || name === "mediaPause") {
            if (root.plays === (name === "mediaPause")) root.togglePause();
        } else if (name === "mediaNext" || name === "mediaPrevious") root.episodeRequested(name === "mediaNext" ? 1 : -1);
        else if (name === "escape") root.handleBack();
        else if (!known) return false;
        else if (root.choices.length > 0) return choicesPanelItem.handleKey(name);
        else if (root.volumeOpen) root.handleVolumeKey(name);
        else if (root.consoleOpen) root.handleConsoleKey(name);
        else root.handleFilmKey(name);
        return true;
    }

    function keyName(event: var): string {
        const volume = event.modifiers & Qt.ControlModifier ? { [Qt.Key_Up]: "volumeUp", [Qt.Key_Down]: "volumeDown" }[event.key] : undefined;
        return volume ?? {
            [Qt.Key_Left]: "left",
            [Qt.Key_Right]: "right",
            [Qt.Key_Up]: "up",
            [Qt.Key_Down]: "down",
            [Qt.Key_Return]: "enter",
            [Qt.Key_Enter]: "enter",
            [Qt.Key_Escape]: "escape",
            [Qt.Key_Back]: "escape",
            [Qt.Key_Backspace]: "escape",
            [Qt.Key_Space]: "space",
            [Qt.Key_MediaTogglePlayPause]: "playPause",
            [Qt.Key_MediaPlay]: "mediaPlay",
            [Qt.Key_MediaPause]: "mediaPause",
            [Qt.Key_MediaNext]: "mediaNext",
            [Qt.Key_MediaPrevious]: "mediaPrevious",
            [Qt.Key_VolumeUp]: "volumeUp",
            [Qt.Key_VolumeDown]: "volumeDown"
        }[event.key] ?? "";
    }

    Keys.onPressed: function(event) {
        const name = root.keyName(event);
        if (name.length === 0) return;
        // A held key repeats many times a second. That may move, seek and change the volume, but switch nothing.
        const repeats = ["left", "right", "up", "down", "volumeUp", "volumeDown"].includes(name);
        if ((event.isAutoRepeat && !repeats) || root.handleRemoteKey(name)) event.accepted = true;
    }

    Component.onCompleted: root.focusInitial()

    onActiveFocusChanged: if (!root.activeFocus) Qt.callLater(root.keepFocus)
    onVisibleChanged: {
        root.controlsShown = false;
        root.choices = "";
        root.volumeOpen = false;
        root.readNotice = "";
        if (root.rests) root.showControls(null);
        // The page below the film first notes what has the focus.
        Qt.callLater(root.focusInitial);
    }
    // A question of somebody else that lies over the film keeps the focus.
    onRestsChanged: if (root.rests && !root.controlsShown) root.showControls(root.activeFocus ? root.besideButton() ?? pauseControl : null)
    onStaysChanged: root.touch()
    onFailedChanged: if (root.failed) {
        root.hideControls();
        root.focusInitial();
    } else {
        Qt.callLater(root.keepFocus);
    }
    onDiscMenuVisibleChanged: {
        root.hideControls();
        Qt.callLater(root.keepFocus);
    }
    onBesideChanged: {
        if (!root.overFilm) return;
        if (root.beside === "cancel") root.choices = "";
        // Whoever is among the controls stays there, and finds the way to skip above them.
        const takesFocus = root.beside === "cancel" || (root.beside === "skip" && !root.controlsShown);
        if (takesFocus && root.activeFocus) {
            root.volumeOpen = false;
            root.besideButton().forceActiveFocus();
        } else {
            Qt.callLater(root.keepFocus);
        }
    }
    onNoticeChanged: {
        root.readNotice = "";
        if (root.notice.length > 0) noticeRests.restart();
    }

    Binding on shownPosition {
        when: root.consoleOpen
        restoreMode: Binding.RestoreNone
        value: root.position
    }

    Binding on shownBuffered {
        when: root.consoleOpen
        restoreMode: Binding.RestoreNone
        value: Number(root.engine?.bufferedUntil ?? 0)
    }

    Binding on offersPrevious {
        when: root.facts?.reading !== true
        restoreMode: Binding.RestoreNone
        value: root.facts?.hasPrevious === true
    }

    Binding on offersNext {
        when: root.facts?.reading !== true
        restoreMode: Binding.RestoreNone
        value: root.facts?.hasNext === true
    }

    Timer {
        id: hideTimer
        interval: root.hideAfterMs
        onTriggered: root.hideControls()
    }

    /** Every jump waits for a moment. */
    Timer {
        id: waitLasts
        property bool passed: false
        interval: 500
        running: root.waiting && root.plays
        onRunningChanged: if (running) passed = false
        onTriggered: passed = true
    }

    Timer {
        id: volumeRests
        interval: 1500
    }

    Timer {
        id: noticeRests
        interval: 8000
        onTriggered: root.readNotice = root.notice
    }

    Timer {
        id: pointerRests
        interval: 3000
    }

    Connections {
        target: root.engine
        enabled: root.handlesEngineMessages
        ignoreUnknownSignals: true
        function onClientMessage(name, args) {
            if (name === "key" && !root.covered && args && args.length > 0) root.handleRemoteKey(String(args[0]));
        }
        function onFinished() {
            root.discMenu?.titleEnded();
        }
        function onVolumeChanged() {
            volumeRests.restart();
        }
    }

    Connections {
        target: root.discMenu
        ignoreUnknownSignals: true
        function onTitleRequested(request) {
            root.startDiscTitle(request);
        }
    }

    HoverHandler {
        id: pointer
        property point last: Qt.point(NaN, NaN)
        // What appears or goes under a resting pointer tells of it too, at the same place.
        onPointChanged: {
            const place = point.position;
            if (!hovered || (Math.abs(place.x - last.x) < 0.5 && Math.abs(place.y - last.y) < 0.5)) return;
            const first = isNaN(last.x);
            last = place;
            if (!first) root.pointerMoved();
        }
    }

    /** As many pixels as the screen has, and not as the canvas that it is laid out on. */
    MpvVideoSurface {
        id: videoSurfaceItem
        objectName: "playerVideoSurface"
        width: root.width * TvCanvas.factor
        height: root.height * TvCanvas.factor
        scale: 1 / TvCanvas.factor
        transformOrigin: Item.TopLeft
        z: -1
        engine: root.engine
        active: root.visible && root.engine?.usesRenderContext === true
        visible: active
    }

    /** Has the keys while nothing lies over the film. */
    Item {
        id: picture
        objectName: "playerPicture"
        anchors.fill: parent
        focus: true
        Accessible.role: Accessible.Pane
        Accessible.name: root.shownTitle

        MouseArea {
            /** How far the wheel has turned towards the next step. A notch is 120, and a touchpad sends many small turns. */
            property real turned: 0
            anchors.fill: parent
            enabled: root.overFilm
            cursorShape: pointerRests.running || root.controlsShown || root.choices.length > 0 ? Qt.ArrowCursor : Qt.BlankCursor
            onClicked: {
                if (root.choices.length > 0) return root.closeChoices();
                root.togglePause();
                root.showControls(root.beside.length > 0 ? null : pauseControl);
            }
            onWheel: wheel => {
                turned += wheel.angleDelta.y;
                const steps = Math.trunc(turned / 120);
                turned -= steps * 120;
                if (steps !== 0) root.setVolume(root.volume + steps * root.volumeStep);
            }
        }
    }

    DiscMenuOverlay {
        id: discMenuOverlayItem
        objectName: "playerDiscMenuOverlay"
        anchors.fill: parent
        client: root.discMenu
        shown: root.discMenuVisible
        onCloseRequested: root.requestLeave()
        onFeatureRequested: root.discFeatureRequested()
        onFailedChanged: if (root.visible) root.focusInitial()
    }

    Card {
        id: waitingNoticeItem
        objectName: "playerWaiting"
        anchors.centerIn: parent
        visible: root.overFilm && root.waiting && root.plays && waitLasts.passed
        width: waitingLabel.implicitWidth + 2 * 24
        height: waitingLabel.implicitHeight + 2 * Theme.space.sm
        radius: Theme.radius.md

        TypeText {
            id: waitingLabel
            anchors.centerIn: parent
            text: root.engine?.reconnecting === true ? "Reconnecting…" : "Loading…"
            typeRole: Theme.text.bodySm
        }
    }

    /** A line below the title. */
    component Line: TypeText {
        width: titleColumn.width
        visible: text.length > 0
        typeRole: Theme.text.bodySm
        color: Theme.color.mutedForeground
    }

    component ConsoleButton: FocusButton {
        id: button
        /** Whether there is anything for it to do. */
        property bool available: true
        anchors.verticalCenter: parent.verticalCenter
        visible: button.available
        grows: false
        // Space pauses, whichever button has the focus.
        spaceActivates: false
        onActiveFocusChanged: if (button.activeFocus) consoleBar.lastButton = button
        onAvailableChanged: if (!button.available) Qt.callLater(root.keepFocus)
    }

    /** What lies on the film, and keeps the mouse from it. */
    component Card: Rectangle {
        color: Theme.color.card

        MouseArea { anchors.fill: parent }
    }

    /** A part of the controls that slides in at an edge: the upper one with -1 for `side`, the lower one with 1. */
    component Bar: Card {
        id: bar
        required property bool open
        required property int side
        property real presence: bar.open ? 1 : 0
        Behavior on presence { NumberAnimation { duration: Motion.move; easing.type: Easing.OutCubic } }

        anchors.left: parent.left
        anchors.right: parent.right
        visible: bar.open || bar.presence > 0
        enabled: bar.open
        opacity: bar.presence
        transform: Translate { y: bar.side * (1 - bar.presence) * bar.height }
    }

    Bar {
        id: titleBar
        objectName: "playerTitleBar"
        open: root.titleOpen
        side: -1
        anchors.top: parent.top
        height: titleColumn.height + Theme.safeArea.vertical + 28

        Column {
            id: titleColumn
            x: Theme.safeArea.horizontal
            y: Theme.safeArea.vertical
            width: (volumeCardItem.visible ? volumeCardItem.x - Theme.space.md : parent.width - Theme.safeArea.horizontal) - x
            spacing: 4

            TypeText {
                id: titleLabel
                objectName: "playerTitle"
                width: parent.width
                text: root.shownTitle
                typeRole: Theme.text.title
                Accessible.role: Accessible.Heading
                Accessible.name: text
            }

            Line {
                id: titleLineLabel
                objectName: "playerTitleLine"
                text: root.titleLine
            }

            Line {
                id: creditWarningLabel
                objectName: "playerCreditWarning"
                text: root.creditWarning
            }
        }
    }

    Bar {
        id: consoleBar
        objectName: "playerConsole"
        /** The one that had the focus last. The way down from the position leads there. */
        property Item lastButton: pauseControl
        readonly property list<Item> buttons: [pauseControl, previousControl, nextControl, discMenuControl, volumeControl, tracksControl, qualityControl]

        open: root.consoleOpen
        side: 1
        anchors.bottom: parent.bottom
        height: consoleColumn.height + 28 + Theme.safeArea.vertical

        Column {
            id: consoleColumn
            x: Theme.safeArea.horizontal
            y: 28
            width: parent.width - 2 * x
            spacing: 24

            SeekBar {
                id: seekBarItem
                objectName: "playerPosition"
                width: parent.width
                position: root.shownPosition
                duration: root.duration
                buffered: root.shownBuffered
                stepSeconds: root.seekStepSeconds
                onSeekRequested: seconds => root.engine?.seek(seconds)
            }

            Item {
                width: parent.width
                height: pauseControl.height

                Row {
                    spacing: 24

                    ConsoleButton {
                        id: pauseControl
                        objectName: "playerPauseButton"
                        text: root.plays ? "Pause" : "Play"
                        icon: root.plays ? "pause" : "play"
                        variant: "primary"
                        onActivated: root.togglePause()
                    }

                    ConsoleButton {
                        id: previousControl
                        objectName: "playerPreviousButton"
                        available: root.offersPrevious
                        text: "Previous episode"
                        icon: "previous"
                        iconOnly: true
                        onActivated: root.episodeRequested(-1)
                    }

                    ConsoleButton {
                        id: nextControl
                        objectName: "playerNextButton"
                        available: root.offersNext
                        text: "Next episode"
                        icon: "next"
                        iconOnly: true
                        onActivated: root.episodeRequested(1)
                    }
                }

                Row {
                    anchors.right: parent.right
                    spacing: 24

                    ConsoleButton {
                        id: discMenuControl
                        objectName: "playerDiscMenuButton"
                        available: root.discTitlePlaying
                        text: "Disc menu"
                        icon: "disc"
                        iconOnly: true
                        onActivated: root.returnToDiscMenu()
                    }

                    ConsoleButton {
                        id: volumeControl
                        objectName: "playerVolumeButton"
                        text: "Volume"
                        icon: root.volume > 0 ? "volume" : "mute"
                        iconOnly: true
                        checked: root.volumeOpen
                        onActivated: root.volumeOpen ? root.closeVolume() : root.openVolume()
                    }

                    ConsoleButton {
                        id: tracksControl
                        objectName: "playerTracksButton"
                        text: "Sound and subtitles"
                        icon: "captions"
                        iconOnly: true
                        onActivated: root.openChoices("tracks")
                    }

                    ConsoleButton {
                        id: qualityControl
                        objectName: "playerQualityButton"
                        available: root.qualityGroups[0].options.length > 1 && !root.discTitlePlaying
                        text: "Quality"
                        icon: "settings"
                        iconOnly: true
                        onActivated: root.openChoices("quality")
                    }
                }
            }
        }
    }

    /** What stands over the film also without the controls: news, and what can be done only now. */
    Column {
        id: besideColumn
        anchors.right: parent.right
        anchors.rightMargin: Theme.safeArea.horizontal
        anchors.bottom: parent.bottom
        anchors.bottomMargin: Theme.safeArea.vertical + (consoleBar.visible ? consoleBar.presence * consoleBar.height : 0)
        width: 800
        spacing: 24
        visible: root.overFilm && root.choices.length === 0

        Card {
            id: noticeCardItem
            objectName: "playerNotice"
            width: parent.width
            height: noticeLabel.height + 2 * 24
            radius: Theme.radius.lg
            border.color: Theme.color.border
            border.width: 2
            visible: root.notice.length > 0 && root.notice !== root.readNotice
            Accessible.role: Accessible.AlertMessage
            Accessible.name: root.notice

            Icon {
                id: noticeSign
                x: Theme.space.md
                anchors.verticalCenter: parent.verticalCenter
                size: 40
                name: "warning"
                color: Theme.color.accentText
            }

            TypeText {
                id: noticeLabel
                objectName: "playerNoticeText"
                x: noticeSign.x + noticeSign.width + 24
                y: 24
                width: parent.width - x - Theme.space.md
                text: root.notice
                typeRole: Theme.text.bodySm
                wrapMode: Text.Wrap
                maximumLineCount: 4
            }
        }

        Card {
            id: countdownCardItem
            objectName: "playerCountdown"
            width: parent.width
            height: Math.max(countdownTexts.height, countdownCancelControl.height) + 2 * Theme.space.sm
            radius: Theme.radius.lg
            border.color: Theme.color.border
            border.width: 2
            visible: root.beside === "cancel"

            Column {
                id: countdownTexts
                x: Theme.space.md
                anchors.verticalCenter: parent.verticalCenter
                width: countdownCancelControl.x - x - Theme.space.sm

                TypeText {
                    id: countdownTitleLabel
                    objectName: "playerCountdownTitle"
                    width: parent.width
                    text: root.session?.nextEpisodeTitle ? "Up next: " + root.session.nextEpisodeTitle : "Up next"
                    typeRole: Theme.text.bodySm
                    wrapMode: Text.Wrap
                    maximumLineCount: 2
                }

                TypeText {
                    id: countdownSecondsLabel
                    objectName: "playerCountdownSeconds"
                    width: parent.width
                    text: "Starts in " + (root.session?.countdownSeconds ?? 0) + " s"
                    typeRole: Theme.text.bodySm
                    color: Theme.color.mutedForeground
                }
            }

            FocusButton {
                id: countdownCancelControl
                objectName: "playerCountdownCancelButton"
                anchors.right: parent.right
                anchors.rightMargin: Theme.space.sm
                anchors.verticalCenter: parent.verticalCenter
                grows: false
                spaceActivates: false
                text: "Cancel"
                Accessible.description: countdownTitleLabel.text
                onActivated: root.session?.cancelCountdown()
            }
        }

        FocusButton {
            id: skipIntroControl
            objectName: "playerSkipIntroButton"
            anchors.right: parent.right
            visible: root.beside === "skip"
            grows: false
            spaceActivates: false
            text: "Skip intro"
            icon: "next"
            onActivated: root.session?.skipIntro()
        }
    }

    FilmChoices {
        id: choicesPanelItem
        objectName: "playerChoices"
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.bottom: parent.bottom
        width: implicitWidth
        visible: root.choices.length > 0
        heading: root.choices === "quality" ? "Quality" : "Sound and subtitles"
        groups: root.choices === "quality" ? root.qualityGroups : root.trackGroups
        chosenKeys: ({
            sound: String(root.session?.selectedAudioKey ?? ""),
            subtitles: String(root.session?.selectedSubtitleKey ?? "off"),
            quality: String(root.session?.selectedQualityKey ?? "auto")
        })
        notes: ({ quality: [root.session?.deliveryLabel, root.session?.qualityMessage].filter(text => text).join(" · ") })
        onChosen: (kind, key) => root.choose(kind, key)
    }

    /** Shows the volume for a moment when it changes, and longer while the arrows change it. */
    Card {
        id: volumeCardItem
        objectName: "playerVolume"
        x: parent.width - width - Theme.safeArea.horizontal
        y: Theme.safeArea.vertical - 8
        width: 480
        height: 96
        radius: Theme.radius.lg
        visible: root.overFilm && root.choices.length === 0 && (root.volumeOpen || volumeRests.running)
        Accessible.role: Accessible.Slider
        Accessible.name: "Volume"
        Accessible.description: volumeLabel.text
        Accessible.focusable: true
        Accessible.focused: volumeCardItem.activeFocus
        Accessible.onIncreaseAction: root.setVolume(root.volume + root.volumeStep)
        Accessible.onDecreaseAction: root.setVolume(root.volume - root.volumeStep)

        FocusRing {
            target: volumeCardItem
            radius: volumeCardItem.radius
        }

        Icon {
            id: volumeSign
            x: Theme.space.md
            anchors.verticalCenter: parent.verticalCenter
            size: 40
            name: root.volume > 0 ? "volume" : "mute"
        }

        Slide {
            anchors.left: volumeSign.right
            anchors.leftMargin: 28
            anchors.right: volumeLabel.left
            anchors.rightMargin: 28
            anchors.verticalCenter: parent.verticalCenter
            share: root.volume
            onMovedTo: share => root.setVolume(share)
        }

        TypeText {
            id: volumeLabel
            objectName: "playerVolumeText"
            anchors.right: parent.right
            anchors.rightMargin: Theme.space.md
            anchors.verticalCenter: parent.verticalCenter
            width: 72
            horizontalAlignment: Text.AlignRight
            text: Math.round(root.volume * 100) + "%"
            typeRole: Theme.text.monoSm
        }
    }

    /** A remote has a key for it. */
    FocusButton {
        id: pointerBackControl
        objectName: "playerPointerBack"
        x: Theme.safeArea.horizontal - horizontalPadding
        y: Math.round((Theme.safeArea.vertical - height) / 2)
        height: 48
        horizontalPadding: Theme.space.sm
        activeFocusOnTab: false
        visible: !root.failed && root.choices.length === 0 && pointerRests.running && (root.consoleOpen || root.discMenuVisible || root.opening)
        text: "Back"
        icon: "chevron-left"
        variant: "ghost"
        onActivated: root.requestLeave()
    }

    FilmFailure {
        id: failureItem
        objectName: "playerFailure"
        anchors.fill: parent
        visible: root.failed
        enabled: visible
        heading: "This film does not play"
        message: root.errorMessage
        onActionRequested: root.retryRequested()
        onBackRequested: root.requestLeave()
    }
}
