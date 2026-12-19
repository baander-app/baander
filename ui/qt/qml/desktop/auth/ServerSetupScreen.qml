import QtQuick
import Baander.Theme

AuthPage {
    id: root
    objectName: "serverSetupScreen"
    property var auth: null
    property string initialUrl: ""
    signal saved()
    property alias serverInput: serverField
    property alias submitButton: submitButton
    property alias retryButton: retryButton

    title: "Connect to your server"
    subtitle: "Enter the address of the Bånder server you use."
    contentItem: Column {
        spacing: 12

        AuthTextField {
            id: serverField
            objectName: "serverUrlField"
            label: "Server address"
            placeholder: "https://baander.app"
        }

        AuthAlert {
            id: errorAlert
            text: root.auth && root.auth.errorMessage ? root.auth.errorMessage : ""
        }

        AuthButton {
            id: submitButton
            text: "Save and continue"
            onClicked: root.submit()
        }

        AuthButton {
            id: retryButton
            text: "Retry connection"
            primary: false
            visible: root.auth !== null && root.auth.serverUrl && root.auth.serverUrl.length > 0
            onClicked: if (root.auth) root.auth.retry()
        }

        AuthAlert {
            tone: "notice"
            text: root.auth && root.auth.notice ? root.auth.notice : ""
        }

        Text {
            width: parent.width
            visible: root.auth !== null && root.auth.serverUrl && root.auth.serverUrl.length > 0
            text: "Current server: " + (root.auth && root.auth.serverUrl ? root.auth.serverUrl : "")
            color: Theme.color.mutedForeground
            font.family: Theme.font.ui
            font.pixelSize: 12
            wrapMode: Text.WordWrap
        }

        Text {
            width: parent.width
            text: "Use http or https. The address is saved for the desktop app and can be changed here at any time."
            color: Theme.color.mutedForeground
            font.family: Theme.font.ui
            font.pixelSize: 12
            wrapMode: Text.WordWrap
        }
    }

    function submit() {
        if (!root.auth) return;
        if (root.auth.setServerUrl(serverField.text)) root.saved();
    }

    onInitialUrlChanged: {
        if (root.initialUrl.length > 0) serverField.text = root.initialUrl;
    }
    onAuthChanged: {
        if (root.auth && root.auth.serverUrl && root.auth.serverUrl.length > 0) {
            serverField.text = root.auth.serverUrl;
        }
    }
    Component.onCompleted: {
        if (root.auth && root.auth.serverUrl && root.auth.serverUrl.length > 0) {
            serverField.text = root.auth.serverUrl;
        } else if (root.initialUrl.length > 0) {
            serverField.text = root.initialUrl;
        }
    }
}
