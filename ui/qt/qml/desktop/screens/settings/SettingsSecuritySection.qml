import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Current first-party authentication model, the account's passkeys and what needs the web app. */
Column {
    id: root

    property var auth: null
    property var client: null

    readonly property bool hasPassword: root.auth ? root.auth.hasPassword !== false : true
    readonly property bool totpEnabled: root.auth ? root.auth.totpEnabled === true : false
    readonly property bool guest: root.auth ? root.auth.guest === true : false
    readonly property string emailVerifiedAt: root.auth && root.auth.emailVerifiedAt ? String(root.auth.emailVerifiedAt) : ""
    readonly property string pendingEmail: root.auth && root.auth.pendingEmail ? String(root.auth.pendingEmail) : ""

    readonly property alias passwordStatusLabel: passwordStatusLabel
    readonly property alias totpStatusLabel: totpStatusLabel
    readonly property alias emailStatusLabel: emailStatusLabel
    readonly property alias totpNoteLabel: totpNoteLabel
    readonly property alias passkeyNoteLabel: passkeyNoteLabel
    readonly property alias guestNoteLabel: guestNoteLabel
    readonly property alias passkeys: passkeys

    spacing: 12

    Rectangle {
        width: root.width
        implicitHeight: securityColumn.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: securityColumn
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 8

            DesktopText {
                width: parent.width
                text: "Account security"
                typeRole: DesktopTheme.text.body
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Password sign-in with DPoP-bound sessions, optional TOTP codes for sign-in and step-up, and passkeys for signing in to the web app."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                id: passwordStatusLabel
                objectName: "settingsSecurityPasswordStatus"
                width: parent.width
                text: root.hasPassword ? "Password is set" : "Password is not set"
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                id: totpStatusLabel
                objectName: "settingsSecurityTotpStatus"
                width: parent.width
                text: root.totpEnabled
                    ? "Authenticator app (TOTP) is enabled"
                    : "Authenticator app (TOTP) is not enabled"
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                id: emailStatusLabel
                objectName: "settingsSecurityEmailStatus"
                width: parent.width
                text: root.pendingEmail.length > 0
                    ? "Email change pending for " + root.pendingEmail
                    : (root.emailVerifiedAt.length > 0
                        ? "Email address is verified"
                        : "Email address is not verified")
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.cardForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                id: guestNoteLabel
                objectName: "settingsSecurityGuestNote"
                width: parent.width
                visible: root.guest
                text: "This is a guest account. Sign in with a full account in the web app to keep your library beyond the guest session."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.warning
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Rectangle {
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            DesktopText {
                id: totpNoteLabel
                objectName: "settingsSecurityTotpNote"
                width: parent.width
                text: "TOTP codes are used when signing in and confirming sensitive changes. Setting up, enabling or disabling TOTP is not available in this client; use the web app in a browser."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                id: passkeyNoteLabel
                objectName: "settingsSecurityPasskeyNote"
                width: parent.width
                text: "Passkey sign-in, registration and passkey step-up are not available in this client; use the web app in a browser."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }
    }

    SettingsPasskeys {
        id: passkeys
        objectName: "settingsPasskeys"
        width: root.width
        client: root.client
        auth: root.auth
    }
}
