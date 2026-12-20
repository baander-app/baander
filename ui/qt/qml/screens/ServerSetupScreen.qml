import QtQuick
import Baander.Theme
import Baander.Components

/**
 * First-run TV setup: when the box configuration has no server address, the remote enters
 * it with the on-screen keyboard and the client persists it to box.conf before sign-in.
 */
FocusScope {
    id: root
    objectName: "serverSetupScreen"

    property string serverBaseUrl: ""
    property string configPath: ""
    property string errorMessage: ""
    property var uiMode: typeof uiModeController !== "undefined" ? uiModeController : null

    property alias keyboard: keyboard
    property alias headingText: headingLabel
    property alias instructionText: instructionLabel
    property alias errorText: errorLabel
    property alias serverUrlText: serverUrlLabel
    property alias saveButton: saveButton
    property alias switchToDesktopButton: switchToDesktopButton

    signal submitted(string url)
    signal switchToDesktopRequested()

    function switchToDesktop() {
        if (root.uiMode && typeof root.uiMode.switchToDesktop === "function") root.uiMode.switchToDesktop();
        else root.switchToDesktopRequested();
    }

    function visibleActionButtons() {
        const buttons = [];
        if (saveButton.visible) buttons.push(saveButton);
        if (switchToDesktopButton.visible) buttons.push(switchToDesktopButton);
        return buttons;
    }

    function focusInitial() {
        keyboard.focusInitial();
    }

    function submit() {
        root.submitted(keyboard.text.trim());
    }

    onVisibleChanged: {
        if (visible) Qt.callLater(root.focusInitial);
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Up && (saveButton.activeFocus || switchToDesktopButton.activeFocus)) {
            keyboard.focusInitial();
            event.accepted = true;
            return;
        }
        if (event.key !== Qt.Key_Left && event.key !== Qt.Key_Right) return;
        if (!saveButton.activeFocus && !switchToDesktopButton.activeFocus) return;
        const buttons = root.visibleActionButtons();
        if (buttons.length < 2) return;
        let index = 0;
        for (let i = 0; i < buttons.length; ++i) if (buttons[i].activeFocus) index = i;
        index = (index + (event.key === Qt.Key_Right ? 1 : buttons.length - 1)) % buttons.length;
        buttons[index].forceActiveFocus();
        event.accepted = true;
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Row {
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.bottom: parent.bottom
        anchors.leftMargin: Theme.safeArea.horizontal
        anchors.rightMargin: Theme.safeArea.horizontal
        anchors.topMargin: Theme.safeArea.vertical
        anchors.bottomMargin: Theme.safeArea.vertical
        spacing: Theme.space.md

        Column {
            id: infoColumn
            width: Math.max(0, parent.width - keyboard.width - Theme.space.md)
            anchors.verticalCenter: parent.verticalCenter
            spacing: Theme.space.md

            TypeText {
                width: parent.width
                text: "Bånder"
                typeRole: Theme.text.label
                color: Theme.color.accentText
                horizontalAlignment: Text.AlignLeft
            }

            TypeText {
                id: headingLabel
                width: parent.width
                text: "Connect to your server"
                typeRole: Theme.text.title
                color: Theme.color.foreground
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            TypeText {
                id: instructionLabel
                width: parent.width
                text: "Enter the address of the Bånder server, then select Save."
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            TypeText {
                id: serverUrlLabel
                objectName: "serverSetupServerUrl"
                width: parent.width
                visible: root.serverBaseUrl.length > 0
                text: root.serverBaseUrl
                typeRole: Theme.text.bodySm
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            TypeText {
                id: errorLabel
                objectName: "serverSetupError"
                width: parent.width
                visible: text.length > 0
                text: root.errorMessage
                typeRole: Theme.text.body
                color: Theme.color.warning
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            TypeText {
                width: parent.width
                visible: root.configPath.length > 0
                text: "Saved to " + root.configPath
                typeRole: Theme.text.bodySm
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            Row {
                spacing: Theme.space.sm

                FocusButton {
                    id: saveButton
                    objectName: "serverSetupSaveButton"
                    text: "Save"
                    variant: "primary"
                    onActivated: root.submit()
                }

                FocusButton {
                    id: switchToDesktopButton
                    objectName: "serverSetupSwitchToDesktopButton"
                    text: "Switch to desktop mode"
                    variant: "secondary"
                    onActivated: root.switchToDesktop()
                }
            }
        }

        OnScreenKeyboard {
            id: keyboard
            objectName: "serverSetupKeyboard"
            width: implicitWidth
            height: implicitHeight
            anchors.verticalCenter: parent.verticalCenter
            layout: "url"
            resultsPreview: false
            placeholder: "https://baander.app"
            columns: 6
            keyWidth: 160
            keyHeight: 64
            keyGap: Theme.space.sm
            allowFocusExit: true

            onFocusExitRequested: function(direction) {
                if (direction === "down") saveButton.forceActiveFocus();
            }
        }
    }
}
