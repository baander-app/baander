import QtQuick
import Baander.Theme
import Baander.Components

/** The settings beside the rail: a NavigationStack over what can be set, a new PIN, and the technical details. */
FocusScope {
    id: root
    objectName: "settingsRoot"
    property var controller: null
    property var uiMode: typeof uiModeController !== "undefined" ? uiModeController : null
    /** Why the last thing that somebody asked for has not happened. */
    property string problem: ""

    readonly property alias navigationStack: stack
    readonly property string memberName: String(root.controller?.settingsMember?.displayName || "")

    signal signOutRequested(var member)
    signal serverRequested()
    signal backAtRoot()

    /** The page as somebody finds it who comes to it anew. */
    function open() {
        root.problem = "";
        stack.reset(settingsComponent);
    }

    function focusInitial() {
        if (stack.currentScreen) stack.currentScreen.focusInitial();
    }

    function switchToDesktop() {
        if (root.uiMode && typeof root.uiMode.switchToDesktop === "function") root.uiMode.switchToDesktop();
    }

    function facts(): var {
        const controller = root.controller, video = controller?.videoEngine, music = controller?.musicEngine;
        const plays = music && ["playing", "paused"].includes(String(music.state));
        return [
            { title: "Server", value: controller?.boxServerUrl },
            { title: "Settings file", value: controller?.boxConfigPath },
            { title: "Key storage", value: controller?.boxKeyStorageSummary },
            { title: "Last film", value: video?.lastInformationLine || "No film has played since the app was started." },
            { title: "Music output", value: !plays ? "No music is playing." : music.bitPerfect ? "Bit-perfect" : "Processed" }
        ];
    }

    NavigationStack {
        id: stack
        objectName: "settingsNavigationStack"
        anchors.fill: parent
        onBackAtRoot: root.backAtRoot()
    }

    Component {
        id: settingsComponent
        SettingsScreen {
            memberName: root.memberName
            hasPin: root.controller?.settingsHasPin === true
            serverBaseUrl: String(root.controller?.boxServerUrl || "")
            refreshRateMatching: root.controller?.boxRefreshRateMatching !== false
            size: root.uiMode?.tvSize ?? "normal"
            problem: root.problem || String(root.controller?.boxSettingsStatusMessage || "")
            onPinRequested: {
                root.problem = "";
                stack.push(newPinComponent, { hasPin: root.controller.settingsHasPin === true });
            }
            onSignOutRequested: root.signOutRequested(root.controller.settingsMember)
            onServerRequested: root.serverRequested()
            onSizeChangeRequested: root.uiMode.changeTvSize()
            onRefreshRateMatchingToggled: enabled => root.controller.setBoxRefreshRateMatching(enabled)
            onSwitchToDesktopRequested: root.switchToDesktop()
            onDetailsRequested: stack.push(detailsComponent)
        }
    }

    Component {
        id: newPinComponent
        NewPinScreen {
            id: newPin
            onPinChosen: (currentPin, pin) => {
                if (currentPin.length > 0) root.controller.changeMemberPin(currentPin, pin);
                else root.controller.setMemberPin(pin);
            }
            onPinForgotten: {
                // The PIN is gone with the approval, and there is none to ask for here any more.
                stack.pop();
                root.controller.forgetPin(String(root.controller.activeMemberId));
            }
            onCloseRequested: stack.pop()

            Connections {
                target: root.controller
                ignoreUnknownSignals: true
                function onMemberSettingsPinResult(ok, message, attemptsRemaining, lockedForSeconds) {
                    newPin.finished(ok, message, lockedForSeconds);
                }
            }
        }
    }

    Component {
        id: detailsComponent
        TechnicalDetailsScreen { facts: root.facts() }
    }

    Connections {
        target: root.controller
        ignoreUnknownSignals: true
        function onPinForgotten(ok, error) { root.problem = ok ? "" : error; }
        function onMemberSwitchFinished(ok, error) { root.problem = ok ? "" : error; }
    }
}
