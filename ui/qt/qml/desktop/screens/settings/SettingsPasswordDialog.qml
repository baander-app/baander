import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Change-password dialog with current-password and optional TOTP step-up. */
DesktopPopup {
    id: root
    accessibleName: "Change password"

    property var client: null
    property var auth: null
    property bool busy: false
    property string errorText: ""

    readonly property bool totpEnabled: root.auth ? root.auth.totpEnabled === true : false
    readonly property bool hasPassword: root.auth ? root.auth.hasPassword !== false : true

    readonly property alias newPasswordField: newPasswordField
    readonly property alias confirmPasswordField: confirmPasswordField
    readonly property alias currentPasswordField: currentPasswordField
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
        root.open()
        Qt.callLater(function() { newPasswordField.focusInput() })
    }

    function closeDialog() { root.close() }

    function submit() {
        if (root.busy) return
        root.busy = true
        root.errorText = ""
        actions.call("account.changePassword", {
            newPassword: newPasswordField.text, repeatedPassword: confirmPasswordField.text,
            currentPassword: currentPasswordField.text, totpCode: totpField.text
        }, reply => {
            root.busy = false
            if (!reply.ok) {
                root.errorText = reply.error
                // The server has seen them.
                if (reply.status > 0) root.forgetProof()
                return
            }
            root.close()
            root.saved(reply.value.message)
            root.changed()
        })
    }

    function forgetProof() {
        currentPasswordField.text = ""
        totpField.text = ""
    }

    onClosed: {
        newPasswordField.text = ""
        confirmPasswordField.text = ""
        root.forgetProof()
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
                text: "Change password"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.popoverForeground
            }

            DesktopText {
                width: parent.width
                text: "Choose a new password. This signs you out on your other devices and apps."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopTextField {
                id: newPasswordField
                objectName: "settingsNewPasswordField"
                width: parent.width
                label: "New password"
                echoMode: TextInput.Password
                maximumLength: 255
                enabled: !root.busy
            }

            DesktopTextField {
                id: confirmPasswordField
                objectName: "settingsConfirmPasswordField"
                width: parent.width
                label: "Confirm new password"
                echoMode: TextInput.Password
                maximumLength: 255
                enabled: !root.busy
            }

            DesktopTextField {
                id: currentPasswordField
                objectName: "settingsCurrentPasswordField"
                width: parent.width
                visible: root.hasPassword
                label: "Current password"
                echoMode: TextInput.Password
                enabled: !root.busy && root.hasPassword
                onAccepted: root.submit()
            }

            DesktopTextField {
                id: totpField
                objectName: "settingsChangePasswordTotp"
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
                objectName: "settingsChangePasswordError"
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
                    objectName: "settingsChangePasswordCancel"
                    text: "Cancel"
                    variant: "outline"
                    enabled: !root.busy
                    onClicked: root.closeDialog()
                }

                DesktopButton {
                    id: confirmButton
                    objectName: "settingsChangePasswordSave"
                    text: root.busy ? "Saving…" : "Save"
                    variant: "primary"
                    enabled: !root.busy
                    onClicked: root.submit()
                }
            }
        }
    }
}
