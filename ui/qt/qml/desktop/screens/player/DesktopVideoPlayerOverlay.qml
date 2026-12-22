import QtQuick
import QtQuick.Window
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Screens

/**
 * Desktop video playback surface. Bound to the shared AppController's VideoPlaybackEngine,
 * VideoPlayerSession and DiscMenuClient, it renders the player chrome and all controls:
 * play/pause, seek, volume, fullscreen, audio/subtitle tracks, Skip Intro, Up Next countdown,
 * disc menus, loading and error/retry. The actual video is drawn by mpv's own output window;
 * this layer is the desktop counterpart of the TV PlayerScreen and stays at shell level so
 * playback persists across navigation.
 */
FocusScope {
    id: root
    objectName: "desktopVideoPlayerOverlay"

    property var controller: typeof appController !== "undefined" ? appController : null
    property var targetWindow: null
    property var engine: root.controller && root.controller.videoEngine !== undefined
        ? root.controller.videoEngine : null
    property var session: root.controller && root.controller.videoSession !== undefined
        ? root.controller.videoSession : null
    property var discMenu: root.controller && root.controller.discMenu !== undefined
        ? root.controller.discMenu : null
    property bool active: root.controller ? root.controller.playerOpen === true : false
    property bool chromeVisible: true
    property bool fullscreen: false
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
    /** What went wrong beside a title that keeps playing. */
    readonly property string playbackNotice: {
        if (root.discMenu !== null && root.discMenu.lostDuringTitle === true) {
            return "The disc menu stopped working. Close the player, then open the disc menu again.";
        }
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
    readonly property bool loading: root.errorMessage.length === 0 && !root.discMenuVisible
        && (root.engineState === "negotiating" || root.engineState === "loading"
            || root.sessionState === "loading" || root.sessionState === "opening")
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
    readonly property bool hasError: root.errorMessage.length > 0
    readonly property var audioOptions: root.buildAudioOptions()
    readonly property var subtitleOptions: root.buildSubtitleOptions()
    readonly property var qualityChoices: []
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
    readonly property bool qualitySourceAvailable: (root.session && root.session.sourceQualityAvailable !== undefined
        ? root.session.sourceQualityAvailable === true
        : (root.engine && root.engine.sourceQualityAvailable === true))
    readonly property string deliveryKind: root.session && root.session.deliveryKind !== undefined
        ? String(root.session.deliveryKind)
        : (root.engine && root.engine.deliveryKind !== undefined ? String(root.engine.deliveryKind) : "")
    readonly property string streamModeLabel: {
        switch (root.deliveryKind) {
        case "original": return "Direct play"
        case "copy": return "Direct stream"
        case "encoded": return "Transcoding"
        case "cached": return root.selectedQualityKey === "auto" || root.selectedQualityKey === "source"
            ? "Cached stream" : "Cached transcode"
        default: return ""
        }
    }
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
    readonly property string positionText: root.formatTime(root.position)
    readonly property string durationText: root.formatTime(root.duration)
    readonly property string volumeText: "Volume " + Math.round(root.volume * 100) + "%"
    readonly property string countdownHeadline: root.nextEpisodeTitle.length > 0
        ? "Up next: " + root.nextEpisodeTitle : "Up next"
    readonly property string countdownRemainingText: "Starts in " + root.countdownSeconds + "s"

    readonly property alias titleText: titleLabel
    readonly property alias positionTextLabel: positionLabel
    readonly property alias durationTextLabel: durationLabel
    readonly property alias progressBar: progressBarItem
    readonly property alias seekSlider: seekSliderItem
    readonly property alias volumeSlider: volumeSliderItem
    readonly property alias playPauseButton: playPauseControl
    readonly property alias backButton: backControl
    readonly property alias muteButton: muteControl
    readonly property alias volumeTextLabel: volumeLabel
    readonly property alias fullscreenButton: fullscreenControl
    readonly property alias audioCombo: audioComboItem
    readonly property alias subtitleCombo: subtitleComboItem
    readonly property alias qualityCombo: qualityComboItem
    readonly property alias qualityNoticeText: qualityNoticeLabel
    readonly property alias playbackNoticeText: playbackNoticeLabel
    readonly property alias discMenuButton: discMenuControl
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
    readonly property alias loadingIndicator: loadingColumn
    readonly property alias errorPanel: errorPanelItem
    readonly property alias errorText: errorLabel
    readonly property alias retryButton: retryControl
    readonly property alias errorBackButton: errorBackControl
    readonly property alias discMenuOverlay: discOverlay

    signal closeRequested()
    signal retryRequested()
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
            Qt.callLater(function() { if (root.active) root.focusInitial(); });
        } else {
            chromeHideTimer.stop();
        }
    }
    onChromeAutoHideMsChanged: Qt.callLater(root.scheduleChromeHide)
    onPlayingChanged: Qt.callLater(root.scheduleChromeHide)
    onPausedChanged: {
        if (root.paused && root.active && !root.discMenuVisible) root.chromeVisible = true;
        Qt.callLater(root.scheduleChromeHide);
    }
    onDiscMenuVisibleChanged: {
        if (root.discMenuVisible) {
            chromeHideTimer.stop();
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
        onPointChanged: {
            const x = point.position.x;
            const y = point.position.y;
            if (Math.abs(x - lastX) < 0.5 && Math.abs(y - lastY) < 0.5) return;
            lastX = x;
            lastY = y;
            root.noteActivity();
        }
    }

    MouseArea {
        id: backgroundActivity
        anchors.fill: parent
        z: -1
        hoverEnabled: true
        acceptedButtons: Qt.LeftButton
        onPositionChanged: root.noteActivity()
        onPressed: function(mouse) {
            root.noteActivity();
            mouse.accepted = false;
        }
    }

    Component.onCompleted: {
        if (root.active) {
            root.focusInitial();
            root.noteActivity();
        }
    }

    function focusInitial() {
        root.forceActiveFocus();
    }

    function chromeCanAutoHide() {
        return root.active && root.chromeVisible && root.playing && !root.paused
            && !root.hasError && !root.loading && !root.discMenuVisible
            && !(audioComboItem.popup && audioComboItem.popup.opened)
            && !(subtitleComboItem.popup && subtitleComboItem.popup.opened)
            && !(qualityComboItem.popup && qualityComboItem.popup.opened);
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
        const total = Math.round(seconds);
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
        const out = [{ value: "auto", label: "Auto" }];
        const source = root.session && root.session.qualityChoices !== undefined
            ? (root.session.qualityChoices || []) : (root.qualityChoices || []);
        const choices = [];
        for (let i = 0; i < source.length; ++i) {
            const choice = source[i];
            if (!choice || !choice.id) continue;
            const key = String(choice.id);
            if (key === "source" && !root.qualitySourceAvailable) continue;
            choices.push({
                value: key,
                baseLabel: String(choice.label || key),
                height: Number(choice.height || 0),
                width: Number(choice.width || 0)
            });
        }
        choices.sort(function(a, b) {
            const aSource = a.value === "source";
            const bSource = b.value === "source";
            if (aSource !== bSource) return aSource ? -1 : 1;
            if (a.height !== b.height) return b.height - a.height;
            if (a.width !== b.width) return b.width - a.width;
            return a.value < b.value ? -1 : (a.value > b.value ? 1 : 0);
        });
        for (let i = 0; i < choices.length; ++i) {
            const choice = choices[i];
            out.push({
                value: choice.value,
                label: choice.value === "source" ? choice.baseLabel : choice.baseLabel + " · Transcode"
            });
        }
        return out;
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

    function activateSkipIntro() {
        if (root.session && typeof root.session.skipIntro === "function") root.session.skipIntro();
    }

    function cancelCountdown() {
        if (root.session && typeof root.session.cancelCountdown === "function") {
            root.session.cancelCountdown();
        }
    }

    function toggleFullscreen() {
        // Main.qml owns the player window geometry and expands the top-layer player window
        // to the active screen; mutating the shell window here would raise the app shell
        // above mpv's fullscreen output and leave the controls at the old window size.
        root.fullscreenRequested();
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
        if (name === "volumeUp") { root.adjustVolume(root.volumeStep); root.noteActivity(); return true; }
        if (name === "volumeDown") { root.adjustVolume(-root.volumeStep); root.noteActivity(); return true; }
        if (root.handleDiscMenuKey(name)) return true;
        if (name === "space" || name === "playPause") { root.togglePlayPause(); root.noteActivity(); return true; }
        if (name === "mediaPlay") { if (root.paused) root.togglePlayPause(); root.noteActivity(); return true; }
        if (name === "mediaPause") { if (!root.paused) root.togglePlayPause(); root.noteActivity(); return true; }
        if (name === "escape" || name === "back") {
            root.close();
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
        if (key === Qt.Key_F) return "fullscreen";
        if (key === Qt.Key_M) return "mute";
        if (key === Qt.Key_MediaTogglePlayPause) return "playPause";
        if (key === Qt.Key_MediaPlay) return "mediaPlay";
        if (key === Qt.Key_MediaPause) return "mediaPause";
        if (key === Qt.Key_VolumeUp) return "volumeUp";
        if (key === Qt.Key_VolumeDown) return "volumeDown";
        return "";
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_F) {
            root.toggleFullscreen();
            root.noteActivity();
            event.accepted = true;
            return;
        }
        if (event.key === Qt.Key_M) {
            root.toggleMute();
            root.noteActivity();
            event.accepted = true;
            return;
        }
        const name = root.keyName(event.key);
        if (name.length > 0 && root.handleKey(name)) event.accepted = true;
    }

    Connections {
        target: root.engine
        enabled: root.engine !== null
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
        visible: root.loading || root.hasError
        color: DesktopTheme.color.background
        opacity: 0.94
    }

    Item {
        id: chromeLayerItem
        anchors.fill: parent
        z: 3
        visible: root.chromeVisible && !root.hasError && !root.loading && !root.discMenuVisible

        Rectangle {
            id: headerBar
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            height: 56
            color: DesktopTheme.color.card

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
                    elide: Text.ElideRight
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
                            elide: Text.ElideRight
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
                    elide: Text.ElideRight
                }

                DesktopText {
                    id: playbackNoticeLabel
                    objectName: "desktopPlayerNotice"
                    width: parent.width
                    visible: text.length > 0
                    text: root.playbackNotice
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.warning
                    elide: Text.ElideRight
                }

                RowLayout {
                    id: readoutRow
                    width: parent.width
                    spacing: 8

                    Row {
                        Layout.alignment: Qt.AlignVCenter
                        spacing: 4

                        DesktopText {
                            id: positionLabel
                            anchors.verticalCenter: parent.verticalCenter
                            text: root.positionText
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.foreground
                        }

                        DesktopText {
                            anchors.verticalCenter: parent.verticalCenter
                            text: "/"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopText {
                            id: durationLabel
                            anchors.verticalCenter: parent.verticalCenter
                            text: root.durationText
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopText {
                            anchors.verticalCenter: parent.verticalCenter
                            visible: root.duration > 0
                            text: " · −" + root.formatTime(Math.max(0, root.duration - root.position)) + " remaining"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }
                    }

                    DesktopText {
                        id: infoLine
                        objectName: "desktopPlayerInformation"
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        visible: text.length > 0
                        text: root.informationLine
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        horizontalAlignment: Text.AlignRight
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
                }

                Item {
                    id: progressBarItem
                    objectName: "desktopPlayerProgress"
                    width: parent.width
                    height: 24

                    Rectangle {
                        anchors.left: parent.left
                        anchors.right: parent.right
                        anchors.verticalCenter: parent.verticalCenter
                        height: 4
                        radius: 2
                        color: DesktopTheme.color.muted

                        Rectangle {
                            width: parent.width * root.progressFraction
                            height: parent.height
                            radius: 2
                            color: DesktopTheme.color.primary
                        }
                    }

                    DesktopSlider {
                        id: seekSliderItem
                        anchors.fill: parent
                        from: 0
                        to: root.duration > 0 ? root.duration : 1
                        value: Math.max(0, Math.min(root.duration > 0 ? root.duration : 1, root.position))
                        stepSize: 0.5
                        enabled: root.duration > 0 && !root.hasError
                        onCommitted: function(value) { root.seekTo(value); }
                    }
                }

                Item {
                    width: parent.width
                    height: 40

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

                        Item { width: 6; height: 1 }

                        DesktopComboBox {
                            id: audioComboItem
                            objectName: "desktopPlayerAudioTracks"
                            anchors.verticalCenter: parent.verticalCenter
                            width: 148
                            height: 32
                            label: ""
                            placeholderText: "Audio"
                            options: root.audioOptions
                            value: root.selectedAudioKey
                            enabled: root.audioOptions.length > 0
                            onOptionSelected: function(value) { root.chooseAudioKey(value); }
                        }

                        DesktopComboBox {
                            id: subtitleComboItem
                            objectName: "desktopPlayerSubtitleTracks"
                            anchors.verticalCenter: parent.verticalCenter
                            width: 148
                            height: 32
                            placeholderText: "Subtitles"
                            options: root.subtitleOptions
                            value: root.selectedSubtitleKey
                            enabled: root.subtitleOptions.length > 1 || root.selectedSubtitleKey !== "off"
                            onOptionSelected: function(value) { root.chooseSubtitleKey(value); }
                        }

                        DesktopText {
                            id: qualityLabel
                            objectName: "desktopPlayerQualityLabel"
                            visible: root.qualityOptions.length > 1 && !root.discTitlePlaying
                            anchors.verticalCenter: parent.verticalCenter
                            text: "Quality"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopComboBox {
                            id: qualityComboItem
                            objectName: "desktopPlayerQuality"
                            visible: root.qualityOptions.length > 1 && !root.discTitlePlaying
                            anchors.verticalCenter: parent.verticalCenter
                            width: 196
                            height: 32
                            placeholderText: "Quality"
                            options: root.qualityOptions
                            value: root.selectedQualityKey
                            enabled: root.qualityOptions.length > 1
                            onOptionSelected: function(value) { root.chooseQualityKey(value); }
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
                            width: 72
                            text: root.volumeText
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopIconButton {
                            id: fullscreenControl
                            objectName: "desktopPlayerFullscreen"
                            anchors.verticalCenter: parent.verticalCenter
                            iconName: "fullscreen"
                            tooltip: root.fullscreen ? "Exit full screen" : "Full screen"
                            variant: "ghost"
                            size: "iconSm"
                            onClicked: root.toggleFullscreen()
                        }
                    }
                }
            }
        }
    }

    Column {
        id: loadingColumn
        anchors.centerIn: parent
        spacing: 10
        visible: root.loading && !root.hasError

        DesktopSpinner {
            anchors.horizontalCenter: parent.horizontalCenter
            width: 32
            height: 32
            running: root.loading && !root.hasError
        }

        DesktopText {
            anchors.horizontalCenter: parent.horizontalCenter
            text: "Preparing playback…"
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
        }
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

        Column {
            id: errorColumn
            x: 20
            y: 20
            width: parent.width - 40
            spacing: 12

            DesktopText {
                width: parent.width
                text: "This video could not be played"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.popoverForeground
                horizontalAlignment: Text.AlignHCenter
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                id: errorLabel
                objectName: "desktopPlayerErrorMessage"
                width: parent.width
                text: root.errorMessage
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                horizontalAlignment: Text.AlignHCenter
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Row {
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
        anchors.rightMargin: 20
        anchors.bottom: parent.bottom
        anchors.bottomMargin: root.chromeVisible ? 184 : 20
        width: Math.min(320, Math.max(0, root.width - 40))
        height: countdownColumn.implicitHeight + 28
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        z: 15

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
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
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
