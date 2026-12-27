import QtQuick
import QtQuick.Window
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Screens
import Baander.Typography

/**
 * Desktop video playback surface. Bound to the shared AppController's VideoPlaybackEngine,
 * VideoPlayerSession and DiscMenuClient, it renders the player chrome and all controls:
 * play/pause, the timeline, volume, fullscreen, chapters, track and subtitle settings, the resume
 * notice, Skip Intro, Up Next countdown, disc menus, waiting and error/retry.
 *
 * Inside the app's window the picture is drawn here, below the controls. In full screen it may lie in
 * a window of mpv's own instead: a compositor gives a client no way to lay these controls over such a
 * window unless it fills the screen, so Main.qml then moves this item to a surface above it.
 */
FocusScope {
    id: root
    objectName: "desktopVideoPlayerOverlay"

    property var controller: typeof appController !== "undefined" ? appController : null
    property var engine: root.controller && root.controller.videoEngine !== undefined
        ? root.controller.videoEngine : null
    property var session: root.controller && root.controller.videoSession !== undefined
        ? root.controller.videoSession : null
    property var discMenu: root.controller && root.controller.discMenu !== undefined
        ? root.controller.discMenu : null
    property bool active: root.controller ? root.controller.playerOpen === true : false
    property bool chromeVisible: true
    property bool fullscreen: false
    /** In full screen the pointer goes with the controls, and comes back with them. */
    readonly property bool pointerHidden: root.active && root.fullscreen && !root.chromeVisible && !root.hasError && !root.discMenuVisible
    /** The open side panel: settings, chapters, party, or empty for none. */
    property string panel: ""
    /** The look of text subtitles on this device: small, normal or large, and a dark box behind them. */
    property string subtitleSize: "normal"
    property bool subtitleBackground: true
    property int chromeAutoHideMs: 3000
    property real fallbackVolume: 1.0
    property real previousVolume: 1.0
    property real seekStepSeconds: 10
    property real volumeStep: 0.05

    readonly property string engineState: root.engine && root.engine.state !== undefined
        ? String(root.engine.state) : ""
    readonly property string sessionState: root.session && root.session.state !== undefined
        ? String(root.session.state) : ""
    readonly property string title: {
        if (root.controller && root.controller.playerTitle !== undefined
                && String(root.controller.playerTitle).length > 0) {
            return String(root.controller.playerTitle);
        }
        if (root.engine && root.engine.title !== undefined && String(root.engine.title).length > 0) {
            return String(root.engine.title);
        }
        if (root.session && root.session.title !== undefined) return String(root.session.title);
        return "Video";
    }
    readonly property string videoError: root.controller && root.controller.videoError !== undefined
        ? String(root.controller.videoError) : ""
    readonly property string errorMessage: {
        if (root.videoError.length > 0) return root.videoError;
        if (root.engine && root.engine.errorMessage && String(root.engine.errorMessage).length > 0) {
            return String(root.engine.errorMessage);
        }
        if (root.sessionState === "error" && root.session.errorMessage) {
            return String(root.session.errorMessage);
        }
        return "";
    }
    /** What went wrong, or happened in the party, beside a title that keeps playing. */
    readonly property string playbackNotice: {
        if (root.discMenu !== null && root.discMenu.lostDuringTitle === true) {
            return "The disc menu stopped working. Close the player, then open the disc menu again.";
        }
        // The party's goes again after a moment, and the session's can stay for the whole title.
        if (partyControls.notice.length > 0) return partyControls.notice;
        return root.session && root.session.notice !== undefined ? String(root.session.notice) : "";
    }
    readonly property string creditWarning: root.controller && root.controller.playbackCreditWarning !== undefined
        ? String(root.controller.playbackCreditWarning) : ""
    readonly property string informationLine: root.engine && root.engine.informationLine !== undefined
        ? String(root.engine.informationLine) : ""
    readonly property real position: root.engine && isFinite(Number(root.engine.position))
        ? Math.max(0, Number(root.engine.position)) : 0
    readonly property real duration: root.engine && isFinite(Number(root.engine.duration))
        ? Math.max(0, Number(root.engine.duration)) : 0
    readonly property bool controlsShown: root.chromeVisible && !root.hasError && !root.discMenuVisible
    /** What the controls show. It stands still while they are hidden, because each change has the window drawn again. */
    property real shownPosition: 0

    Binding on shownPosition {
        when: root.controlsShown
        restoreMode: Binding.RestoreNone
        value: root.position
    }

    readonly property real progressFraction: root.duration > 0
        ? Math.max(0, Math.min(1, root.position / root.duration)) : 0
    readonly property bool paused: root.engine && typeof root.engine.paused === "boolean"
        ? root.engine.paused : (root.engineState === "paused")
    readonly property bool playing: !root.paused && (root.engineState === "playing"
        || (root.engine && root.engine.paused === false))
    readonly property real volume: root.engine && typeof root.engine.volume === "number"
        && isFinite(root.engine.volume) ? Math.max(0, Math.min(1, root.engine.volume))
        : root.fallbackVolume
    readonly property bool muted: root.volume <= 0.0001
    readonly property var waiting: root.active && root.engine && root.engine.waiting ? root.engine.waiting : ({})
    readonly property bool loading: root.errorMessage.length === 0 && !root.discMenuVisible
        && root.waiting.cause !== undefined
    readonly property real bufferedUntil: root.engine && isFinite(Number(root.engine.bufferedUntil))
        ? Number(root.engine.bufferedUntil) : 0
    readonly property var chapters: root.session && root.session.chapters ? root.session.chapters : []
    readonly property var timelinePreview: root.session && root.session.timelinePreview
        ? root.session.timelinePreview : ({})
    readonly property string informationState: root.session && root.session.informationState !== undefined
        ? String(root.session.informationState) : ""
    readonly property var currentChapter: timelineItem.chapterAt(root.position)
    readonly property real resumedAt: root.session && isFinite(Number(root.session.resumedAt))
        ? Number(root.session.resumedAt) : 0
    readonly property int subtitleOffsetMs: root.engine && root.engine.subtitleOffsetMs !== undefined
        ? Number(root.engine.subtitleOffsetMs) : 0
    readonly property int audioOffsetMs: root.engine && root.engine.audioOffsetMs !== undefined
        ? Number(root.engine.audioOffsetMs) : 0
    /** Whether the player draws the chosen subtitle itself; image and styled tracks bring their own look. */
    readonly property bool subtitleAppearanceAvailable: {
        const tracks = root.session && root.session.subtitleTracks ? root.session.subtitleTracks : [];
        const track = tracks.find(function(entry) { return String(entry.key) === root.selectedSubtitleKey; });
        return track !== undefined && track.isText !== false
            && ["ass", "ssa"].indexOf(String(track.codec || "").toLowerCase()) < 0;
    }
    readonly property bool skipIntroVisible: root.session
        && root.session.skipIntroVisible === true
    readonly property bool countdownVisible: root.session
        && root.session.countdownVisible === true
    readonly property int countdownSeconds: root.session
        && root.session.countdownSeconds !== undefined ? Number(root.session.countdownSeconds) : 0
    readonly property string nextEpisodeTitle: root.session && root.session.nextEpisodeTitle !== undefined
        ? String(root.session.nextEpisodeTitle) : ""
    readonly property string selectedAudioKey: {
        if (root.session && root.session.selectedAudioKey !== undefined) {
            return String(root.session.selectedAudioKey);
        }
        return root.deriveEngineTrack("audio", "");
    }
    readonly property string selectedSubtitleKey: {
        if (root.session && root.session.selectedSubtitleKey !== undefined) {
            return String(root.session.selectedSubtitleKey);
        }
        return root.deriveEngineTrack("sub", "off");
    }
    readonly property bool discMenuVisible: root.discMenu !== null
        && root.discMenu.overlayVisible === true && root.discMenu.lostDuringTitle !== true
    readonly property bool discMenuAccepting: root.discMenu !== null
        && root.discMenu.accepting === true
    readonly property bool discTitlePlaying: root.discMenu !== null
        && root.discMenu.titlePlaying === true
    readonly property bool localFilePlaying: root.session !== null && root.session.playsLocalFile === true
    readonly property bool hasError: root.errorMessage.length > 0
    readonly property var audioOptions: root.buildAudioOptions()
    readonly property var subtitleOptions: root.buildSubtitleOptions()
    readonly property string selectedQualityKey: {
        if (root.session && root.session.selectedQualityKey !== undefined) {
            return String(root.session.selectedQualityKey);
        }
        if (root.engine && root.engine.qualityTier !== undefined
                && String(root.engine.qualityTier).length > 0) {
            return String(root.engine.qualityTier);
        }
        return "auto";
    }
    readonly property string qualityMessage: root.session && root.session.qualityMessage !== undefined
        ? String(root.session.qualityMessage) : ""
    readonly property string deliveryKind: root.session && root.session.deliveryKind !== undefined
        ? String(root.session.deliveryKind)
        : (root.engine && root.engine.deliveryKind !== undefined ? String(root.engine.deliveryKind) : "")
    readonly property string streamModeLabel: root.session && root.session.deliveryLabel
        ? String(root.session.deliveryLabel) : ""
    readonly property string streamModeVariant: {
        switch (root.deliveryKind) {
        case "original":
        case "copy": return "success"
        case "encoded": return "warning"
        case "cached": return "info"
        default: return "default"
        }
    }
    readonly property var qualityOptions: root.buildQualityOptions()
    readonly property var repeatingKeys: ["left", "right", "up", "down", "volumeUp", "volumeDown"]
    /** Enough for each message of the client. The server's own can be of any length. */
    readonly property int noticeLines: 3
    readonly property string positionText: root.formatTime(root.shownPosition)
    readonly property string durationText: root.formatTime(root.duration)
    readonly property string volumeText: "Volume " + Math.round(root.volume * 100) + "%"
    readonly property string countdownHeadline: root.nextEpisodeTitle.length > 0
        ? "Up next: " + Typography.isolated(root.nextEpisodeTitle) : "Up next"
    readonly property string countdownRemainingText: "Starts in " + root.countdownSeconds + "s"
    /** The control that holds the focus, or null while the keys are the film's. */
    readonly property Item focusedControl: {
        const item = root.Window.activeFocusItem;
        return DesktopKeys.holds(chromeLayerItem, item) || DesktopKeys.holds(countdownCardItem, item) ? item : null;
    }
    /** A key has reached one of the controls, so they stay. */
    readonly property bool controlReached: root.focusedControl !== null && DesktopKeys.keyboard

    readonly property alias titleText: titleLabel
    readonly property alias positionTextLabel: positionLabel
    readonly property alias durationTextLabel: durationLabel
    readonly property alias remainingText: remainingLabel
    readonly property alias controlsBar: consoleBar
    readonly property alias timeline: timelineItem
    readonly property alias seekSlider: timelineItem.slider
    readonly property alias chapterText: chapterLabel
    readonly property alias resumeNotice: resumeRow
    readonly property alias resumeText: resumeLabel
    readonly property alias startOverButton: startOverControl
    readonly property alias dismissResumeButton: dismissResumeControl
    readonly property alias volumeSlider: volumeSliderItem
    readonly property alias playPauseButton: playPauseControl
    readonly property alias backButton: backControl
    readonly property alias muteButton: muteControl
    readonly property alias volumeTextLabel: volumeLabel
    readonly property alias fullscreenButton: fullscreenControl
    readonly property alias chaptersButton: chaptersControl
    readonly property alias settingsButton: settingsControl
    readonly property alias sidePanel: sidePanelItem
    readonly property alias settingsPanel: settingsItem
    readonly property alias chaptersPanel: chaptersItem
    readonly property alias informationRetryButton: informationRetryControl
    readonly property alias qualityNoticeText: qualityNoticeLabel
    readonly property alias playbackNoticeText: playbackNoticeLabel
    readonly property alias discMenuButton: discMenuControl
    readonly property alias partyControls: partyControls
    readonly property alias discPopupButton: discPopupControl
    readonly property alias streamModeBadge: streamModeBadgeItem
    readonly property alias skipIntroButton: skipIntroControl
    readonly property alias countdownCard: countdownCardItem
    readonly property alias countdownCancelButton: countdownCancelControl
    readonly property alias countdownTitleText: countdownTitleLabel
    readonly property alias countdownSecondsText: countdownSecondsLabel
    readonly property alias creditWarningText: creditWarningLabel
    readonly property alias infoText: infoLine
    readonly property alias chromeLayer: chromeLayerItem
    readonly property alias waitingScreen: waitingItem
    readonly property alias errorPanel: errorPanelItem
    readonly property alias errorText: errorLabel
    readonly property alias errorScroller: errorScroller
    readonly property alias retryButton: retryControl
    readonly property alias errorBackButton: errorBackControl
    readonly property alias discMenuOverlay: discOverlay

    signal closeRequested()
    signal retryRequested()
    /** The owner of the windows moves the player between them. */
    signal fullscreenRequested()

    anchors.fill: parent
    visible: root.active
    enabled: root.active
    focus: root.active
    z: 1400

    onActiveChanged: {
        if (root.active) {
            root.chromeVisible = true;
            root.noteActivity();
            root.applySubtitleAppearance();
            Qt.callLater(root.takeKeys);
        } else {
            chromeHideTimer.stop();
            root.panel = "";
            // The engine also plays for the TV shell, whose subtitles keep the player's own look.
            if (root.engine && typeof root.engine.resetSubtitleAppearance === "function") {
                root.engine.resetSubtitleAppearance();
            }
        }
    }
    // Which may come with another window. Space then pauses, whichever button was clicked last.
    onFullscreenChanged: Qt.callLater(root.takeKeys)
    onEngineChanged: root.applySubtitleAppearance()
    onSubtitleSizeChanged: root.applySubtitleAppearance()
    onSubtitleBackgroundChanged: root.applySubtitleAppearance()
    // Focusing this scope would give the focus back to the closed panel while the panel holds it.
    onPanelChanged: if (root.panel.length === 0) sidePanelItem.focus = false
    onLoadingChanged: Qt.callLater(root.scheduleChromeHide)
    onHasErrorChanged: {
        if (root.hasError) root.panel = "";
        playerMenu.close();
        Qt.callLater(root.takeKeys);
    }
    onFocusedControlChanged: Qt.callLater(root.leaveClickedControl)
    onControlReachedChanged: root.scheduleChromeHide()
    onChromeAutoHideMsChanged: Qt.callLater(root.scheduleChromeHide)
    onPlayingChanged: Qt.callLater(root.scheduleChromeHide)
    onPausedChanged: {
        if (root.paused && root.active && !root.discMenuVisible) root.chromeVisible = true;
        Qt.callLater(root.scheduleChromeHide);
    }
    onDiscMenuVisibleChanged: {
        playerMenu.close();
        if (root.active) root.focusInitial();
        if (root.discMenuVisible) {
            chromeHideTimer.stop();
            root.panel = "";
        } else {
            root.noteActivity();
        }
    }
    onPlaybackNoticeChanged: {
        if (root.playbackNotice.length > 0) root.chromeVisible = true;
        Qt.callLater(root.scheduleChromeHide);
    }
    onSkipIntroVisibleChanged: {
        if (root.skipIntroVisible) root.chromeVisible = true;
        Qt.callLater(root.scheduleChromeHide);
    }
    onCountdownVisibleChanged: {
        if (root.countdownVisible) root.chromeVisible = true;
        Qt.callLater(root.scheduleChromeHide);
    }

    Timer {
        id: chromeHideTimer
        interval: root.chromeAutoHideMs
        repeat: false
        onTriggered: {
            if (root.chromeCanAutoHide()) root.chromeVisible = false;
        }
    }

    HoverHandler {
        id: pointerActivity
        property real lastX: NaN
        property real lastY: NaN
        // The point falls back to the origin while the pointer counts as outside.
        onPointChanged: if (hovered) pointerActivity.moveTo(point.position.x, point.position.y)

        /** Hiding the controls under a resting pointer sends hover events too, at the same place. */
        function moveTo(x, y) {
            if (Math.abs(x - lastX) < 0.5 && Math.abs(y - lastY) < 0.5) return;
            lastX = x;
            lastY = y;
            root.noteActivity();
        }
    }

    MouseArea {
        id: backgroundActivity
        objectName: "playerPointerArea"
        anchors.fill: parent
        z: -1
        hoverEnabled: true
        /** A disc menu points and clicks for itself, and an error covers the picture. */
        readonly property bool open: !root.discMenuVisible && !root.hasError
        enabled: open
        cursorShape: root.pointerHidden ? Qt.BlankCursor : Qt.ArrowCursor
        acceptedButtons: Qt.NoButton
        /** How far the wheel has turned towards the next step, in eighths of a degree. */
        property real turned: 0
        onPositionChanged: function(mouse) { pointerActivity.moveTo(mouse.x, mouse.y); }
        onWheel: function(wheel) {
            if (turned * wheel.angleDelta.y < 0) turned = 0;
            turned += wheel.angleDelta.y;
            // A notch of a wheel is 120; a touchpad sends many small turns.
            const steps = Math.trunc(turned / 120);
            if (steps === 0) return;
            turned -= steps * 120;
            root.adjustVolume(steps * root.volumeStep);
            root.noteActivity();
        }

        // Pointer handlers count the clicks on their own item only: the first of two may have closed a panel that lay here.
        TapHandler {
            enabled: backgroundActivity.open
            onPressedChanged: if (pressed) root.noteActivity()
            onTapped: root.focusInitial()
            onDoubleTapped: root.fullscreenRequested()
        }

        TapHandler {
            enabled: backgroundActivity.open
            acceptedButtons: Qt.RightButton
            // A finger has no button to tell it by.
            acceptedDevices: PointerDevice.AllDevices & ~PointerDevice.TouchScreen
            onTapped: function(point) { root.openMenu(point.position.x, point.position.y); }
        }
    }

    /** Keeps the mouse on a bar or card from the picture behind it. */
    component PictureCover: MouseArea {
        anchors.fill: parent
        cursorShape: backgroundActivity.cursorShape
        acceptedButtons: Qt.AllButtons
        onWheel: function(wheel) { wheel.accepted = true; }
    }

    TabFence {
        scope: root
        active: root.active
    }

    Component.onCompleted: {
        if (root.active) {
            root.focusInitial();
            root.noteActivity();
        }
    }

    /** The keys are the player's again, not a button's. An error covers the film, so Retry has them. */
    function focusInitial() {
        (root.hasError && !root.discMenuVisible ? retryControl : keyboard).forceActiveFocus();
    }

    function takeKeys() {
        if (root.active) root.focusInitial();
    }

    /** After a click Space pauses and the controls hide, whichever button it was. */
    function leaveClickedControl() {
        if (root.focusedControl !== null && !DesktopKeys.keyboard
                && !DesktopKeys.holds(sidePanelItem, root.focusedControl)) root.focusInitial();
    }

    // A button such as Skip Intro goes once it is pressed. In a panel the focus stays for the next Tab.
    Connections {
        target: root.focusedControl
        function onVisibleChanged() {
            if (root.active && !root.focusedControl.visible && !sidePanelItem.activeFocus) root.focusInitial();
        }
    }

    Item {
        id: keyboard
        focus: true
    }

    function chromeCanAutoHide() {
        return root.active && root.chromeVisible && root.playing && !root.paused
            && !root.hasError && !root.loading && !root.discMenuVisible && root.panel.length === 0
            && !timelineItem.slider.pressed && !destinationControl.menu.opened
            && !playerMenu.opened && !root.controlReached;
    }

    function scheduleChromeHide() {
        chromeHideTimer.stop();
        if (root.chromeCanAutoHide()) chromeHideTimer.restart();
    }

    function noteActivity() {
        if (!root.active || root.discMenuVisible) return;
        if (!root.chromeVisible) root.chromeVisible = true;
        root.scheduleChromeHide();
    }

    function showChrome() {
        root.noteActivity();
    }

    function formatTime(seconds) {
        if (typeof seconds !== "number" || !isFinite(seconds) || seconds < 0) return "0:00";
        const total = Math.floor(seconds);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const pad = value => value < 10 ? "0" + value : String(value);
        if (hours > 0) return hours + ":" + pad(minutes) + ":" + pad(secs);
        return minutes + ":" + pad(secs);
    }

    function deriveEngineTrack(type, fallback) {
        const tracks = root.engine && root.engine.tracks ? root.engine.tracks : [];
        for (let i = 0; i < tracks.length; ++i) {
            const track = tracks[i];
            if (!track || String(track.type || "") !== type) continue;
            if (track.selected === true || track.default === true) {
                return String(track.streamIndex !== undefined ? track.streamIndex : track.id);
            }
        }
        return fallback;
    }

    function engineTracksFor(type) {
        const source = root.engine && root.engine.tracks ? root.engine.tracks : [];
        const out = [];
        for (let i = 0; i < source.length; ++i) {
            const track = source[i];
            if (!track || String(track.type || "") !== type) continue;
            out.push(track);
        }
        return out;
    }

    function buildAudioOptions() {
        const out = [];
        if (root.session && root.session.audioTracks !== undefined) {
            const list = root.session.audioTracks || [];
            for (let i = 0; i < list.length; ++i) {
                const track = list[i];
                if (!track || !track.key) continue;
                out.push({
                    value: String(track.key),
                    label: String(track.label || track.title || track.language || track.key)
                });
            }
        } else {
            const list = root.engineTracksFor("audio");
            for (let i = 0; i < list.length; ++i) {
                const key = String(list[i].streamIndex !== undefined ? list[i].streamIndex : list[i].id);
                out.push({
                    value: key,
                    label: String(list[i].title || list[i].language || key)
                });
            }
        }
        return out;
    }

    function buildSubtitleOptions() {
        const out = [{ value: "off", label: "Off" }];
        if (root.session && root.session.subtitleTracks !== undefined) {
            const list = root.session.subtitleTracks || [];
            for (let i = 0; i < list.length; ++i) {
                const track = list[i];
                if (!track || !track.key) continue;
                out.push({
                    value: String(track.key),
                    label: String(track.label || track.title || track.language || track.key)
                });
            }
        } else {
            const list = root.engineTracksFor("sub");
            for (let i = 0; i < list.length; ++i) {
                const key = String(list[i].streamIndex !== undefined ? list[i].streamIndex : list[i].id);
                out.push({
                    value: key,
                    label: String(list[i].title || list[i].language || key)
                });
            }
        }
        return out;
    }

    function buildQualityOptions() {
        const options = root.session && root.session.qualityOptions ? root.session.qualityOptions : [];
        return options.map(function(option) { return { value: option.key, label: option.label }; });
    }

    function togglePlayPause() {
        if (!root.engine) return;
        if (typeof root.engine.togglePause === "function") root.engine.togglePause();
        else if (typeof root.engine.paused === "boolean") root.engine.paused = !root.engine.paused;
    }

    function seekTo(seconds) {
        const target = Math.max(0, Math.min(root.duration > 0 ? root.duration : Number.MAX_SAFE_INTEGER,
                                           Number(seconds)));
        if (!isFinite(target)) return;
        if (root.engine && typeof root.engine.seek === "function") root.engine.seek(target);
    }

    function seekBy(delta) {
        if (root.session && typeof root.session.seekRelative === "function") {
            root.session.seekRelative(delta);
            return;
        }
        if (root.engine && typeof root.engine.seekRelative === "function") {
            root.engine.seekRelative(delta);
            return;
        }
        root.seekTo(root.position + delta);
    }

    function setVolume(value) {
        const level = Math.max(0, Math.min(1, Number(value)));
        if (!isFinite(level)) return;
        root.fallbackVolume = level;
        if (root.engine) {
            if (typeof root.engine.setVolume === "function") root.engine.setVolume(level);
            else if (typeof root.engine.volume === "number") root.engine.volume = level;
        }
    }

    function toggleMute() {
        if (root.muted) root.setVolume(root.previousVolume > 0 ? root.previousVolume : 1.0);
        else {
            root.previousVolume = root.volume > 0 ? root.volume : 1.0;
            root.setVolume(0);
        }
    }

    function adjustVolume(delta) {
        root.setVolume(root.volume + delta);
    }

    function chooseAudioKey(key) {
        if (!key) return;
        if (root.session && typeof root.session.selectAudioTrack === "function") {
            root.session.selectAudioTrack(String(key));
            return;
        }
        if (root.engine && typeof root.engine.selectAudioTrack === "function") {
            const number = Number(key);
            if (isFinite(number)) root.engine.selectAudioTrack(number);
        }
    }

    function chooseSubtitleKey(key) {
        const value = String(key || "off");
        if (root.session && typeof root.session.selectSubtitleTrack === "function") {
            root.session.selectSubtitleTrack(value);
            return;
        }
        if (root.engine && typeof root.engine.selectSubtitleTrack === "function") {
            const number = value === "off" ? -1 : Number(value);
            if (isFinite(number)) root.engine.selectSubtitleTrack(number, value === "off" ? "" : value);
        }
    }

    function chooseQualityKey(key) {
        const value = String(key || "auto");
        if (root.session && typeof root.session.selectQuality === "function") {
            root.session.selectQuality(value);
            return;
        }
        if (root.engine && typeof root.engine.selectQualityTier === "function") {
            root.engine.selectQualityTier(value === "auto" ? "" : value);
        }
    }

    function setSubtitleOffset(milliseconds) {
        if (root.session && typeof root.session.setSubtitleOffset === "function") {
            root.session.setSubtitleOffset(milliseconds);
        }
    }

    function setAudioOffset(milliseconds) {
        if (root.session && typeof root.session.setAudioOffset === "function") {
            root.session.setAudioOffset(milliseconds);
        }
    }

    function applySubtitleAppearance() {
        if (!root.active || !root.engine || typeof root.engine.setSubtitleAppearance !== "function") return;
        root.engine.setSubtitleAppearance(root.subtitleSize, root.subtitleBackground);
    }

    function togglePanel(name) {
        if (root.panel === name) {
            root.closePanel();
            return;
        }
        root.openPanel(name);
    }

    function openPanel(name) {
        root.panel = name;
        root.noteActivity();
        sidePanelItem.takeFocus();
        if (name === "chapters") Qt.callLater(root.revealChapter);
    }

    /** The film can be far into a long list. */
    function revealChapter() {
        const row = chaptersItem.chapterButtons.itemAt(chaptersItem.currentIndex);
        if (root.panel !== "chapters" || row === null) return;
        // The rows get their places with the next frame otherwise.
        chaptersItem.forceLayout();
        sidePanelItem.reveal(row);
    }

    function closePanel() {
        root.panel = "";
        root.focusInitial();
        root.noteActivity();
    }

    /** Opens the menu of the main actions at a point of the player. */
    function openMenu(x, y) {
        if (!backgroundActivity.open) return;
        root.noteActivity();
        playerMenu.showAt(x, y);
    }

    function runMenuEntry(id) {
        if (id === "play") root.togglePlayPause();
        else if (id === "fullscreen") root.fullscreenRequested();
        else if (id === "close") root.close();
        else root.openPanel(id);
    }

    /** The menu's part of the keys that arrive through mpv; the others reach the menu itself. */
    function handleMenuKey(name) {
        if (!playerMenu.opened) return false;
        if (name === "up" || name === "down") playerMenu.moveActive(name === "up" ? -1 : 1);
        else if (name === "enter" || name === "space") playerMenu.triggerIndex(playerMenu.listView.currentIndex);
        else if (name === "escape" || name === "back" || name === "menu") playerMenu.close();
        else return false;
        return true;
    }

    function chooseChapter(start) {
        root.seekTo(start);
        root.closePanel();
    }

    function startOver() {
        if (root.session && typeof root.session.startOver === "function") root.session.startOver();
    }

    function dismissResumeNotice() {
        if (root.session && typeof root.session.dismissResumeNotice === "function") {
            root.session.dismissResumeNotice();
        }
    }

    function activateSkipIntro() {
        if (root.session && typeof root.session.skipIntro === "function") root.session.skipIntro();
    }

    function cancelCountdown() {
        if (root.session && typeof root.session.cancelCountdown === "function") {
            root.session.cancelCountdown();
        }
    }

    function close() {
        if (root.controller && typeof root.controller.requestLeavePlayer === "function") {
            root.controller.requestLeavePlayer();
            return;
        }
        root.closeRequested();
    }

    function retry() {
        if (root.controller && typeof root.controller.retryVideoPlayback === "function") {
            root.controller.retryVideoPlayback();
            return;
        }
        root.retryRequested();
    }

    function returnToDiscMenu() {
        if (!root.discTitlePlaying || !root.discMenu
                || typeof root.discMenu.returnToMenu !== "function") return false;
        return root.discMenu.returnToMenu(Math.max(0, root.position)) === true;
    }

    function toggleDiscPopup() {
        if (!root.discTitlePlaying || !root.discMenu
                || typeof root.discMenu.togglePopup !== "function") return false;
        return root.discMenu.togglePopup(Math.max(0, root.position)) === true;
    }

    function playDiscFeature() {
        if (root.controller && typeof root.controller.playDiscFeature === "function") {
            root.controller.playDiscFeature();
        }
    }

    function handleDiscMenuKey(name) {
        if (!root.discMenuVisible || root.discMenu === null) return false;
        if (name === "escape" || name === "back") {
            if (discOverlay.popupOpen) {
                discOverlay.close();
                return true;
            }
            if (root.discTitlePlaying && root.returnToDiscMenu()) return true;
            if (root.fullscreen) {
                root.fullscreenRequested();
                return true;
            }
            if (typeof root.discMenu.close === "function") root.discMenu.close();
            root.close();
            return true;
        }
        if (root.discMenuAccepting && typeof root.discMenu.key === "function") {
            if (name === "enter" || name === "ok" || name === "space") {
                root.discMenu.key("enter");
                return true;
            }
            if (name === "up" || name === "down" || name === "left" || name === "right") {
                root.discMenu.key(name);
                return true;
            }
        }
        return true;
    }

    function handleKey(name) {
        if (root.handleMenuKey(name)) return true;
        if (name === "volumeUp") { root.adjustVolume(root.volumeStep); root.noteActivity(); return true; }
        if (name === "volumeDown") { root.adjustVolume(-root.volumeStep); root.noteActivity(); return true; }
        // Tab comes by name only from mpv's window, whose controls are in another one.
        if (name === "pointer" || name === "tab") { root.noteActivity(); return true; }
        if (name === "f" || name === "f11") { root.fullscreenRequested(); root.noteActivity(); return true; }
        if (name === "m") { root.toggleMute(); root.noteActivity(); return true; }
        if (root.handleDiscMenuKey(name)) return true;
        if (name === "menu") { root.openMenu((root.width - playerMenu.baseWidth) / 2, root.height / 2); return true; }
        if (name === "space" || name === "k" || name === "playPause") { root.togglePlayPause(); root.noteActivity(); return true; }
        if (name === "mediaPlay") { if (root.paused) root.togglePlayPause(); root.noteActivity(); return true; }
        if (name === "mediaPause") { if (!root.paused) root.togglePlayPause(); root.noteActivity(); return true; }
        if (name === "escape" || name === "back") {
            if (destinationControl.menu.opened) {
                destinationControl.menu.close();
                return true;
            }
            if (settingsItem.closeChoice()) return true;
            if (root.panel.length > 0) root.closePanel();
            else if (countdownCardItem.visible) root.cancelCountdown();
            else if (root.controlReached) root.focusInitial();
            else if (root.fullscreen) root.fullscreenRequested();
            else root.close();
            return true;
        }
        if (name === "left") { root.seekBy(-root.seekStepSeconds); root.noteActivity(); return true; }
        if (name === "right") { root.seekBy(root.seekStepSeconds); root.noteActivity(); return true; }
        if (name === "up") { root.adjustVolume(root.volumeStep); root.noteActivity(); return true; }
        if (name === "down") { root.adjustVolume(-root.volumeStep); root.noteActivity(); return true; }
        return false;
    }

    function keyName(key) {
        if (key === Qt.Key_Left) return "left";
        if (key === Qt.Key_Right) return "right";
        if (key === Qt.Key_Up) return "up";
        if (key === Qt.Key_Down) return "down";
        if (key === Qt.Key_Return || key === Qt.Key_Enter) return "enter";
        if (key === Qt.Key_Escape || key === Qt.Key_Back || key === Qt.Key_Backspace) return "escape";
        if (key === Qt.Key_Space) return "space";
        if (key === Qt.Key_F) return "f";
        if (key === Qt.Key_F11) return "f11";
        if (key === Qt.Key_K) return "k";
        if (key === Qt.Key_M) return "m";
        if (key === Qt.Key_MediaTogglePlayPause) return "playPause";
        if (key === Qt.Key_MediaPlay) return "mediaPlay";
        if (key === Qt.Key_MediaPause) return "mediaPause";
        if (key === Qt.Key_VolumeUp) return "volumeUp";
        if (key === Qt.Key_VolumeDown) return "volumeDown";
        return "";
    }

    // The fence takes the key press itself, and hidden controls are no Tab stops, so they return before it.
    Keys.onShortcutOverride: function(event) {
        if (event.key === Qt.Key_Tab || event.key === Qt.Key_Backtab) root.noteActivity();
    }

    Keys.onPressed: function(event) {
        // The keys of the pages, where Up and Down alone scroll.
        if ((event.modifiers & ~Qt.KeypadModifier) === Qt.ControlModifier && (event.key === Qt.Key_Up || event.key === Qt.Key_Down)) {
            event.accepted = root.handleKey(event.key === Qt.Key_Up ? "volumeUp" : "volumeDown");
            return;
        }
        if (event.modifiers & (Qt.AltModifier | Qt.ControlModifier | Qt.MetaModifier)) return;
        // A long message covers the film, whose volume Up and Down would change.
        if (root.hasError && !root.discMenuVisible && DesktopKeys.scrolls(event, errorPanelItem)) {
            event.accepted = true;
            return;
        }
        const name = DesktopKeys.opensMenu(event) ? "menu" : root.keyName(event.key);
        // A key that is held down repeats many times a second, which skips and the volume can use.
        if (event.isAutoRepeat && name.length > 0 && root.repeatingKeys.indexOf(name) < 0) {
            event.accepted = true;
            return;
        }
        // Inside a panel the arrows, the letters and the menu key belong to its controls.
        if (sidePanelItem.activeFocus && ["", "space", "k", "m", "f", "left", "right", "up", "down", "menu"].indexOf(name) >= 0) {
            event.accepted = DesktopKeys.scrolls(event, sidePanelItem);
            return;
        }
        if (name.length > 0 && root.handleKey(name)) event.accepted = true;
    }

    Connections {
        target: root.engine
        // The TV shell plays with the same engine and handles these itself.
        enabled: root.engine !== null && root.active
        ignoreUnknownSignals: true
        function onClientMessage(name, args) {
            if (name !== "key" || !args || args.length === 0) return;
            root.handleKey(String(args[0]));
        }
        function onFinished() {
            if (root.discMenu && typeof root.discMenu.titleEnded === "function") {
                root.discMenu.titleEnded();
            }
        }
    }

    MpvVideoSurface {
        id: videoSurface
        objectName: "desktopPlayerVideoSurface"
        anchors.fill: parent
        z: -2
        engine: root.engine
        active: root.visible && root.engine && root.engine.usesRenderContext === true
        visible: active
    }

    Rectangle {
        anchors.fill: parent
        visible: root.hasError
        color: DesktopTheme.color.background
        opacity: 0.94
    }

    DesktopPlaybackWaiting {
        id: waitingItem
        objectName: "desktopPlayerWaitingScreen"
        anchors.fill: parent
        waiting: root.loading ? root.waiting : ({})
        preview: root.timelinePreview
        formatTime: root.formatTime
        topInset: root.controlsShown ? headerBar.height : 0
        bottomInset: root.controlsShown ? consoleBar.height : 0
    }

    Item {
        id: chromeLayerItem
        anchors.fill: parent
        z: 3
        visible: root.controlsShown

        Rectangle {
            id: headerBar
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            height: DesktopTheme.scaled(56)
            color: DesktopTheme.color.card

            PictureCover {}

            Rectangle {
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.bottom: parent.bottom
                height: 1
                color: DesktopTheme.color.border
            }

            RowLayout {
                anchors.fill: parent
                anchors.leftMargin: 16
                anchors.rightMargin: 16
                spacing: 10

                DesktopIconButton {
                    id: backControl
                    objectName: "desktopPlayerBackButton"
                    Layout.alignment: Qt.AlignVCenter
                    iconName: "close"
                    tooltip: "Back"
                    variant: "ghost"
                    size: "iconSm"
                    onClicked: root.close()
                }

                DesktopText {
                    id: titleLabel
                    objectName: "desktopPlayerTitle"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    Layout.alignment: Qt.AlignVCenter
                    text: root.title
                    typeRole: DesktopTheme.text.body
                    fontWeight: DesktopTheme.font.weightSemiBold
                    color: DesktopTheme.color.foreground
                    horizontalAlignment: Text.AlignLeft
                }

                Row {
                    id: resumeRow
                    objectName: "desktopPlayerResumeNotice"
                    Layout.alignment: Qt.AlignVCenter
                    visible: root.resumedAt > 0
                    spacing: DesktopTheme.space.sm

                    DesktopText {
                        id: resumeLabel
                        anchors.verticalCenter: parent.verticalCenter
                        text: "Resumed at " + root.formatTime(root.resumedAt)
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.foreground
                    }

                    DesktopButton {
                        id: startOverControl
                        objectName: "desktopPlayerStartOver"
                        anchors.verticalCenter: parent.verticalCenter
                        text: "Start Over"
                        variant: "ghost"
                        size: "sm"
                        onClicked: root.startOver()
                    }

                    DesktopIconButton {
                        id: dismissResumeControl
                        objectName: "desktopPlayerDismissResume"
                        anchors.verticalCenter: parent.verticalCenter
                        iconName: "close"
                        tooltip: "Dismiss resume notice"
                        variant: "ghost"
                        size: "iconXs"
                        onClicked: root.dismissResumeNotice()
                    }
                }
            }
        }

        Rectangle {
            id: consoleBar
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.bottom: parent.bottom
            height: consoleColumn.implicitHeight + 28
            color: DesktopTheme.color.card

            PictureCover {}

            Rectangle {
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.top: parent.top
                height: 1
                color: DesktopTheme.color.border
            }

            Column {
                id: consoleColumn
                x: 20
                y: 14
                width: parent.width - 40
                spacing: 10

                Item {
                    width: parent.width
                    height: visible ? skipRow.implicitHeight : 0
                    visible: root.skipIntroVisible || root.creditWarning.length > 0

                    RowLayout {
                        id: skipRow
                        width: parent.width
                        spacing: 12

                        DesktopButton {
                            id: skipIntroControl
                            objectName: "desktopPlayerSkipIntro"
                            Layout.alignment: Qt.AlignVCenter
                            visible: root.skipIntroVisible
                            text: "Skip Intro"
                            variant: "primary"
                            size: "sm"
                            onClicked: root.activateSkipIntro()
                        }

                        DesktopText {
                            id: creditWarningLabel
                            objectName: "desktopPlayerCreditWarning"
                            Layout.fillWidth: true
                            Layout.minimumWidth: 0
                            Layout.alignment: Qt.AlignVCenter
                            visible: text.length > 0
                            text: root.creditWarning
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.warning
                            fit: "wrap"
                            maxLines: root.noticeLines
                        }
                    }
                }

                DesktopText {
                    id: qualityNoticeLabel
                    objectName: "desktopPlayerQualityNotice"
                    width: parent.width
                    visible: text.length > 0
                    text: root.qualityMessage
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.warning
                    fit: "wrap"
                    maxLines: root.noticeLines
                }

                DesktopText {
                    id: playbackNoticeLabel
                    objectName: "desktopPlayerNotice"
                    width: parent.width
                    visible: text.length > 0
                    text: root.playbackNotice
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.warning
                    fit: "wrap"
                    maxLines: root.noticeLines
                }

                RowLayout {
                    id: readoutRow
                    width: parent.width
                    spacing: 8

                    DesktopText {
                        id: chapterLabel
                        objectName: "desktopPlayerChapter"
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: root.currentChapter !== null && root.currentChapter.title
                            ? String(root.currentChapter.title) : root.title
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        horizontalAlignment: Text.AlignLeft
                    }

                    DesktopText {
                        id: infoLine
                        objectName: "desktopPlayerInformation"
                        // The row gives an item its own width, also where that pushes the times out of the window.
                        Layout.maximumWidth: Math.max(0, Math.min(readoutRow.width * 0.4, readoutRow.width - timesRow.width
                            - (streamModeBadgeItem.visible ? streamModeBadgeItem.width + readoutRow.spacing : 0) - 2 * readoutRow.spacing))
                        Layout.alignment: Qt.AlignVCenter
                        visible: text.length > 0
                        text: root.informationLine
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        elide: Text.ElideRight
                    }

                    DesktopBadge {
                        id: streamModeBadgeItem
                        objectName: "desktopPlayerStreamMode"
                        Layout.alignment: Qt.AlignVCenter
                        visible: root.streamModeLabel.length > 0
                        text: root.streamModeLabel
                        variant: root.streamModeVariant
                    }

                    Row {
                        id: timesRow
                        Layout.alignment: Qt.AlignVCenter
                        spacing: 4

                        DesktopText {
                            id: positionLabel
                            anchors.verticalCenter: parent.verticalCenter
                            text: root.positionText
                            typeRole: DesktopTheme.text.timecode
                            color: DesktopTheme.color.foreground
                        }

                        DesktopText {
                            anchors.verticalCenter: parent.verticalCenter
                            visible: root.duration > 0
                            text: "/"
                            typeRole: DesktopTheme.text.timecode
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopText {
                            id: durationLabel
                            anchors.verticalCenter: parent.verticalCenter
                            visible: root.duration > 0
                            text: root.durationText
                            typeRole: DesktopTheme.text.timecode
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopText {
                            id: remainingLabel
                            anchors.verticalCenter: parent.verticalCenter
                            // The two times before it say the same.
                            visible: root.duration > 0 && root.width >= DesktopTheme.scaled(780)
                            text: " · −" + root.formatTime(Math.max(0, root.duration - root.shownPosition)) + " remaining"
                            typeRole: DesktopTheme.text.timecode
                            color: DesktopTheme.color.mutedForeground
                        }
                    }
                }

                DesktopVideoTimeline {
                    id: timelineItem
                    objectName: "desktopPlayerProgress"
                    width: parent.width
                    z: 1
                    position: root.shownPosition
                    duration: root.duration
                    bufferedUntil: root.bufferedUntil
                    chapters: root.chapters
                    preview: root.timelinePreview
                    formatTime: root.formatTime
                    enabled: !root.hasError
                    onSeekRequested: function(position) { root.seekTo(position); }
                }

                Item {
                    width: parent.width
                    height: DesktopTheme.scaled(40)

                    Row {
                        anchors.horizontalCenter: parent.horizontalCenter
                        anchors.verticalCenter: parent.verticalCenter
                        spacing: 10

                        DesktopIconButton {
                            id: seekBackControl
                            objectName: "desktopPlayerSeekBack"
                            anchors.verticalCenter: parent.verticalCenter
                            iconName: "rotate-ccw"
                            tooltip: "Back 10 seconds"
                            variant: "ghost"
                            size: "iconSm"
                            enabled: root.engine !== null && !root.hasError
                            onClicked: root.seekBy(-root.seekStepSeconds)
                        }

                        DesktopIconButton {
                            id: playPauseControl
                            objectName: "desktopPlayerPlayPause"
                            anchors.verticalCenter: parent.verticalCenter
                            iconName: root.playing ? "pause" : "play"
                            tooltip: root.playing ? "Pause" : "Play"
                            variant: "secondary"
                            size: "md"
                            enabled: root.engine !== null && !root.hasError
                            onClicked: root.togglePlayPause()
                        }

                        DesktopIconButton {
                            id: seekForwardControl
                            objectName: "desktopPlayerSeekForward"
                            anchors.verticalCenter: parent.verticalCenter
                            iconName: "chevron-right"
                            tooltip: "Forward 10 seconds"
                            variant: "ghost"
                            size: "iconSm"
                            enabled: root.engine !== null && !root.hasError
                            onClicked: root.seekBy(root.seekStepSeconds)
                        }

                        DesktopIconButton {
                            id: discPopupControl
                            objectName: "desktopPlayerDiscPopup"
                            visible: root.discTitlePlaying && root.discMenu.popupSupported === true
                            anchors.verticalCenter: parent.verticalCenter
                            iconName: "layers"
                            tooltip: "Pop-up menu"
                            variant: "ghost"
                            size: "iconSm"
                            onClicked: root.toggleDiscPopup()
                        }

                        DesktopIconButton {
                            id: discMenuControl
                            objectName: "desktopPlayerDiscMenu"
                            visible: root.discTitlePlaying
                            anchors.verticalCenter: parent.verticalCenter
                            iconName: "disc3"
                            tooltip: "Disc menu"
                            variant: "ghost"
                            size: "iconSm"
                            onClicked: root.returnToDiscMenu()
                        }

                        Item { width: 4; height: 1 }

                        DesktopIconButton {
                            id: muteControl
                            objectName: "desktopPlayerMute"
                            anchors.verticalCenter: parent.verticalCenter
                            iconName: root.muted ? "mute" : "volume"
                            tooltip: root.muted ? "Unmute" : "Mute"
                            variant: "ghost"
                            size: "iconSm"
                            onClicked: root.toggleMute()
                        }

                        DesktopSlider {
                            id: volumeSliderItem
                            objectName: "desktopPlayerVolume"
                            accessibleName: "Volume"
                            valueText: Math.round(root.volume * 100) + " percent"
                            anchors.verticalCenter: parent.verticalCenter
                            width: 84
                            height: 22
                            from: 0
                            to: 1
                            stepSize: 0.01
                            value: root.volume
                            onCommitted: function(value) { root.setVolume(value); }
                        }

                        DesktopText {
                            id: volumeLabel
                            objectName: "desktopPlayerVolumeText"
                            anchors.verticalCenter: parent.verticalCenter
                            width: DesktopTheme.scaled(80)
                            text: root.volumeText
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopPlaybackDestinationMenu {
                            id: destinationControl
                            objectName: "desktopPlayerDestination"
                            anchors.verticalCenter: parent.verticalCenter
                            size: "iconSm"
                            variant: "ghost"
                            session: root.controller && root.controller.playbackSession ? root.controller.playbackSession : null
                        }

                        Connections {
                            target: destinationControl.menu
                            function onClosed() { root.scheduleChromeHide(); }
                        }

                        PartyPlayerControls {
                            id: partyControls
                            anchors.verticalCenter: parent.verticalCenter
                            controller: root.controller
                            active: root.active
                            // A title that a disc menu started belongs to the disc.
                            offered: !root.discTitlePlaying && !root.discMenuVisible
                            session: root.session
                            position: root.position
                            panelOpen: root.panel === "party"
                            onEntered: root.openPanel("party")
                            onPanelRequested: root.togglePanel("party")
                            onCurrentChanged: if (current === null && root.panel === "party") root.closePanel()
                        }

                        DesktopIconButton {
                            id: fullscreenControl
                            objectName: "desktopPlayerFullscreen"
                            anchors.verticalCenter: parent.verticalCenter
                            iconName: "fullscreen"
                            tooltip: root.fullscreen ? "Exit full screen" : "Full screen"
                            variant: "ghost"
                            size: "iconSm"
                            onClicked: root.fullscreenRequested()
                        }

                        DesktopIconButton {
                            id: chaptersControl
                            objectName: "desktopPlayerChapters"
                            anchors.verticalCenter: parent.verticalCenter
                            iconName: "list"
                            tooltip: "Chapters"
                            variant: "ghost"
                            twoState: true
                            checked: root.panel === "chapters"
                            size: "iconSm"
                            onClicked: root.togglePanel("chapters")
                        }

                        DesktopIconButton {
                            id: settingsControl
                            objectName: "desktopPlayerSettings"
                            anchors.verticalCenter: parent.verticalCenter
                            iconName: "sliders-horizontal"
                            tooltip: "Settings"
                            variant: "ghost"
                            twoState: true
                            checked: root.panel === "settings"
                            size: "iconSm"
                            onClicked: root.togglePanel("settings")
                        }
                    }
                }
            }
        }

        DesktopPlayerPanel {
            id: sidePanelItem
            objectName: "desktopPlayerPanel"
            anchors.right: parent.right
            anchors.rightMargin: DesktopTheme.space.md
            anchors.bottom: consoleBar.top
            anchors.bottomMargin: DesktopTheme.space.sm
            maximumHeight: consoleBar.y - headerBar.height - 2 * DesktopTheme.space.sm
            visible: root.panel.length > 0
            title: root.panel === "chapters" ? "Chapters" : root.panel === "party" ? "Party" : "Settings"
            onCloseRequested: root.closePanel()

            DesktopPlayerSettings {
                id: settingsItem
                width: parent.width
                visible: root.panel === "settings"
                player: root
                onCloseRequested: root.closePanel()
            }

            DesktopPlayerChapters {
                id: chaptersItem
                width: parent.width
                visible: root.panel === "chapters"
                chapters: root.chapters
                position: root.position
                informationState: root.informationState
                formatTime: root.formatTime
                onChapterChosen: function(start) { root.chooseChapter(start); }
                onChaptersChanged: Qt.callLater(root.revealChapter)
            }

            // The panel of the party scrolls by itself, so it takes the height that the side panel leaves.
            Item {
                width: parent.width
                height: Math.max(0, sidePanelItem.maximumHeight - 80)
                visible: root.panel === "party"

                PartySessionPanel {
                    id: partyPanel
                    objectName: "desktopPlayerParty"
                    client: partyControls.client
                    controller: root.controller
                    sessionId: root.panel === "party" && partyControls.current !== null ? partyControls.current.publicId : ""
                    onSessionLeft: root.closePanel()
                    onEnded: root.closePanel()
                }
            }

            Row {
                visible: root.informationState === "failed" && root.panel !== "party"
                spacing: DesktopTheme.space.sm

                DesktopText {
                    anchors.verticalCenter: parent.verticalCenter
                    text: "Video information could not be loaded."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.popoverForeground
                }

                DesktopButton {
                    id: informationRetryControl
                    objectName: "desktopPlayerInformationRetry"
                    text: "Retry"
                    variant: "ghost"
                    size: "sm"
                    onClicked: {
                        if (root.session && typeof root.session.reloadInformation === "function") {
                            root.session.reloadInformation();
                        }
                    }
                }
            }
        }
    }

    Item {
        id: toastLayer
        objectName: "desktopPlayerToasts"
        anchors.fill: parent
        anchors.topMargin: headerBar.height
        z: 30
    }

    Item {
        id: tooltipLayer
        anchors.fill: parent
        z: 40
    }

    // The player covers those of the shell.
    Binding {
        target: DesktopToasts
        property: "layer"
        value: toastLayer
        when: root.active
    }

    Binding {
        target: DesktopTooltipLayer
        property: "host"
        value: tooltipLayer
        when: root.active
    }

    Rectangle {
        id: errorPanelItem
        objectName: "desktopPlayerErrorPanel"
        visible: root.hasError
        anchors.centerIn: parent
        width: Math.min(560, Math.max(0, root.width - 48))
        height: errorColumn.implicitHeight + 40
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        z: 20
        Accessible.role: Accessible.Dialog
        Accessible.name: errorTitle.text

        Column {
            id: errorColumn
            x: 20
            y: 20
            width: parent.width - 40
            spacing: 12

            DesktopText {
                id: errorTitle
                width: parent.width
                text: "This video could not be played"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.popoverForeground
                horizontalAlignment: Text.AlignHCenter
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            // A message of the server can be longer than the window, and Retry stays below it.
            DesktopScrollArea {
                id: errorScroller
                readonly property real room: root.height - 2 * DesktopTheme.space.lg - 2 * errorColumn.y
                    - errorTitle.height - errorButtons.height - 2 * errorColumn.spacing
                width: parent.width
                height: Math.min(errorLabel.height, Math.max(DesktopTheme.scaled(40), room))
                readable: true

                DesktopText {
                    id: errorLabel
                    objectName: "desktopPlayerErrorMessage"
                    width: errorScroller.availableWidth
                    text: root.errorMessage
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    horizontalAlignment: Text.AlignHCenter
                    fit: "wrap"
                }
            }

            Row {
                id: errorButtons
                anchors.horizontalCenter: parent.horizontalCenter
                spacing: 8

                DesktopButton {
                    id: retryControl
                    objectName: "desktopPlayerRetry"
                    text: "Retry"
                    variant: "primary"
                    onClicked: root.retry()
                }

                DesktopButton {
                    id: errorBackControl
                    objectName: "desktopPlayerErrorBack"
                    text: "Back"
                    variant: "secondary"
                    onClicked: root.close()
                }
            }
        }
    }

    Rectangle {
        id: countdownCardItem
        objectName: "desktopPlayerCountdown"
        visible: root.countdownVisible && !root.hasError && !root.discMenuVisible
        anchors.right: parent.right
        anchors.rightMargin: sidePanelItem.visible ? sidePanelItem.width + 2 * DesktopTheme.space.md : 20
        // Above the controls, however many messages they hold. Without the room for it the card covers them.
        y: root.controlsShown
            ? Math.max(headerBar.height + DesktopTheme.space.sm, consoleBar.y - DesktopTheme.space.sm - height)
            : root.height - 20 - height
        width: Math.min(320, Math.max(0, root.width - 40))
        height: countdownColumn.implicitHeight + 28
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        z: 15

        PictureCover {}

        Column {
            id: countdownColumn
            x: 14
            y: 14
            width: parent.width - 28
            spacing: 8

            DesktopText {
                id: countdownTitleLabel
                objectName: "desktopPlayerCountdownTitle"
                width: parent.width
                text: root.countdownHeadline
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.popoverForeground
                fit: "wrap"
                maxLines: 3
            }

            DesktopText {
                id: countdownSecondsLabel
                objectName: "desktopPlayerCountdownSeconds"
                width: parent.width
                text: root.countdownRemainingText
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopButton {
                id: countdownCancelControl
                objectName: "desktopPlayerCountdownCancel"
                text: "Cancel"
                variant: "secondary"
                size: "sm"
                onClicked: root.cancelCountdown()
            }
        }
    }

    DesktopMenu {
        id: playerMenu
        objectName: "desktopPlayerMenu"
        accessibleName: "Player menu"
        model: [
            { id: "play", label: root.playing ? "Pause" : "Play", icon: root.playing ? "pause" : "play",
              shortcut: "Space", enabled: root.engine !== null },
            { id: "fullscreen", label: fullscreenControl.tooltip, icon: "fullscreen", shortcut: "F" },
            { separator: true },
            { id: "settings", label: "Audio and subtitles", icon: "sliders-horizontal" }
        ].concat(root.chapters.length > 0 ? [{ id: "chapters", label: "Chapters", icon: "list" }] : [], [
            { separator: true },
            { id: "close", label: "Close", icon: "close" }
        ])
        onTriggered: function(id) { root.runMenuEntry(id); }
        onClosed: root.scheduleChromeHide()
    }

    // What appears without the focus. The controls hide and return with some of it, so none of it is their text.
    component Spoken: DesktopAnnouncement {
        item: root
        urgent: false
    }

    Spoken { text: root.errorMessage; urgent: true }
    Spoken { text: countdownCardItem.visible ? root.countdownHeadline + ". It starts by itself. Escape cancels it." : ""; urgent: true }
    Spoken { text: root.resumedAt > 0 ? resumeLabel.text : "" }
    Spoken { text: root.skipIntroVisible ? "Skip Intro is available." : "" }
    Spoken { text: root.playbackNotice }
    Spoken { text: root.qualityMessage }
    Spoken { text: root.creditWarning }

    DesktopDiscMenuOverlay {
        id: discOverlay
        objectName: "desktopDiscMenuOverlay"
        anchors.fill: parent
        client: root.discMenu
        title: root.title
        titleSeconds: root.position
        onCloseRequested: root.close()
        onPlayFeatureRequested: root.playDiscFeature()
    }
}
