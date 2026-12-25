import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Asks which app a key is for and for the password, and then shows once what the app needs. */
DesktopPopup {
    id: root
    accessibleName: root.created ? "Key for " + root.created.name : "Make a key for a music app"

    property var client: null
    property var auth: null
    property bool busy: false
    property string errorText: ""
    /** What the music app asks for, until the dialog closes. */
    property var created: null

    readonly property bool hasPassword: root.auth ? root.auth.hasPassword !== false : true
    readonly property bool totpEnabled: root.auth ? root.auth.totpEnabled === true : false
    readonly property bool signedIn: root.auth ? root.auth.authenticated !== false : true

    readonly property alias nameField: nameField
    readonly property alias passwordField: passwordField
    readonly property alias totpField: totpField
    readonly property alias serverEntry: serverEntry
    readonly property alias userEntry: userEntry
    readonly property alias keyEntry: keyEntry
    readonly property alias passwordlessNote: passwordlessNote
    readonly property alias errorLabel: errorLabel
    readonly property alias cancelButton: cancelButton
    readonly property alias confirmButton: confirmButton

    signal made()

    parent: Overlay.overlay
    modal: true
    focus: true
    closePolicy: root.busy ? Popup.NoAutoClose : Popup.CloseOnEscape
    padding: 20
    width: Math.min(456, parent && parent.width > 0 ? parent.width - 48 : 456)
    height: Math.min(parent && parent.height > 0 ? Math.max(160, parent.height - 48) : 9999,
                   contentColumn.implicitHeight + topPadding + bottomPadding)
    x: parent ? Math.round((parent.width - width) / 2) : 0
    y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
    background: Rectangle {
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.xl
    }

    /** One thing to enter in the app. */
    component Entry: Row {
        id: entry
        property alias label: value.label
        property alias text: value.text
        readonly property alias copyButton: copyButton

        width: parent.width
        spacing: 8

        function copy() {
            value.selectAll()
            value.input.copy()
            value.input.deselect()
            copiedTimer.restart()
        }

        DesktopTextField {
            id: value
            width: Math.max(0, parent.width - copyButton.width - parent.spacing)
            readOnly: true
            accessibleName: entry.label
        }

        DesktopButton {
            id: copyButton
            anchors.bottom: parent.bottom
            text: copiedTimer.running ? "Copied" : "Copy"
            Accessible.name: text + ": " + entry.label
            variant: "outline"
            onClicked: entry.copy()
        }

        Timer {
            id: copiedTimer
            interval: 2000
        }
    }

    function openDialog() {
        root.errorText = ""
        root.busy = false
        root.open()
        Qt.callLater(() => nameField.focusInput())
    }

    function submit() {
        if (root.busy || !root.hasPassword) return
        root.busy = true
        root.errorText = ""
        actions.call("account.createAppKey", {
            name: nameField.text, currentPassword: passwordField.text, totpCode: totpField.text
        }, reply => {
            root.busy = false
            if (!reply.ok) {
                root.errorText = reply.error
                // The server has seen them.
                if (reply.status > 0) root.forgetProof()
                return
            }
            root.created = reply.value
            root.forgetProof()
            root.made()
        })
    }

    function forgetProof() {
        passwordField.text = ""
        totpField.text = ""
    }

    // The shell is only hidden when the session ends, and the overlay of this dialog lies above the sign-in.
    onSignedInChanged: if (!root.signedIn) root.close()

    onClosed: {
        root.created = null
        root.forgetProof()
        nameField.text = ""
    }

    ClientActions {
        id: actions
        client: root.client
    }

    contentItem: DesktopScrollArea {
        id: dialogScroll

        Column {
            id: contentColumn
            width: dialogScroll.availableWidth
            spacing: 12

            DesktopText {
                width: parent.width
                text: root.created ? "Key for " + root.created.name : "Make a key for a music app"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.popoverForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                text: root.created
                    ? "Enter these in the app. You cannot see the key again after you close this window."
                    : "Give each app or device a key of its own, so you can revoke one without touching the others."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Entry {
                id: serverEntry
                objectName: "settingsAppKeyServer"
                visible: root.created !== null
                label: "Server address"
                text: root.created ? root.created.server : ""
            }

            Entry {
                id: userEntry
                objectName: "settingsAppKeyUser"
                visible: root.created !== null
                label: "User name"
                text: root.created ? root.created.user : ""
            }

            Entry {
                id: keyEntry
                objectName: "settingsAppKeyValue"
                visible: root.created !== null
                label: "Key, as the password"
                text: root.created ? root.created.key : ""
            }

            DesktopTextField {
                id: nameField
                objectName: "settingsAppKeyName"
                width: parent.width
                visible: root.hasPassword && root.created === null
                label: "App or device"
                placeholderText: "e.g. Phone"
                maximumLength: 255
                enabled: !root.busy
                onAccepted: passwordField.focusInput()
            }

            DesktopTextField {
                id: passwordField
                objectName: "settingsAppKeyPassword"
                width: parent.width
                visible: root.hasPassword && root.created === null
                label: "Current password"
                echoMode: TextInput.Password
                enabled: !root.busy
                onAccepted: root.submit()
            }

            DesktopTextField {
                id: totpField
                objectName: "settingsAppKeyTotp"
                width: parent.width
                visible: root.hasPassword && root.totpEnabled && root.created === null
                label: "Authentication code"
                maximumLength: 6
                placeholderText: "6-digit code"
                inputMethodHints: Qt.ImhDigitsOnly
                enabled: !root.busy
                onAccepted: root.submit()
            }

            DesktopText {
                id: passwordlessNote
                objectName: "settingsAppKeyPasswordless"
                width: parent.width
                visible: !root.hasPassword && root.created === null
                text: "This account has no password. Passkey confirmation is unavailable in the desktop client; use the web app in a browser."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                id: errorLabel
                objectName: "settingsAppKeyError"
                width: parent.width
                visible: root.errorText.length > 0
                text: root.errorText
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Row {
                anchors.right: parent.right
                spacing: 8

                DesktopButton {
                    id: cancelButton
                    objectName: "settingsAppKeyCancel"
                    visible: root.created === null
                    text: "Cancel"
                    variant: "outline"
                    enabled: !root.busy
                    onClicked: root.close()
                }

                DesktopButton {
                    id: confirmButton
                    objectName: "settingsAppKeyConfirm"
                    text: root.created ? "Done" : root.busy ? "Making the key…" : "Make a key"
                    variant: "primary"
                    enabled: !root.busy && root.hasPassword
                    onClicked: root.created ? root.close() : root.submit()
                }
            }
        }
    }
}
