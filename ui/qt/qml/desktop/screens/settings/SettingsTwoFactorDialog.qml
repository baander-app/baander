import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Screens

/**
 * Asks for the password, and then turns two-factor sign-in off, or shows what an authenticator app needs
 * and asks for its first code. The server turns it on only with that code, so closing the dialog before
 * leaves the account as it was.
 */
DesktopPopup {
    id: root
    accessibleName: "Two-factor authentication"

    property var client: null
    property var auth: null
    property bool busy: false
    property string errorText: ""
    /** Whether this dialog turns it off. It stays so while the account changes under the open dialog. */
    property bool turnsOff: false
    /** What the authenticator app needs, until the dialog closes. */
    property var setup: null

    readonly property bool hasPassword: root.auth ? root.auth.hasPassword !== false : true
    readonly property bool scanning: root.setup !== null
    readonly property bool signedIn: root.auth ? root.auth.authenticated !== false : true

    readonly property alias passwordField: passwordField
    readonly property alias codeField: codeField
    readonly property alias keyField: keyField
    readonly property alias qrCode: qrCode
    readonly property alias passwordlessNote: passwordlessNote
    readonly property alias errorLabel: errorLabel
    readonly property alias cancelButton: cancelButton
    readonly property alias confirmButton: confirmButton

    signal changed(string message)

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

    function openDialog() {
        root.turnsOff = root.auth ? root.auth.totpEnabled === true : false
        root.errorText = ""
        root.busy = false
        root.open()
        Qt.callLater(() => passwordField.focusInput())
    }

    function submit() {
        if (root.busy || !root.hasPassword) return
        if (root.scanning) {
            root.send("account.enableTotp", { code: codeField.text }, root.finish)
        } else if (root.turnsOff) {
            root.send("account.disableTotp", { currentPassword: passwordField.text, totpCode: codeField.text }, root.finish)
        } else {
            root.send("account.startTotpSetup", { currentPassword: passwordField.text }, value => {
                root.setup = value
                root.forgetProof()
                Qt.callLater(() => codeField.focusInput())
            })
        }
    }

    function send(name, parameters, accepted) {
        root.busy = true
        root.errorText = ""
        actions.call(name, parameters, reply => {
            root.busy = false
            if (reply.ok) return accepted(reply.value)
            root.errorText = reply.error
            // The server has seen them.
            if (reply.status > 0) root.forgetProof()
        })
    }

    function finish(value) {
        root.close()
        root.changed(value.message)
    }

    function forgetProof() {
        passwordField.text = ""
        codeField.text = ""
    }

    // The shell is only hidden when the session ends, and the overlay of this dialog lies above the sign-in.
    onSignedInChanged: if (!root.signedIn) root.close()

    onClosed: {
        root.setup = null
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
                text: root.scanning ? "Add Bånder to your authenticator app"
                    : root.turnsOff ? "Turn off two-factor sign-in" : "Set up two-factor sign-in"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.popoverForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                text: root.scanning
                    ? "Scan the code with the app, then enter the six digits it shows. This signs you out on your other devices and apps."
                    : root.turnsOff
                        ? "Your password alone is then enough to log in. This signs you out on your other devices and apps."
                        : "You need an authenticator app on your phone. First confirm that it is you."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            QrCodeView {
                id: qrCode
                objectName: "settingsTwoFactorQrCode"
                anchors.horizontalCenter: parent.horizontalCenter
                width: 200
                height: 200
                visible: root.scanning && hasMatrix
                matrix: root.scanning ? root.setup.qr : []
                Accessible.role: Accessible.Graphic
                Accessible.name: "QR code for your authenticator app"
            }

            DesktopTextArea {
                id: keyField
                objectName: "settingsTwoFactorKey"
                width: parent.width
                visible: root.scanning
                label: "If you cannot scan it, enter this key in the app"
                readOnly: true
                wrapMode: TextEdit.WordWrap
                text: root.scanning ? root.setup.key : ""
                onEscapePressed: if (!root.busy) root.close()
            }

            DesktopTextField {
                id: passwordField
                objectName: "settingsTwoFactorPassword"
                width: parent.width
                visible: root.hasPassword && !root.scanning
                label: "Current password"
                echoMode: TextInput.Password
                enabled: !root.busy
                onAccepted: root.submit()
            }

            DesktopTextField {
                id: codeField
                objectName: "settingsTwoFactorCode"
                width: parent.width
                visible: root.hasPassword && (root.scanning || root.turnsOff)
                label: "Authentication code"
                maximumLength: 7
                placeholderText: "6-digit code"
                inputMethodHints: Qt.ImhDigitsOnly
                enabled: !root.busy
                onAccepted: root.submit()
            }

            DesktopText {
                id: passwordlessNote
                objectName: "settingsTwoFactorPasswordless"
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
                objectName: "settingsTwoFactorError"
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
                    objectName: "settingsTwoFactorCancel"
                    text: "Cancel"
                    variant: "outline"
                    enabled: !root.busy
                    onClicked: root.close()
                }

                DesktopButton {
                    id: confirmButton
                    objectName: "settingsTwoFactorConfirm"
                    text: root.scanning ? "Turn on" : root.turnsOff ? "Turn off" : "Continue"
                    variant: root.turnsOff ? "destructive" : "primary"
                    enabled: !root.busy && root.hasPassword
                    onClicked: root.submit()
                }
            }
        }
    }
}
