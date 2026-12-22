import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Confirms the deletion of a passkey with the current password and, when it is on, a TOTP code. */
Popup {
    id: root

    property var api: null
    property var auth: null
    property var passkey: null
    property bool onlyPasskey: false
    property bool busy: false
    property string errorText: ""

    readonly property bool totpEnabled: root.auth ? root.auth.totpEnabled === true : false
    readonly property bool hasPassword: root.auth ? root.auth.hasPassword !== false : true

    readonly property alias descriptionLabel: descriptionLabel
    readonly property alias passwordField: passwordField
    readonly property alias totpField: totpField
    readonly property alias confirmButton: confirmButton
    readonly property alias cancelButton: cancelButton
    readonly property alias errorLabel: errorLabel
    readonly property alias passwordlessNote: passwordlessNote

    signal deleted()

    parent: Overlay.overlay
    modal: true
    focus: true
    closePolicy: Popup.CloseOnEscape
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

    function openFor(passkey, onlyPasskey) {
        root.passkey = passkey
        root.onlyPasskey = onlyPasskey
        root.errorText = ""
        root.busy = false
        passwordField.text = ""
        totpField.text = ""
        root.open()
        Qt.callLater(() => passwordField.focusInput())
    }

    function submit() {
        if (root.busy || !root.hasPassword) return
        const body = { currentPassword: String(passwordField.text) }
        if (body.currentPassword.length === 0) {
            root.errorText = "Enter your current password."
            return
        }
        if (root.totpEnabled) {
            body.totpCode = String(totpField.text).trim()
            if (body.totpCode.length === 0) {
                root.errorText = "Enter the authentication code from your authenticator app."
                return
            }
        }
        root.busy = true
        root.errorText = ""
        root.api.remove("/api/auth/passkey/" + encodeURIComponent(root.passkey.publicId), body, function(response) {
            root.busy = false
            if (!response.ok) {
                root.errorText = response.error || "Failed to delete passkey."
                passwordField.text = ""
                totpField.text = ""
                return
            }
            root.close()
            root.deleted()
        })
    }

    contentItem: DesktopScrollArea {
        id: dialogScroll

        Column {
            id: contentColumn
            width: dialogScroll.availableWidth
            spacing: 12

            DesktopText {
                width: parent.width
                text: "Delete passkey"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.popoverForeground
            }

            DesktopText {
                id: descriptionLabel
                objectName: "settingsDeletePasskeyDescription"
                width: parent.width
                text: (root.onlyPasskey
                       ? "This is your only passkey. Deleting it means you could lose access to your account. Make sure you have another way to sign in."
                       : "Are you sure you want to delete \"" + (root.passkey ? root.passkey.name : "") + "\"?")
                    + " This signs you out on your other devices and apps."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopTextField {
                id: passwordField
                objectName: "settingsDeletePasskeyPassword"
                width: parent.width
                visible: root.hasPassword
                label: "Current password"
                echoMode: TextInput.Password
                enabled: !root.busy
                onAccepted: root.submit()
            }

            DesktopTextField {
                id: totpField
                objectName: "settingsDeletePasskeyTotp"
                width: parent.width
                visible: root.hasPassword && root.totpEnabled
                label: "Authentication code"
                maximumLength: 6
                placeholderText: "6-digit code"
                inputMethodHints: Qt.ImhDigitsOnly
                enabled: !root.busy
                onAccepted: root.submit()
            }

            DesktopText {
                id: passwordlessNote
                objectName: "settingsDeletePasskeyPasswordless"
                width: parent.width
                visible: !root.hasPassword
                text: "This account has no password. Passkey confirmation is unavailable in the desktop client; use the web app in a browser."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                id: errorLabel
                objectName: "settingsDeletePasskeyError"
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
                    objectName: "settingsDeletePasskeyCancel"
                    text: "Cancel"
                    variant: "outline"
                    enabled: !root.busy
                    onClicked: root.close()
                }

                DesktopButton {
                    id: confirmButton
                    objectName: "settingsDeletePasskeyConfirm"
                    text: root.busy ? "Deleting…" : "Delete"
                    variant: "destructive"
                    enabled: !root.busy && root.hasPassword
                    onClicked: root.submit()
                }
            }
        }
    }
}
