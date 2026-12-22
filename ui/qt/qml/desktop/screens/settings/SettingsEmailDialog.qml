import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Change-email dialog with current-password and optional TOTP step-up. */
Popup {
    id: root

    property var api: null
    property var auth: null
    property bool busy: false
    property string errorText: ""

    readonly property bool totpEnabled: root.auth ? root.auth.totpEnabled === true : false
    readonly property bool hasPassword: root.auth ? root.auth.hasPassword !== false : true

    readonly property alias emailField: emailField
    readonly property alias passwordField: passwordField
    readonly property alias totpField: totpField
    readonly property alias confirmButton: confirmButton
    readonly property alias cancelButton: cancelButton
    readonly property alias errorLabel: errorLabel
    readonly property alias passwordlessNote: passwordlessNote

    signal saved(string message)
    signal changed()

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

    function openDialog() {
        root.errorText = ""
        root.busy = false
        emailField.text = root.auth && root.auth.email ? String(root.auth.email) : ""
        passwordField.text = ""
        totpField.text = ""
        root.open()
        Qt.callLater(function() { emailField.focusInput() })
    }

    function closeDialog() { root.close() }

    function submit() {
        if (root.busy) return
        const email = String(emailField.text).trim()
        if (email.length === 0 || email.indexOf("@") <= 0) {
            root.errorText = "Enter a valid email address."
            return
        }
        if (!root.hasPassword) {
            root.errorText = "Passkey confirmation is not available in the desktop client. Use the web app to change this account's email."
            return
        }
        const password = String(passwordField.text)
        if (password.length === 0) {
            root.errorText = "Enter your current password."
            return
        }
        const body = { email: email, currentPassword: password }
        if (root.totpEnabled) {
            const code = String(totpField.text).trim()
            if (code.length === 0) {
                root.errorText = "Enter the authentication code from your authenticator app."
                return
            }
            body.totpCode = code
        }
        if (!root.api || typeof root.api.put !== "function") {
            root.errorText = "The desktop API bridge is not connected."
            return
        }
        root.busy = true
        root.errorText = ""
        root.api.put("/api/auth/me/email", body, function(response) {
            root.busy = false
            if (!response || !response.ok) {
                root.errorText = response && response.error && String(response.error).length > 0
                    ? String(response.error) : "Failed to change email."
                passwordField.text = ""
                totpField.text = ""
                return
            }
            const message = response.data && response.data.data && response.data.data.message
                ? String(response.data.data.message)
                : "Check the new address for a link to confirm the change."
            if (root.auth && typeof root.auth.refreshProfile === "function") root.auth.refreshProfile()
            root.close()
            root.saved(message)
            root.changed()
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
                text: "Change email"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.popoverForeground
            }

            DesktopText {
                width: parent.width
                text: "The address changes only after you open the link sent to the new address."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopTextField {
                id: emailField
                objectName: "settingsChangeEmailField"
                width: parent.width
                label: "New email"
                placeholderText: "you@baander.app"
                inputMethodHints: Qt.ImhEmailCharactersOnly
                enabled: !root.busy && root.hasPassword
            }

            DesktopTextField {
                id: passwordField
                objectName: "settingsChangeEmailPassword"
                width: parent.width
                visible: root.hasPassword
                label: "Current password"
                echoMode: TextInput.Password
                enabled: !root.busy && root.hasPassword
                onAccepted: root.submit()
            }

            DesktopTextField {
                id: totpField
                objectName: "settingsChangeEmailTotp"
                width: parent.width
                visible: root.totpEnabled
                label: "Authentication code"
                maximumLength: 6
                placeholderText: "6-digit code"
                inputMethodHints: Qt.ImhDigitsOnly
                enabled: !root.busy
                onAccepted: root.submit()
            }

            DesktopText {
                id: passwordlessNote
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
                objectName: "settingsChangeEmailError"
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
                    objectName: "settingsChangeEmailCancel"
                    text: "Cancel"
                    variant: "outline"
                    enabled: !root.busy
                    onClicked: root.closeDialog()
                }

                DesktopButton {
                    id: confirmButton
                    objectName: "settingsChangeEmailSave"
                    text: root.busy ? "Saving…" : "Save"
                    variant: "primary"
                    enabled: !root.busy
                    onClicked: root.submit()
                }
            }
        }
    }
}
