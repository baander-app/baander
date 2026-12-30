import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The signed-out and signed-in surface of the 10-foot client. It binds the screens and overlays
 * to an AppController and routes between sign-in, the picker, member settings and the shell.
 */
FocusScope {
    id: root
    objectName: "appRoot"
    property var controller: null
    property var playbackOverlay: null
    /** How much larger than laid out the window draws this. */
    property real canvasFactor: 1
    property var uiMode: typeof uiModeController !== "undefined" ? uiModeController : null
    property var workspaceScreen: null
    property var focusBeforePlayer: null
    property var focusBeforeRailPin: null
    /** Whose pages the workspace holds. */
    property string workspaceMemberId: ""
    /** The entry of the rail that led to a page over the shell. */
    property string visitedEntry: ""

    readonly property string route: root.controller && root.controller.route
        ? String(root.controller.route) : "signIn"

    property alias shell: appShell
    property alias serverSetupScreen: rootServerSetup
    property alias signInScreen: rootSignIn
    property alias pickerScreen: pickerScreen
    property alias memberSettingsScreen: memberSettingsScreen
    property alias boxSettingsScreen: boxSettingsView
    property alias playerScreen: playerScreen
    property alias tvPromptOverlay: tvPromptOverlay
    property alias tvFailureOverlay: tvFailureOverlay
    property alias railPinEntry: railPinEntry
    readonly property alias backControl: backControl
    property alias playbackFailureOverlay: playbackFailureOverlay

    function switchToDesktop() {
        if (root.uiMode && typeof root.uiMode.switchToDesktop === "function") root.uiMode.switchToDesktop();
    }

    function switchToTv() {
        if (root.uiMode && typeof root.uiMode.switchToTv === "function") root.uiMode.switchToTv();
    }

    function focusRail() {
        if (!appShell.rail) return;
        if (!appShell.rail.focusEntry(appShell.markedEntry)) appShell.focusInitial();
    }

    function focusCurrentContent() {
        if (root.workspaceScreen && typeof root.workspaceScreen.focusInitial === "function") {
            root.workspaceScreen.focusInitial();
            return;
        }
        appShell.focusInitial();
    }

    function syncWorkspace(reset) {
        if (!appShell.navigationStack) return;
        if (reset || appShell.navigationStack.depth === 0
                || appShell.navigationStack.currentScreen !== root.workspaceScreen) {
            root.workspaceScreen = appShell.navigationStack.reset(workspaceComponent);
            root.workspaceMemberId = root.controller ? String(root.controller.activeMemberId || "") : "";
        }
    }

    function handleRailEntry(id) {
        if (id === "settings" || id === "who") {
            root.visitedEntry = id;
            if (root.controller) {
                if (id === "who") root.controller.openPicker();
                else root.controller.openBoxSettings();
            }
            return;
        }
        if (!root.workspaceScreen) root.syncWorkspace(true);
        if (root.workspaceScreen) root.workspaceScreen.handleRailEntry(id);
    }

    function focusRoute() {
        if (root.route === "serverSetup") rootServerSetup.focusInitial();
        else if (root.route === "signIn") rootSignIn.focusInitial();
        else if (root.route === "picker") pickerScreen.focusInitial();
        else if (root.route === "memberSettings") memberSettingsScreen.focusInitial();
        else if (root.route === "boxSettings") root.boxSettingsScreen.focusInitial();
        else if (root.route === "shell") {
            const visited = root.visitedEntry;
            root.visitedEntry = "";
            if (visited.length > 0 && root.workspaceScreen
                    && root.workspaceMemberId === String(root.controller ? root.controller.activeMemberId || "" : "")) {
                appShell.rail.focusEntry(visited);
                return;
            }
            root.syncWorkspace(true);
            appShell.activeRailEntry = "music";
            if (root.workspaceScreen) root.workspaceScreen.section = "library";
            appShell.focusInitial();
        }
    }

    function handleMediaKey(key) {
        if (!root.controller) return false;
        let playerKey = "";
        if (key === Qt.Key_MediaTogglePlayPause) playerKey = "playPause";
        else if (key === Qt.Key_MediaPlay) playerKey = "mediaPlay";
        else if (key === Qt.Key_MediaPause) playerKey = "mediaPause";
        if (playerKey.length > 0 && root.playerScreen.visible
                && typeof root.playerScreen.handleRemoteKey === "function") {
            return root.playerScreen.handleRemoteKey(playerKey);
        }
        // What plays decides who takes it: a song, a station or a book.
        const playing = root.controller.nowPlaying || {};
        if (key === Qt.Key_MediaTogglePlayPause || key === Qt.Key_MediaPlay && playing.playing !== true
                || key === Qt.Key_MediaPause && playing.playing === true) {
            root.controller.togglePlaying();
            return true;
        }
        if (key === Qt.Key_MediaPlay || key === Qt.Key_MediaPause) return true;
        if (key === Qt.Key_MediaNext) {
            root.controller.playNext();
            return true;
        }
        if (key === Qt.Key_MediaPrevious) {
            root.controller.playPrevious();
            return true;
        }
        if (key === Qt.Key_MediaStop) {
            const engine = root.controller.musicEngine;
            if (engine && typeof engine.stop === "function") engine.stop();
            return true;
        }
        return false;
    }

    Keys.onPressed: function(event) {
        if (root.handleMediaKey(event.key)) event.accepted = true;
    }

    Component.onCompleted: Qt.callLater(root.focusRoute)

    Binding {
        target: TvCanvas
        property: "factor"
        value: root.canvasFactor
    }

    Connections {
        target: root.controller
        ignoreUnknownSignals: true

        function onRouteChanged() { Qt.callLater(root.focusRoute); }
        function onSignInChanged() {
            if (root.route === "signIn") rootSignIn.focusInitial();
        }
        function onActiveMemberIdChanged() {
            if (root.route !== "shell") return;
            appShell.activeRailEntry = "music";
            root.syncWorkspace(true);
            appShell.focusInitial();
        }
        function onMemberSignedIn(memberId) {
            if (pickerScreen.signInOpen) pickerScreen.closeSignIn();
        }
        function onPickerPinResult(ok, message, attemptsRemaining, lockedForSeconds) {
            if (ok) pickerScreen.pinAccepted();
            else pickerScreen.pinRejected(message, attemptsRemaining, lockedForSeconds);
        }
        function onMemberSettingsPinResult(ok, message, attemptsRemaining, lockedForSeconds) {
            if (ok) memberSettingsScreen.pinAccepted();
            else memberSettingsScreen.pinRejected(message, attemptsRemaining, lockedForSeconds);
        }
        function onNowPlayingRequested() {
            if (!root.workspaceScreen) root.syncWorkspace(true);
            if (!root.workspaceScreen) return;
            root.workspaceScreen.showNowPlaying();
            if (root.route === "shell") root.workspaceScreen.focusInitial();
        }
        function onPlayerOpenChanged() {
            const open = root.controller && root.controller.playerOpen === true;
            if (open) {
                root.focusBeforePlayer = root.Window.activeFocusItem;
                Qt.callLater(function() {
                    if (playerScreen.visible) playerScreen.focusInitial();
                });
            } else {
                const target = root.focusBeforePlayer;
                root.focusBeforePlayer = null;
                Qt.callLater(function() {
                    if (target && target.visible) target.forceActiveFocus();
                    else if (root.route === "shell") root.focusRail();
                });
            }
        }
        function onRailPinChanged() {
            const open = root.controller && root.controller.railPinPromptOpen === true;
            if (open) {
                root.focusBeforeRailPin = root.Window.activeFocusItem;
                Qt.callLater(function() {
                    if (railPinEntry.visible) railPinEntry.focusInitial();
                });
            } else {
                const target = root.focusBeforeRailPin;
                root.focusBeforeRailPin = null;
                Qt.callLater(function() {
                    if (playerScreen.visible) playerScreen.focusInitial();
                    else if (target && target.visible) target.forceActiveFocus();
                });
            }
        }
        function onVideoErrorChanged() {
            if (root.controller && root.controller.videoError.length > 0) {
                Qt.callLater(function() {
                    if (playbackFailureOverlay.visible) playbackFailureOverlay.focusInitial();
                });
            } else {
                Qt.callLater(function() {
                    if (playerScreen.visible) playerScreen.focusInitial();
                });
            }
        }
    }

    Component {
        id: workspaceComponent
        AppWorkspace {
            controller: root.controller
            onBackToRailRequested: root.focusRail()
        }
    }

    ServerSetupScreen {
        id: rootServerSetup
        objectName: "rootServerSetupScreen"
        anchors.fill: parent
        visible: root.route === "serverSetup"
        enabled: visible
        serverBaseUrl: root.controller ? root.controller.serverBaseUrl : ""
        configPath: root.controller && root.controller.boxConfigPath !== undefined
            ? String(root.controller.boxConfigPath) : ""
        errorMessage: root.controller && root.controller.serverSetupErrorMessage !== undefined
            ? String(root.controller.serverSetupErrorMessage) : ""
        uiMode: root.uiMode
        onSubmitted: function(url) {
            if (root.controller) root.controller.saveServerUrl(url);
        }
        onSwitchToDesktopRequested: root.switchToDesktop()
    }

    SignInScreen {
        id: rootSignIn
        objectName: "rootSignInScreen"
        offersDesktopMode: root.uiMode ? root.uiMode.tvBox === false : false
        anchors.fill: parent
        visible: root.route === "signIn"
        enabled: visible
        serverBaseUrl: root.controller ? root.controller.serverBaseUrl : ""
        signInState: root.controller ? root.controller.signInState : "idle"
        userCode: root.controller ? root.controller.userCode : ""
        verificationUri: root.controller ? root.controller.verificationUri : ""
        verificationUriComplete: root.controller ? root.controller.verificationUriComplete : ""
        qrMatrix: root.controller ? root.controller.qrMatrix : []
        errorMessage: root.controller ? root.controller.signInErrorMessage : ""
        noticeMessage: root.controller ? root.controller.noticeMessage : ""
        mismatchDisplayName: root.controller ? root.controller.mismatchDisplayName : ""
        uiMode: root.uiMode
        onRetryRequested: if (root.controller) root.controller.retrySignIn()
        onSwitchToDesktopRequested: root.switchToDesktop()
        onAddMemberRequested: {
            if (!root.controller) return;
            if (pickerScreen.signInOpen) pickerScreen.closeSignIn();
            root.controller.addMemberRequested();
        }
    }

    PickerScreen {
        id: pickerScreen
        objectName: "rootPickerScreen"
        anchors.fill: parent
        visible: root.route === "picker"
        enabled: visible
        members: root.controller ? root.controller.pickerEntries : []
        activeMemberId: root.controller ? root.controller.activeMemberId : ""
        keyStorageSummary: root.controller ? root.controller.keyStorageSummary : ""
        sendArbitrator: root.controller ? root.controller.sendArbitrator : null
        serverBaseUrl: root.controller ? root.controller.serverBaseUrl : ""
        signInState: root.controller ? root.controller.signInState : "idle"
        userCode: root.controller ? root.controller.userCode : ""
        verificationUri: root.controller ? root.controller.verificationUri : ""
        verificationUriComplete: root.controller ? root.controller.verificationUriComplete : ""
        qrMatrix: root.controller ? root.controller.qrMatrix : []
        errorMessage: root.controller ? root.controller.signInErrorMessage : ""
        noticeMessage: root.controller ? root.controller.noticeMessage : ""
        mismatchDisplayName: root.controller ? root.controller.mismatchDisplayName : ""
        onMemberChosen: function(member) {
            if (root.controller && member && member.id !== undefined) root.controller.activateMember(String(member.id));
        }
        onPinSubmitted: function(memberId, pin) {
            if (root.controller) root.controller.submitPickerPin(memberId, pin);
        }
        onReapprovalRequested: function(memberId) {
            if (root.controller) root.controller.startReapproval(memberId);
        }
        onAddMemberRequested: {
            if (!root.controller) return;
            if (pickerScreen.signInOpen) pickerScreen.closeSignIn();
            root.controller.addMemberRequested();
        }
        onSettingsRequested: function(memberId) {
            if (root.controller) root.controller.openMemberSettings(memberId);
        }
        onRetryRequested: if (root.controller) root.controller.retrySignIn()
        onWatchTogetherStarted: function(memberIds, starterId) {
            if (root.controller) root.controller.startWatchTogether(memberIds, starterId);
        }
        onBackRequested: {
            if (root.controller && root.controller.activeMemberId) root.controller.activateMember(root.controller.activeMemberId);
        }
    }

    MemberSettingsScreen {
        id: memberSettingsScreen
        objectName: "rootMemberSettingsScreen"
        anchors.fill: parent
        visible: root.route === "memberSettings"
        enabled: visible
        member: root.controller ? root.controller.settingsMember : null
        hasPin: root.controller ? root.controller.settingsHasPin === true : false
        keyStorageSummary: root.controller ? root.controller.settingsKeyStorageSummary : ""
        keyStorageBackend: root.controller ? root.controller.settingsKeyStorageBackend : "file"
        errorMessage: root.controller ? root.controller.settingsErrorMessage : ""
        statusMessage: root.controller ? root.controller.settingsStatusMessage : ""
        clearingPin: root.controller ? root.controller.settingsClearingPin === true : false
        reapprovalActive: root.controller ? root.controller.pinApprovalActive === true : false
        serverBaseUrl: root.controller ? root.controller.serverBaseUrl : ""
        signInState: root.controller ? root.controller.signInState : "idle"
        userCode: root.controller ? root.controller.userCode : ""
        verificationUri: root.controller ? root.controller.verificationUri : ""
        verificationUriComplete: root.controller ? root.controller.verificationUriComplete : ""
        qrMatrix: root.controller ? root.controller.qrMatrix : []
        signInErrorMessage: root.controller ? root.controller.signInErrorMessage : ""
        noticeMessage: root.controller ? root.controller.noticeMessage : ""
        mismatchDisplayName: root.controller ? root.controller.mismatchDisplayName : ""
        onSetPinRequested: function(pin) { if (root.controller) root.controller.setMemberPin(pin); }
        onChangePinRequested: function(currentPin, newPin) {
            if (root.controller) root.controller.changeMemberPin(currentPin, newPin);
        }
        onClearPinRequested: if (root.controller) root.controller.clearMemberPin()
        onRetryRequested: if (root.controller) root.controller.retrySignIn()
        onAddMemberRequested: {
            if (!root.controller) return;
            if (memberSettingsScreen.reapprovalActive) root.controller.cancelPinApproval();
            root.controller.addMemberRequested();
        }
        onBackRequested: if (root.controller) root.controller.closeMemberSettings()
        onReapprovalCancelled: if (root.controller) root.controller.cancelPinApproval()
    }

    BoxSettingsScreen {
        id: boxSettingsView
        objectName: "rootBoxSettingsScreen"
        anchors.fill: parent
        visible: root.route === "boxSettings"
        enabled: visible
        refreshRateMatching: root.controller && root.controller.boxRefreshRateMatching !== undefined
            ? root.controller.boxRefreshRateMatching === true : true
        keyStorageSummary: root.controller && root.controller.boxKeyStorageSummary !== undefined
            ? String(root.controller.boxKeyStorageSummary) : ""
        keyStorageBackend: root.controller && root.controller.boxKeyStorageBackend !== undefined
            ? String(root.controller.boxKeyStorageBackend) : "file"
        serverBaseUrl: root.controller && root.controller.boxServerUrl !== undefined
            ? String(root.controller.boxServerUrl) : ""
        configPath: root.controller && root.controller.boxConfigPath !== undefined
            ? String(root.controller.boxConfigPath) : ""
        uiMode: root.uiMode
        statusMessage: root.controller && root.controller.boxSettingsStatusMessage !== undefined
            ? String(root.controller.boxSettingsStatusMessage) : ""
        onRefreshRateMatchingToggled: function(enabled) {
            if (root.controller && typeof root.controller.setBoxRefreshRateMatching === "function") {
                root.controller.setBoxRefreshRateMatching(enabled);
            }
        }
        onBackRequested: {
            if (root.controller && typeof root.controller.closeBoxSettings === "function") {
                root.controller.closeBoxSettings();
            }
        }
    }

    AppShell {
        id: appShell
        objectName: "rootAppShell"
        anchors.fill: parent
        visible: root.route === "shell"
            && !(root.controller && root.controller.playerOpen === true)
        enabled: visible
        musicPlaying: root.controller && root.controller.nowPlaying
            ? ["song", "station", "spoken"].includes(root.controller.nowPlaying.kind) : false
        kinds: root.controller ? root.controller.mediaKinds : null
        nowPlayingOpen: root.workspaceScreen ? root.workspaceScreen.nowPlayingOpen === true : false
        onRailEntryActivated: function(id) { root.handleRailEntry(id); }
        onContentFocusRequested: root.focusCurrentContent()
    }

    BackControl {
        id: backControl
        /** The page in front that has a way back. The film has a control of its own. */
        readonly property var page: root.controller && root.controller.playerOpen === true ? null
            : root.route === "shell" ? root.workspaceScreen
            : [pickerScreen, rootSignIn, rootServerSetup].find(screen => screen.visible) || null
        anchors.fill: parent
        canGoBack: backControl.page ? backControl.page.canGoBack === true : false
        onBackRequested: backControl.page.goBack()
    }

    PlayerScreen {
        id: playerScreen
        objectName: "rootPlayerScreen"
        anchors.fill: parent
        z: 150
        visible: root.controller ? root.controller.playerOpen === true : false
        enabled: visible
        engine: root.controller ? root.controller.videoEngine : null
        session: root.controller ? root.controller.videoSession : null
        discMenu: root.controller ? root.controller.discMenu : null
        title: root.controller ? root.controller.playerTitle : ""
        creditWarning: root.controller ? root.controller.playbackCreditWarning : ""
        handlesDiscTitles: false
        handlesEngineMessages: !root.uiMode || String(root.uiMode.mode) !== "desktop"
        onBackRequested: if (root.controller) root.controller.requestLeavePlayer()
    }

    FocusScope {
        id: playbackFailureOverlay
        objectName: "playbackFailureOverlay"
        anchors.fill: parent
        z: 160
        visible: root.controller && root.controller.playerOpen === true
                 && root.controller.videoError !== undefined && root.controller.videoError.length > 0
        enabled: visible
        property alias retryButton: retryButton
        property alias backButton: backButton

        function focusInitial() {
            if (backButton.visible) backButton.forceActiveFocus();
        }

        onVisibleChanged: {
            if (visible) Qt.callLater(focusInitial);
        }

        Rectangle {
            anchors.fill: parent
            color: Theme.color.background
            opacity: 0.82
        }

        Column {
            anchors.centerIn: parent
            width: Math.min(parent.width - 2 * Theme.space.xl, Theme.space.xl3 * 8)
            spacing: Theme.space.md

            TypeText {
                width: parent.width
                text: "This video could not be played"
                typeRole: Theme.text.title
                color: Theme.color.foreground
                horizontalAlignment: Text.AlignHCenter
                wrapMode: Text.WordWrap
            }

            TypeText {
                width: parent.width
                text: root.controller ? root.controller.videoError : ""
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignHCenter
                wrapMode: Text.Wrap
                // A message of the server can be of any length, and the buttons stay on the screen below it.
                maximumLineCount: 6
                elide: Text.ElideRight
            }

            Row {
                anchors.horizontalCenter: parent.horizontalCenter
                spacing: Theme.space.sm

                FocusButton {
                    id: retryButton
                    text: "Retry"
                    variant: "primary"
                    onActivated: if (root.controller) root.controller.retryVideoPlayback()
                }

                FocusButton {
                    id: backButton
                    text: "Back"
                    variant: "secondary"
                    onActivated: if (root.controller) root.controller.requestLeavePlayer()
                }
            }
        }

        Keys.onPressed: function(event) {
            if (event.key === Qt.Key_Left || event.key === Qt.Key_Right) {
                if (retryButton.activeFocus) backButton.forceActiveFocus();
                else if (backButton.activeFocus) retryButton.forceActiveFocus();
                event.accepted = true;
            } else if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
                if (root.controller) root.controller.requestLeavePlayer();
                event.accepted = true;
            }
        }
    }

    TvSendFailureOverlay {
        id: tvFailureOverlay
        anchors.fill: parent
        failureOpen: root.controller && root.controller.sendArbitrator
                     ? root.controller.sendArbitrator.failureOpen === true : false
        senderName: root.controller && root.controller.sendArbitrator
                    ? root.controller.sendArbitrator.failureSenderName : ""
        message: root.controller && root.controller.sendArbitrator
                 ? root.controller.sendArbitrator.failureMessage : ""
        resumeText: root.controller && root.controller.sendArbitrator
                    ? root.controller.sendArbitrator.resumeText : ""
        previousMemberName: root.controller && root.controller.sendArbitrator
                            ? root.controller.sendArbitrator.previousMemberName : ""
        previousPosition: root.controller && root.controller.sendArbitrator
                          ? root.controller.sendArbitrator.previousPosition : 0
        onResumeRequested: if (root.controller && root.controller.sendArbitrator) root.controller.sendArbitrator.resumePrevious()
        onDismissed: if (root.controller && root.controller.sendArbitrator) root.controller.sendArbitrator.dismissFailure()
    }

    TvPromptOverlay {
        id: tvPromptOverlay
        anchors.fill: parent
        promptOpen: root.controller && root.controller.sendArbitrator
                    ? root.controller.sendArbitrator.promptOpen === true : false
        senderId: root.controller && root.controller.sendArbitrator
                  ? root.controller.sendArbitrator.promptSenderId : ""
        senderName: root.controller && root.controller.sendArbitrator
                    ? root.controller.sendArbitrator.promptSenderName : ""
        title: root.controller && root.controller.sendArbitrator
               ? root.controller.sendArbitrator.promptTitle : ""
        message: root.controller && root.controller.sendArbitrator
                 ? root.controller.sendArbitrator.promptMessage : ""
        remainingSeconds: root.controller && root.controller.sendArbitrator
                          ? root.controller.sendArbitrator.promptRemainingSeconds : 30
        timeoutSeconds: root.controller && root.controller.sendArbitrator
                        ? root.controller.sendArbitrator.promptTimeoutSeconds : 30
        onAccepted: if (root.controller && root.controller.sendArbitrator) root.controller.sendArbitrator.acceptPrompt()
        onDeclined: if (root.controller && root.controller.sendArbitrator) root.controller.sendArbitrator.declinePrompt()
    }

    PinEntryScreen {
        id: railPinEntry
        objectName: "railPinEntry"
        anchors.fill: parent
        z: 330
        visible: root.controller ? root.controller.railPinPromptOpen === true : false
        enabled: visible
        title: root.controller && root.controller.railPinMemberName.length > 0
               ? "Enter " + root.controller.railPinMemberName + "'s PIN" : "Enter PIN"
        memberName: root.controller ? root.controller.railPinMemberName : ""
        errorMessage: root.controller ? root.controller.railPinErrorMessage : ""
        lockedForSeconds: root.controller ? root.controller.railPinLockedForSeconds : 0
        onSubmitted: function(pin) { if (root.controller) root.controller.submitRailPin(pin); }
        onCancelled: if (root.controller) root.controller.cancelRailPin()
    }

    Binding {
        target: root.playbackOverlay
        property: "promptVisible"
        value: root.controller && root.controller.sendArbitrator
               ? root.controller.sendArbitrator.promptOpen === true : false
        when: root.playbackOverlay !== null && root.playbackOverlay !== undefined
        restoreMode: Binding.RestoreNone
    }
}
