import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The box-local settings: server address, key storage backend and TPM status, and the
 * refresh-rate matching toggle persisted to the box configuration file.
 */
FocusScope {
    id: root
    objectName: "boxSettingsScreen"

    property bool refreshRateMatching: true
    property string keyStorageSummary: ""
    property string keyStorageBackend: "file"
    property string serverBaseUrl: ""
    property string configPath: ""
    property string statusMessage: ""
    property string modeSwitchText: "Switch to desktop mode"
    property var uiMode: typeof uiModeController !== "undefined" ? uiModeController : null

    readonly property string backendLabel: {
        const backend = String(keyStorageBackend);
        if (backend === "tpm" || backend === "tpm2") return "TPM";
        if (backend === "macos-keychain") return "macOS Keychain";
        if (backend === "windows-credential-manager") return "Windows Credential Manager";
        return "Files";
    }
    readonly property string refreshRateStateText: refreshRateMatching ? "On" : "Off"
    readonly property string refreshRateButtonText: "Refresh rate matching: " + refreshRateStateText
    readonly property string statusText: statusMessage

    property alias headingText: headingLabel
    property alias serverUrlText: serverUrlLabel
    property alias configPathText: configPathLabel
    property alias keyStorageSummaryText: keyStorageSummaryLabel
    property alias keyStorageBackendText: keyStorageBackendLabel
    property alias refreshRateButton: refreshRateControl
    property alias refreshRateStatusText: refreshRateStatusLabel
    property alias statusTextLabel: statusLabel
    property alias backButton: backControl
    property alias modeSwitchButton: modeSwitchControl

    signal refreshRateMatchingToggled(bool enabled)
    signal backRequested()
    signal switchToDesktopRequested()

    function focusInitial() {
        if (refreshRateControl.visible) refreshRateControl.forceActiveFocus();
        else root.backButton.forceActiveFocus();
    }

    function focusRefreshRate() {
        refreshRateControl.forceActiveFocus();
    }

    function focusBack() {
        backControl.forceActiveFocus();
    }

    function toggleRefreshRate() {
        root.refreshRateMatchingToggled(!root.refreshRateMatching);
    }

    function requestBack() {
        root.backRequested();
    }

    function requestSwitchToDesktop() {
        if (root.uiMode && typeof root.uiMode.switchToDesktop === "function") root.uiMode.switchToDesktop();
        else root.switchToDesktopRequested();
    }

    function switchToDesktop() {
        root.requestSwitchToDesktop();
    }

    onVisibleChanged: {
        if (visible) Qt.callLater(root.focusInitial);
    }

    Component.onCompleted: {
        if (root.visible) root.focusInitial();
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.requestBack();
            event.accepted = true;
            return;
        }
        if (event.key === Qt.Key_Down) {
            if (refreshRateControl.activeFocus) backControl.forceActiveFocus();
            else if (backControl.activeFocus) modeSwitchControl.forceActiveFocus();
            else if (modeSwitchControl.activeFocus) refreshRateControl.forceActiveFocus();
            event.accepted = true;
            return;
        }
        if (event.key === Qt.Key_Up) {
            if (backControl.activeFocus) refreshRateControl.forceActiveFocus();
            else if (modeSwitchControl.activeFocus) backControl.forceActiveFocus();
            event.accepted = true;
            return;
        }
        if (event.key === Qt.Key_Right || event.key === Qt.Key_Left) {
            if (refreshRateControl.activeFocus) backControl.forceActiveFocus();
            else if (backControl.activeFocus) refreshRateControl.forceActiveFocus();
            else if (modeSwitchControl.activeFocus) backControl.forceActiveFocus();
            event.accepted = true;
        }
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Column {
        id: contentColumn
        x: Theme.safeArea.horizontal
        y: Theme.safeArea.vertical
        width: parent.width - 2 * Theme.safeArea.horizontal
        spacing: Theme.space.md

        TypeText {
            id: headingLabel
            width: parent.width
            text: "Box settings"
            typeRole: Theme.text.title
            color: Theme.color.foreground
            horizontalAlignment: Text.AlignLeft
        }

        Rectangle {
            width: parent.width
            height: serverColumn.implicitHeight + 2 * Theme.space.md
            radius: Theme.radius.xl
            color: Theme.color.card
            border.color: Theme.color.border
            border.width: 2

            Column {
                id: serverColumn
                x: Theme.space.md
                y: Theme.space.md
                width: parent.width - 2 * Theme.space.md
                spacing: Theme.space.xs

                TypeText {
                    width: parent.width
                    text: "Server"
                    typeRole: Theme.text.label
                    color: Theme.color.accentText
                    horizontalAlignment: Text.AlignLeft
                }

                TypeText {
                    id: serverUrlLabel
                    objectName: "boxServerUrl"
                    width: parent.width
                    text: root.serverBaseUrl.length > 0 ? root.serverBaseUrl : "Not configured"
                    typeRole: Theme.text.body
                    color: Theme.color.foreground
                    horizontalAlignment: Text.AlignLeft
                    elide: Text.ElideRight
                }

                TypeText {
                    id: configPathLabel
                    objectName: "boxConfigPath"
                    width: parent.width
                    visible: root.configPath.length > 0
                    text: root.configPath
                    typeRole: Theme.text.bodySm
                    color: Theme.color.mutedForeground
                    horizontalAlignment: Text.AlignLeft
                    elide: Text.ElideMiddle
                }
            }
        }

        Rectangle {
            width: parent.width
            height: storageColumn.implicitHeight + 2 * Theme.space.md
            radius: Theme.radius.xl
            color: Theme.color.card
            border.color: Theme.color.border
            border.width: 2

            Column {
                id: storageColumn
                x: Theme.space.md
                y: Theme.space.md
                width: parent.width - 2 * Theme.space.md
                spacing: Theme.space.xs

                TypeText {
                    width: parent.width
                    text: "Key storage"
                    typeRole: Theme.text.label
                    color: Theme.color.accentText
                    horizontalAlignment: Text.AlignLeft
                }

                TypeText {
                    id: keyStorageSummaryLabel
                    objectName: "boxKeyStorageSummary"
                    width: parent.width
                    text: root.keyStorageSummary
                    typeRole: Theme.text.body
                    color: Theme.color.foreground
                    horizontalAlignment: Text.AlignLeft
                    wrapMode: Text.WordWrap
                }

                Row {
                    spacing: Theme.space.xs

                    TypeText {
                        text: "Backend in use:"
                        typeRole: Theme.text.bodySm
                        color: Theme.color.mutedForeground
                    }

                    TypeText {
                        id: keyStorageBackendLabel
                        objectName: "boxKeyStorageBackend"
                        text: root.backendLabel
                        typeRole: Theme.text.bodySm
                        color: Theme.color.foreground
                    }
                }
            }
        }

        Rectangle {
            width: parent.width
            height: playbackColumn.implicitHeight + 2 * Theme.space.md
            radius: Theme.radius.xl
            color: Theme.color.card
            border.color: Theme.color.border
            border.width: 2

            Column {
                id: playbackColumn
                x: Theme.space.md
                y: Theme.space.md
                width: parent.width - 2 * Theme.space.md
                spacing: Theme.space.sm

                TypeText {
                    width: parent.width
                    text: "Playback"
                    typeRole: Theme.text.label
                    color: Theme.color.accentText
                    horizontalAlignment: Text.AlignLeft
                }

                TypeText {
                    id: refreshRateStatusLabel
                    objectName: "boxRefreshRateStatus"
                    width: parent.width
                    text: "Match the TV's refresh rate to the video."
                    typeRole: Theme.text.bodySm
                    color: Theme.color.mutedForeground
                    horizontalAlignment: Text.AlignLeft
                    wrapMode: Text.WordWrap
                }

                FocusButton {
                    id: refreshRateControl
                    objectName: "boxRefreshRateButton"
                    text: root.refreshRateButtonText
                    variant: root.refreshRateMatching ? "primary" : "secondary"
                    onActivated: root.toggleRefreshRate()
                }

                TypeText {
                    id: statusLabel
                    objectName: "boxSettingsStatus"
                    width: parent.width
                    visible: text.length > 0
                    text: root.statusText
                    typeRole: Theme.text.bodySm
                    color: Theme.color.warning
                    horizontalAlignment: Text.AlignLeft
                    wrapMode: Text.WordWrap
                }
            }
        }

        FocusButton {
            id: backControl
            objectName: "boxSettingsBack"
            text: "Back"
            variant: "ghost"
            onActivated: root.requestBack()
        }

        FocusButton {
            id: modeSwitchControl
            objectName: "boxSwitchToDesktopButton"
            text: root.modeSwitchText
            variant: "secondary"
            onActivated: root.requestSwitchToDesktop()
        }
    }
}
