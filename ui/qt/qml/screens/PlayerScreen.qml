import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The video player chrome and remote-driven overlay. Track lists, Skip Intro and the Up Next
 * countdown come from a VideoPlayerSession; the playback engine supplies title, position,
 * duration, pause state, the information line and mpv's forwarded key messages.
 *
 * With the chrome hidden Left and Right seek by a step and OK or another arrow shows the chrome.
 * With the chrome shown the arrows move focus among the controls and OK activates the focused
 * control; the first Back hides the chrome and the second leaves the player.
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

    property string title: ""
    property string informationLine: ""
    property real position: 0
    property real duration: 0
    property bool paused: false
    property var audioTracks: []
    property var subtitleTracks: []
    property var qualityChoices: []
    property string selectedAudioKey: ""
    property string selectedSubtitleKey: "off"
    property string selectedQualityKey: "auto"
    property string qualityMessage: ""
    property bool skipIntroVisible: false
    property bool countdownVisible: false
    property int countdownSeconds: 0
    property string nextEpisodeTitle: ""
    property string creditWarning: ""
    property bool chromeVisible: true
    property bool chromeVisibleBeforeDiscMenu: false
    property real seekStepSeconds: 10
    property int panelOptionHeight: Theme.row.listHeight
    property real fallbackVolume: 1.0
    property real volumeStep: 0.05

    readonly property string screenTitle: engine && engine.title && engine.title.length > 0
        ? engine.title
        : (session && session.title && session.title.length > 0 ? session.title : title)
    readonly property string screenInfo: engine && engine.informationLine !== undefined
        ? engine.informationLine : informationLine
    readonly property real screenPosition: engine && typeof engine.position === "number"
        ? engine.position : position
    readonly property real screenDuration: engine && typeof engine.duration === "number"
        ? engine.duration : duration
    readonly property bool screenPaused: engine && typeof engine.paused === "boolean"
        ? engine.paused : paused
    readonly property real engineVolume: {
        if (root.engine && typeof root.engine.volume === "number" && isFinite(root.engine.volume)) {
            return Math.max(0, Math.min(1, root.engine.volume));
        }
        return root.fallbackVolume;
    }
    readonly property string volumeText: "Volume " + Math.round(root.engineVolume * 100) + "%"
    readonly property var resolvedAudioTracks: session && session.audioTracks !== undefined
        ? session.audioTracks : audioTracks
    readonly property var resolvedSubtitleTracks: session && session.subtitleTracks !== undefined
        ? session.subtitleTracks : subtitleTracks
    readonly property string resolvedSelectedAudioKey: session && session.selectedAudioKey !== undefined
        ? session.selectedAudioKey : selectedAudioKey
    readonly property string resolvedSelectedSubtitleKey: session && session.selectedSubtitleKey !== undefined
        ? session.selectedSubtitleKey : selectedSubtitleKey
    readonly property var resolvedQualityChoices: session && session.qualityChoices !== undefined
        ? session.qualityChoices : qualityChoices
    readonly property string resolvedSelectedQualityKey: session && session.selectedQualityKey !== undefined
        ? String(session.selectedQualityKey) : selectedQualityKey
    readonly property string resolvedQualityMessage: {
        const quality = session && session.qualityMessage !== undefined
            ? String(session.qualityMessage) : qualityMessage;
        return quality.length > 0 || !session || !session.notice ? quality : String(session.notice);
    }
    readonly property bool qualitySourceAvailable: (session && session.sourceQualityAvailable !== undefined
        ? session.sourceQualityAvailable === true
        : (engine && engine.sourceQualityAvailable === true))
    readonly property string resolvedDeliveryKind: session && session.deliveryKind !== undefined
        ? String(session.deliveryKind)
        : (engine && engine.deliveryKind !== undefined ? String(engine.deliveryKind) : "")
    readonly property string streamModeLabel: {
        switch (root.resolvedDeliveryKind) {
        case "original": return "Direct play"
        case "copy": return "Direct stream"
        case "encoded": return "Transcoding"
        case "cached": return root.resolvedSelectedQualityKey === "auto" || root.resolvedSelectedQualityKey === "source"
            ? "Cached stream" : "Cached transcode"
        default: return ""
        }
    }
    readonly property string qualityButtonText: {
        const short = root.qualityShortLabel(root.resolvedSelectedQualityKey);
        return root.streamModeLabel.length > 0
            ? "Quality: " + short + " · " + root.streamModeLabel
            : "Quality: " + short;
    }
    readonly property bool screenSkipIntroVisible: session && session.skipIntroVisible !== undefined
        ? session.skipIntroVisible : skipIntroVisible
    readonly property bool screenCountdownVisible: session && session.countdownVisible !== undefined
        ? session.countdownVisible : countdownVisible
    readonly property int screenCountdownSeconds: session && session.countdownSeconds !== undefined
        ? session.countdownSeconds : countdownSeconds
    readonly property string screenNextEpisodeTitle: session && session.nextEpisodeTitle !== undefined
        ? session.nextEpisodeTitle : nextEpisodeTitle
    readonly property bool discMenuVisible: root.discMenu !== null && root.discMenu.overlayVisible === true
    readonly property bool discMenuAccepting: root.discMenu !== null && root.discMenu.accepting === true
    readonly property bool discTitlePlaying: root.discMenu !== null && root.discMenu.titlePlaying === true

    readonly property real progressFraction: {
        if (!isFinite(screenPosition) || !isFinite(screenDuration) || screenDuration <= 0) return 0;
        return Math.max(0, Math.min(1, screenPosition / screenDuration));
    }
    readonly property string positionText: formatTime(screenPosition)
    readonly property string durationText: formatTime(screenDuration)
    readonly property string countdownHeadline: screenNextEpisodeTitle.length > 0
        ? "Up next: " + screenNextEpisodeTitle : "Up next"
    readonly property string countdownRemainingText: "Starts in " + screenCountdownSeconds + "s"

    readonly property var audioOptions: buildAudioOptions()
    readonly property var subtitleOptions: buildSubtitleOptions()
    readonly property var qualityOptions: buildQualityOptions()

    property alias backButton: backControl
    property alias titleText: titleLabel
    property alias progressBar: progressBar
    property alias progressFill: progressFill
    property alias positionLabel: positionLabel
    property alias durationLabel: durationLabel
    property alias informationLineText: infoLine
    property alias audioButton: audioControl
    property alias subtitleButton: subtitleControl
    property alias qualityButton: qualityControl
    property alias discMenuButton: discMenuControl
    property alias volumeDownButton: volumeDownControl
    property alias volumeUpButton: volumeUpControl
    property alias volumeTextLabel: volumeLabel
    property alias audioPanel: audioPanelControl
    property alias subtitlePanel: subtitlePanelControl
    property alias qualityPanel: qualityPanelControl
    property alias qualityNoticeLabel: qualityNoticeLabel
    property alias skipIntroButton: skipIntroControl
    property alias countdownCard: countdownCard
    property alias countdownCancelButton: countdownCancelControl
    property alias countdownTitleText: countdownTitleLabel
    property alias countdownSecondsText: countdownSecondsLabel
    property alias creditWarningLabel: creditWarningLabel
    property alias chromeLayer: chromeLayer
    property alias discMenuOverlay: discMenuOverlayControl

    signal backRequested()
    signal titlePlaybackRequested(var request)
    signal seekRelativeRequested(real deltaSeconds)
    signal togglePauseRequested()
    signal audioTrackChosen(string key)
    signal subtitleTrackChosen(string key)
    signal qualityChosen(string key)
    signal skipIntroRequested()
    signal nextEpisodeRequested()
    signal countdownCancelled()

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

    function buildAudioOptions() {
        const source = root.resolvedAudioTracks || [];
        const out = [];
        for (let i = 0; i < source.length; i++) {
            const track = source[i];
            if (!track || !track.key) continue;
            out.push({
                key: track.key,
                label: track.label || track.title || track.language || track.key
            });
        }
        return out;
    }

    function buildSubtitleOptions() {
        const source = root.resolvedSubtitleTracks || [];
        const out = [{ key: "off", label: "Off" }];
        for (let i = 0; i < source.length; i++) {
            const track = source[i];
            if (!track || !track.key) continue;
            out.push({
                key: track.key,
                label: track.label || track.title || track.language || track.key
            });
        }
        return out;
    }

    function qualityShortLabel(key) {
        if (!key || key === "auto") return "Auto";
        const source = root.resolvedQualityChoices || [];
        for (let i = 0; i < source.length; ++i) {
            const choice = source[i];
            if (choice && String(choice.id) === String(key)) return String(choice.label || key);
        }
        return String(key);
    }

    function buildQualityOptions() {
        const source = root.resolvedQualityChoices || [];
        const out = [{ key: "auto", label: "Auto" }];
        const choices = [];
        for (let i = 0; i < source.length; i++) {
            const choice = source[i];
            if (!choice || !choice.id) continue;
            const key = String(choice.id);
            if (key === "source" && !root.qualitySourceAvailable) continue;
            choices.push({
                key: key,
                baseLabel: String(choice.label || key),
                height: Number(choice.height || 0),
                width: Number(choice.width || 0)
            });
        }
        choices.sort(function(a, b) {
            const aSource = a.key === "source";
            const bSource = b.key === "source";
            if (aSource !== bSource) return aSource ? -1 : 1;
            if (a.height !== b.height) return b.height - a.height;
            if (a.width !== b.width) return b.width - a.width;
            return a.key < b.key ? -1 : (a.key > b.key ? 1 : 0);
        });
        for (let i = 0; i < choices.length; ++i) {
            const choice = choices[i];
            out.push({
                key: choice.key,
                label: choice.key === "source" ? choice.baseLabel : choice.baseLabel + " · Transcode"
            });
        }
        return out;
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

    function focusedControlIndex(controls) {
        const focused = root.Window.activeFocusItem;
        for (let i = 0; i < controls.length; i++) {
            if (isDescendant(focused, controls[i])) return i;
        }
        return -1;
    }

    function focusableControls() {
        const controls = [];
        if (root.chromeVisible) {
            if (root.backButton.visible) controls.push(root.backButton);
            if (root.qualityButton.visible) controls.push(root.qualityButton);
            if (root.audioButton.visible) controls.push(root.audioButton);
            if (root.subtitleButton.visible) controls.push(root.subtitleButton);
            if (root.discMenuButton.visible) controls.push(root.discMenuButton);
            if (root.volumeDownButton.visible) controls.push(root.volumeDownButton);
            if (root.volumeUpButton.visible) controls.push(root.volumeUpButton);
        }
        if (root.screenSkipIntroVisible) controls.push(root.skipIntroButton);
        if (root.screenCountdownVisible) controls.push(root.countdownCancelButton);
        return controls;
    }

    function moveFocus(direction) {
        const controls = focusableControls();
        if (controls.length === 0) {
            root.forceActiveFocus();
            return;
        }
        let index = focusedControlIndex(controls);
        if (index < 0) index = direction > 0 ? -1 : 0;
        let next = index + direction;
        if (next < 0) next = controls.length - 1;
        if (next >= controls.length) next = 0;
        controls[next].forceActiveFocus();
    }

    function activateFocused() {
        const focused = root.Window.activeFocusItem;
        if (isDescendant(focused, root.backButton)) root.requestLeave();
        else if (isDescendant(focused, root.qualityButton)) root.toggleQualityPanel();
        else if (isDescendant(focused, root.audioButton)) root.toggleAudioPanel();
        else if (isDescendant(focused, root.subtitleButton)) root.toggleSubtitlePanel();
        else if (isDescendant(focused, root.discMenuButton)) root.returnToDiscMenu();
        else if (isDescendant(focused, root.volumeDownButton)) root.adjustVolume(-root.volumeStep);
        else if (isDescendant(focused, root.volumeUpButton)) root.adjustVolume(root.volumeStep);
        else if (isDescendant(focused, root.skipIntroButton)) root.activateSkipIntro();
        else if (isDescendant(focused, root.countdownCancelButton)) root.activateCancelCountdown();
        else if (root.chromeVisible) root.backButton.forceActiveFocus();
    }

    function showChrome() {
        if (!root.chromeVisible) root.chromeVisible = true;
        const focused = root.Window.activeFocusItem;
        const inside = root.backButton.activeFocus || root.qualityButton.activeFocus
            || root.audioButton.activeFocus || root.subtitleButton.activeFocus
            || root.discMenuButton.activeFocus
            || root.volumeDownButton.activeFocus || root.volumeUpButton.activeFocus
            || root.skipIntroButton.activeFocus || root.countdownCancelButton.activeFocus;
        if (!inside) {
            if (root.screenCountdownVisible) root.countdownCancelButton.forceActiveFocus();
            else if (root.screenSkipIntroVisible) root.skipIntroButton.forceActiveFocus();
            else root.backButton.forceActiveFocus();
        }
    }

    function hideChrome() {
        if (root.qualityPanel.open) root.qualityPanel.close();
        if (root.audioPanel.open) root.audioPanel.close();
        if (root.subtitlePanel.open) root.subtitlePanel.close();
        root.chromeVisible = false;
        root.forceActiveFocus();
    }

    function returnToDiscMenu() {
        if (!root.discTitlePlaying || !root.discMenu
                || typeof root.discMenu.returnToMenu !== "function") return false;
        const seconds = Math.max(0, root.screenPosition || 0);
        return root.discMenu.returnToMenu(seconds) === true;
    }

    function leaveDiscMenu() {
        if (root.discMenu && typeof root.discMenu.close === "function") root.discMenu.close();
        root.backRequested();
    }

    function requestLeave() {
        if (root.qualityPanel.open) { root.qualityPanel.close(); return; }
        if (root.audioPanel.open) { root.audioPanel.close(); return; }
        if (root.subtitlePanel.open) { root.subtitlePanel.close(); return; }
        if (root.returnToDiscMenu()) return;
        root.leaveDiscMenu();
    }

    function startDiscTitle(request) {
        if (!request) return;
        root.titlePlaybackRequested(request);
        if (!root.handlesDiscTitles) return;
        if (root.session && typeof root.session.openRequest === "function") {
            root.session.openRequest(request);
            return;
        }
        if (root.engine && typeof root.engine.playVideo === "function") {
            root.engine.playVideo(request);
        }
    }

    function handleDiscMenuKey(name) {
        if (!root.discMenuVisible || root.discMenu === null) return false;
        if (name === "escape" || name === "back") {
            if (root.discTitlePlaying && root.returnToDiscMenu()) return true;
            root.leaveDiscMenu();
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

    function handleBack() {
        if (root.qualityPanel.open) { root.qualityPanel.close(); return; }
        if (root.audioPanel.open) { root.audioPanel.close(); return; }
        if (root.subtitlePanel.open) { root.subtitlePanel.close(); return; }
        if (root.chromeVisible) root.hideChrome();
        else root.requestLeave();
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
        root.seekRelativeRequested(delta);
    }

    function togglePause() {
        if (root.engine && typeof root.engine.togglePause === "function") {
            root.engine.togglePause();
            return;
        }
        root.togglePauseRequested();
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

    function toggleQualityPanel() {
        const opening = !root.qualityPanel.open;
        if (root.audioPanel.open) root.audioPanel.close();
        if (root.subtitlePanel.open) root.subtitlePanel.close();
        root.qualityPanel.open = opening;
    }

    function toggleAudioPanel() {
        const opening = !root.audioPanel.open;
        if (root.qualityPanel.open) root.qualityPanel.close();
        if (root.subtitlePanel.open) root.subtitlePanel.close();
        root.audioPanel.open = opening;
    }

    function toggleSubtitlePanel() {
        const opening = !root.subtitlePanel.open;
        if (root.qualityPanel.open) root.qualityPanel.close();
        if (root.audioPanel.open) root.audioPanel.close();
        root.subtitlePanel.open = opening;
    }

    function chooseAudioOption(option) {
        if (!option || !option.key) return;
        if (root.session && typeof root.session.selectAudioTrack === "function") {
            root.session.selectAudioTrack(option.key);
        }
        root.audioTrackChosen(option.key);
    }

    function chooseSubtitleOption(option) {
        if (!option || !option.key) return;
        if (root.session && typeof root.session.selectSubtitleTrack === "function") {
            root.session.selectSubtitleTrack(option.key);
        }
        root.subtitleTrackChosen(option.key);
    }

    function chooseQualityOption(option) {
        if (!option || !option.key) return;
        if (root.session && typeof root.session.selectQuality === "function") {
            root.session.selectQuality(option.key);
        }
        root.qualityChosen(option.key);
    }

    function activateSkipIntro() {
        if (root.session && typeof root.session.skipIntro === "function") root.session.skipIntro();
        root.skipIntroRequested();
    }

    function activateCancelCountdown() {
        if (root.session && typeof root.session.cancelCountdown === "function") {
            root.session.cancelCountdown();
        }
        root.countdownCancelled();
    }

    function handlePanelKey(name) {
        let panel = null;
        if (root.qualityPanel.open) panel = root.qualityPanel;
        else if (root.audioPanel.open) panel = root.audioPanel;
        else if (root.subtitlePanel.open) panel = root.subtitlePanel;
        if (!panel) return false;
        if (name === "escape" || name === "back") {
            panel.close();
            return true;
        }
        if (name === "up") {
            panel.focusAt(panel.activeIndex - 1);
            return true;
        }
        if (name === "down") {
            panel.focusAt(panel.activeIndex + 1);
            return true;
        }
        if (name === "enter" || name === "ok") {
            panel.choose(panel.activeIndex);
            return true;
        }
        if (name === "left" || name === "right") return true;
        return false;
    }

    function handleRemoteKey(name) {
        if (name === "volumeUp") {
            root.adjustVolume(root.volumeStep);
            return true;
        }
        if (name === "volumeDown") {
            root.adjustVolume(-root.volumeStep);
            return true;
        }
        if (root.handleDiscMenuKey(name)) return true;
        if (name === "space" || name === "playPause") {
            root.togglePause();
            return true;
        }
        if (name === "mediaPlay") {
            if (root.screenPaused) root.togglePause();
            return true;
        }
        if (name === "mediaPause") {
            if (!root.screenPaused) root.togglePause();
            return true;
        }
        if (root.handlePanelKey(name)) return true;
        if (name === "escape" || name === "back") {
            root.handleBack();
            return true;
        }
        if (!root.chromeVisible) {
            if (name === "left" || name === "right") {
                root.seekBy(name === "right" ? root.seekStepSeconds : -root.seekStepSeconds);
                return true;
            }
            root.showChrome();
            return true;
        }
        if (name === "left" || name === "up") {
            root.moveFocus(-1);
            return true;
        }
        if (name === "right" || name === "down") {
            root.moveFocus(1);
            return true;
        }
        if (name === "enter" || name === "ok") {
            root.activateFocused();
            return true;
        }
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
        if (key === Qt.Key_MediaTogglePlayPause) return "playPause";
        if (key === Qt.Key_MediaPlay) return "mediaPlay";
        if (key === Qt.Key_MediaPause) return "mediaPause";
        if (key === Qt.Key_VolumeUp) return "volumeUp";
        if (key === Qt.Key_VolumeDown) return "volumeDown";
        return "";
    }

    function focusInitial() {
        if (root.discMenuVisible) {
            root.forceActiveFocus();
            return;
        }
        if (root.screenCountdownVisible) {
            root.countdownCancelButton.forceActiveFocus();
            return;
        }
        if (root.screenSkipIntroVisible) {
            root.skipIntroButton.forceActiveFocus();
            return;
        }
        if (root.chromeVisible) {
            root.backButton.forceActiveFocus();
            return;
        }
        root.forceActiveFocus();
    }

    Component.onCompleted: root.focusInitial()

    onDiscMenuVisibleChanged: {
        if (root.discMenuVisible) {
            root.chromeVisibleBeforeDiscMenu = root.chromeVisible;
            root.chromeVisible = false;
            if (root.qualityPanel.open) root.qualityPanel.close();
            if (root.audioPanel.open) root.audioPanel.close();
            if (root.subtitlePanel.open) root.subtitlePanel.close();
            root.forceActiveFocus();
        } else if (root.chromeVisibleBeforeDiscMenu) {
            root.chromeVisibleBeforeDiscMenu = false;
            root.chromeVisible = true;
        }
    }

    onScreenSkipIntroVisibleChanged: {
        if (root.discMenuVisible) return;
        if (root.screenSkipIntroVisible) {
            root.chromeVisible = true;
            root.skipIntroButton.forceActiveFocus();
        }
    }

    onScreenCountdownVisibleChanged: {
        if (root.discMenuVisible) return;
        if (root.screenCountdownVisible) {
            root.chromeVisible = true;
            root.countdownCancelButton.forceActiveFocus();
        }
    }

    onChromeVisibleChanged: {
        if (!root.chromeVisible) {
            if (root.qualityPanel.open) root.qualityPanel.close();
            if (root.audioPanel.open) root.audioPanel.close();
            if (root.subtitlePanel.open) root.subtitlePanel.close();
        }
    }

    Connections {
        target: root.engine
        enabled: root.handlesEngineMessages
        ignoreUnknownSignals: true
        function onClientMessage(name, args) {
            if (name === "key" && args && args.length > 0) {
                root.handleRemoteKey(args[0]);
            }
        }
        function onFinished() {
            if (root.discMenu && typeof root.discMenu.titleEnded === "function") {
                root.discMenu.titleEnded();
            }
        }
    }

    Connections {
        target: root.discMenu
        ignoreUnknownSignals: true
        function onTitleRequested(request) {
            root.startDiscTitle(request);
        }
    }

    Keys.onPressed: function(event) {
        const name = root.keyName(event.key);
        if (name.length === 0) return;
        if (root.handleRemoteKey(name)) event.accepted = true;
    }

    MpvVideoSurface {
        id: videoSurface
        objectName: "playerVideoSurface"
        anchors.fill: parent
        z: -1
        engine: root.engine
        active: root.visible && root.engine && root.engine.usesRenderContext === true
        visible: active
    }

    Rectangle {
        anchors.fill: parent
        color: root.chromeVisible ? Qt.rgba(0, 0, 0, 0.55) : "transparent"
    }

    Item {
        id: chromeLayer
        objectName: "playerChrome"
        visible: root.chromeVisible
        anchors.fill: parent

        Row {
            id: topRow
            x: Theme.safeArea.horizontal
            y: Theme.safeArea.vertical
            spacing: Theme.space.sm

            FocusButton {
                id: backControl
                objectName: "playerBackButton"
                text: "Back"
                variant: "ghost"
                onActivated: root.requestLeave()
            }

            TypeText {
                id: titleLabel
                objectName: "playerTitle"
                width: Math.max(160, Math.min(root.width - topRow.x - Theme.safeArea.horizontal - 1080,
                                             root.width * 0.35))
                height: root.backButton.height
                text: root.screenTitle
                typeRole: Theme.text.title
                color: Theme.color.foreground
                horizontalAlignment: Text.AlignLeft
                elide: Text.ElideRight
            }
        }

        Row {
            id: controlsRow
            anchors.right: parent.right
            anchors.rightMargin: Theme.safeArea.horizontal
            y: Theme.safeArea.vertical
            spacing: Theme.space.sm

            FocusButton {
                id: qualityControl
                objectName: "playerQualityButton"
                visible: root.qualityOptions.length > 1 && !root.discTitlePlaying
                text: root.qualityButtonText
                variant: "secondary"
                onActivated: root.toggleQualityPanel()
            }

            FocusButton {
                id: audioControl
                objectName: "playerAudioButton"
                text: "Audio"
                variant: "secondary"
                onActivated: root.toggleAudioPanel()
            }

            FocusButton {
                id: subtitleControl
                objectName: "playerSubtitleButton"
                text: "Subtitles"
                variant: "secondary"
                onActivated: root.toggleSubtitlePanel()
            }

            FocusButton {
                id: discMenuControl
                objectName: "playerDiscMenuButton"
                visible: root.discTitlePlaying
                text: "Disc menu"
                variant: "secondary"
                onActivated: root.returnToDiscMenu()
            }
        }

        Row {
            id: volumeRow
            anchors.right: parent.right
            anchors.rightMargin: Theme.safeArea.horizontal
            anchors.top: controlsRow.bottom
            anchors.topMargin: Theme.space.xs
            spacing: Theme.space.sm

            FocusButton {
                id: volumeDownControl
                objectName: "playerVolumeDown"
                text: "Volume -"
                variant: "secondary"
                onActivated: root.adjustVolume(-root.volumeStep)
            }

            FocusButton {
                id: volumeUpControl
                objectName: "playerVolumeUp"
                text: "Volume +"
                variant: "secondary"
                onActivated: root.adjustVolume(root.volumeStep)
            }

            TypeText {
                id: volumeLabel
                objectName: "playerVolume"
                height: root.subtitleButton.height
                text: root.volumeText
                typeRole: Theme.text.bodySm
                color: Theme.color.mutedForeground
                verticalAlignment: Text.AlignVCenter
            }
        }

        Column {
            id: bottomColumn
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.bottom: parent.bottom
            anchors.leftMargin: Theme.safeArea.horizontal
            anchors.rightMargin: Theme.safeArea.horizontal
            anchors.bottomMargin: Theme.safeArea.vertical
            spacing: Theme.space.sm

            Rectangle {
                id: progressBar
                objectName: "playerProgress"
                width: parent.width
                height: 12
                radius: Theme.radius.sm
                color: Theme.color.muted

                Rectangle {
                    id: progressFill
                    objectName: "playerProgressFill"
                    width: progressBar.width * root.progressFraction
                    height: parent.height
                    radius: Theme.radius.sm
                    color: Theme.color.primary
                }
            }

            Item {
                width: parent.width
                height: timeRow.height

                Row {
                    id: timeRow
                    spacing: Theme.space.sm

                    TypeText {
                        id: positionLabel
                        objectName: "playerPosition"
                        text: root.positionText
                        typeRole: Theme.text.timecode
                        color: Theme.color.foreground
                    }

                    TypeText {
                        id: durationLabel
                        objectName: "playerDuration"
                        text: root.durationText
                        typeRole: Theme.text.timecode
                        color: Theme.color.mutedForeground
                    }
                }
            }

            TypeText {
                id: qualityNoticeLabel
                objectName: "playerQualityNotice"
                width: parent.width
                visible: text.length > 0
                text: root.resolvedQualityMessage
                typeRole: Theme.text.bodySm
                color: Theme.color.warning
                horizontalAlignment: Text.AlignLeft
                elide: Text.ElideRight
            }

            TypeText {
                id: creditWarningLabel
                objectName: "playerCreditWarning"
                width: parent.width
                visible: text.length > 0
                text: root.creditWarning
                typeRole: Theme.text.bodySm
                color: Theme.color.warning
                horizontalAlignment: Text.AlignLeft
                elide: Text.ElideRight
            }

            TypeText {
                id: infoLine
                objectName: "playerInformationLine"
                width: parent.width
                visible: text.length > 0
                text: root.screenInfo
                typeRole: Theme.text.bodySm
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                elide: Text.ElideRight
            }
        }
    }

    FocusButton {
        id: skipIntroControl
        objectName: "playerSkipIntroButton"
        anchors.right: parent.right
        anchors.rightMargin: Theme.safeArea.horizontal
        anchors.bottom: parent.bottom
        anchors.bottomMargin: Theme.safeArea.vertical + 220
        visible: root.screenSkipIntroVisible
        text: "Skip Intro"
        variant: "primary"
        onActivated: root.activateSkipIntro()
    }

    Rectangle {
        id: countdownCard
        objectName: "playerCountdown"
        visible: root.screenCountdownVisible
        anchors.right: parent.right
        anchors.rightMargin: Theme.safeArea.horizontal
        anchors.bottom: parent.bottom
        anchors.bottomMargin: Theme.safeArea.vertical + 72
        width: Math.min(620, Math.max(360, root.width - 2 * Theme.safeArea.horizontal))
        height: countdownColumn.implicitHeight + 2 * Theme.space.md
        radius: Theme.radius.lg
        color: Theme.color.popover
        border.color: Theme.color.border
        border.width: 2

        Column {
            id: countdownColumn
            x: Theme.space.md
            y: Theme.space.md
            width: countdownCard.width - 2 * Theme.space.md
            spacing: Theme.space.sm

            TypeText {
                id: countdownTitleLabel
                objectName: "playerCountdownTitle"
                width: parent.width
                text: root.countdownHeadline
                typeRole: Theme.text.body
                color: Theme.color.foreground
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            TypeText {
                id: countdownSecondsLabel
                objectName: "playerCountdownSeconds"
                width: parent.width
                text: root.countdownRemainingText
                typeRole: Theme.text.bodySm
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
            }

            FocusButton {
                id: countdownCancelControl
                objectName: "playerCountdownCancelButton"
                text: "Cancel"
                variant: "secondary"
                onActivated: root.activateCancelCountdown()
            }
        }
    }

    Panel {
        id: audioPanelControl
        objectName: "playerAudioPanel"
        x: root.width - width - Theme.safeArea.horizontal
        y: Theme.safeArea.vertical + Theme.row.listHeight + Theme.space.sm
        preferredWidth: 520
        title: "Audio"
        model: root.audioOptions
        optionHeight: root.panelOptionHeight
        autoFocus: true
        returnFocusItem: root.audioButton
        onChosen: function(index, value) {
            root.chooseAudioOption(value);
        }
    }

    Panel {
        id: subtitlePanelControl
        objectName: "playerSubtitlePanel"
        x: root.width - width - Theme.safeArea.horizontal
        y: Theme.safeArea.vertical + Theme.row.listHeight + Theme.space.sm
        preferredWidth: 520
        title: "Subtitles"
        model: root.subtitleOptions
        optionHeight: root.panelOptionHeight
        autoFocus: true
        returnFocusItem: root.subtitleButton
        onChosen: function(index, value) {
            root.chooseSubtitleOption(value);
        }
    }

    Panel {
        id: qualityPanelControl
        objectName: "playerQualityPanel"
        x: root.width - width - Theme.safeArea.horizontal
        y: Theme.safeArea.vertical + Theme.row.listHeight + Theme.space.sm
        preferredWidth: 520
        title: "Quality"
        model: root.qualityOptions
        optionHeight: root.panelOptionHeight
        autoFocus: true
        returnFocusItem: root.qualityButton
        onChosen: function(index, value) {
            root.chooseQualityOption(value);
        }
    }

    DiscMenuOverlay {
        id: discMenuOverlayControl
        objectName: "playerDiscMenuOverlay"
        anchors.fill: parent
        client: root.discMenu
        title: root.screenTitle
        onCloseRequested: root.requestLeave()
    }
}
