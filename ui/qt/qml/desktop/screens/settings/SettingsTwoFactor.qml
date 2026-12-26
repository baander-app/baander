import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Turns two-factor sign-in with an authenticator app on and off. */
Rectangle {
    id: root

    property var client: null
    property var auth: null

    readonly property bool enabledForAccount: root.auth ? root.auth.totpEnabled === true : false

    readonly property alias statusLabel: statusLabel
    readonly property alias changeButton: changeButton
    readonly property alias noticeLabel: noticeLabel
    readonly property alias dialog: dialog

    implicitHeight: content.implicitHeight + 32
    height: implicitHeight
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border

    SettingsTwoFactorDialog {
        id: dialog
        client: root.client
        auth: root.auth
        onChanged: message => noticeLabel.text = message
    }

    Column {
        id: content
        x: 16
        y: 16
        width: parent.width - 32
        spacing: 8

        Item {
            width: parent.width
            height: Math.max(texts.implicitHeight, changeButton.height)

            Column {
                id: texts
                anchors.verticalCenter: parent.verticalCenter
                width: parent.width - changeButton.width - 12
                spacing: 4

                DesktopText {
                    width: parent.width
                    text: "Two-factor sign-in"
                    heading: true
                    typeRole: DesktopTheme.text.body
                    fontWeight: 500
                    color: DesktopTheme.color.cardForeground
                }

                DesktopText {
                    id: statusLabel
                    objectName: "settingsTwoFactorStatus"
                    width: parent.width
                    text: root.enabledForAccount
                        ? "On. When you log in with your password, Bånder also asks for a code from your authenticator app."
                        : "Off. Turn it on and Bånder also asks for a code from an authenticator app when you log in with your password."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopButton {
                id: changeButton
                objectName: "settingsTwoFactorChange"
                anchors.right: parent.right
                anchors.verticalCenter: parent.verticalCenter
                text: root.enabledForAccount ? "Turn off" : "Set up"
                variant: "outline"
                onClicked: {
                    noticeLabel.text = ""
                    dialog.openDialog()
                }
            }
        }

        DesktopText {
            id: noticeLabel
            objectName: "settingsTwoFactorNotice"
            width: parent.width
            visible: text.length > 0
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.success
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }
}
