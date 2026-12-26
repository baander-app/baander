import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

AuthPage {
    id: root
    objectName: "serverSetupScreen"
    property var auth: null
    property string initialUrl: ""
    property var discovery: typeof serverDiscovery !== "undefined" ? serverDiscovery : null
    readonly property var foundServers: root.discovery ? root.discovery.servers : []
    // A hidden window leaves its items visible, so both are needed.
    readonly property bool onScreen: root.visible && root.Window.window !== null && root.Window.window.visible
    signal saved()
    property alias serverInput: serverField
    property alias submitButton: submitButton
    property alias retryButton: retryButton

    title: "Connect to your server"
    subtitle: "Enter the address of the Bånder server you use."
    contentItem: Column {
        spacing: 12

        DesktopTextField {
            id: serverField
            objectName: "serverUrlField"
            width: parent.width
            label: "Server address"
            placeholderText: "https://baander.app"
            onAccepted: root.submit()
        }

        Column {
            width: parent.width
            spacing: 6
            visible: root.discovery !== null

            DesktopText {
                width: parent.width
                text: "Servers on this network"
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }

            DesktopText {
                objectName: "discoveryStatus"
                width: parent.width
                visible: root.foundServers.length === 0
                text: root.discovery && root.discovery.searching
                    ? "Searching your network for servers…" : "No servers found on your network"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Repeater {
                model: root.foundServers

                DiscoveredServerRow {
                    required property var modelData
                    required property int index
                    objectName: "discoveredServer" + index
                    width: parent.width
                    server: modelData
                    onChosen: serverField.text = modelData.url
                }
            }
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

        DesktopText {
            width: parent.width
            visible: root.auth !== null && root.auth.serverUrl && root.auth.serverUrl.length > 0
            text: "Current server: " + (root.auth && root.auth.serverUrl ? root.auth.serverUrl : "")
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            width: parent.width
            text: "Use http or https. The address is saved for the desktop app and can be changed here at any time."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }

    function submit() {
        if (!root.auth) return;
        if (root.auth.setServerUrl(serverField.text)) root.saved();
    }

    function syncDiscovery() {
        if (!root.discovery) return;
        if (root.onScreen) root.discovery.start();
        else root.discovery.stop();
    }

    onOnScreenChanged: root.syncDiscovery()
    onDiscoveryChanged: root.syncDiscovery()
    Component.onDestruction: if (root.discovery) root.discovery.stop()

    onInitialUrlChanged: {
        if (root.initialUrl.length > 0) serverField.text = root.initialUrl;
    }
    onAuthChanged: {
        if (root.auth && root.auth.serverUrl && root.auth.serverUrl.length > 0) {
            serverField.text = root.auth.serverUrl;
        }
    }
    Component.onCompleted: {
        root.syncDiscovery();
        if (root.auth && root.auth.serverUrl && root.auth.serverUrl.length > 0) {
            serverField.text = root.auth.serverUrl;
        } else if (root.initialUrl.length > 0) {
            serverField.text = root.initialUrl;
        }
    }
}
