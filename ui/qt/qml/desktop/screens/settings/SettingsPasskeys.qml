import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The account's passkeys. Deleting one asks for the password or TOTP step-up; adding one needs a browser. */
Rectangle {
    id: root

    property var api: null
    property var auth: null
    readonly property alias passkeys: list.items

    /** The server refuses to delete the only way an account without a password can sign in. */
    readonly property bool keepsLast: root.passkeys.length === 1 && root.auth !== null && root.auth.hasPassword === false

    readonly property alias rows: rows
    readonly property alias dialog: dialog
    readonly property alias liveReload: list
    readonly property alias errorLabel: errorLabel
    readonly property alias retryButton: retryButton
    readonly property alias emptyLabel: emptyLabel
    readonly property alias keptNote: keptNote

    implicitHeight: content.implicitHeight + 32
    height: implicitHeight
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border

    function requestDelete(passkey) {
        if (!root.keepsLast) dialog.openFor(passkey, root.passkeys.length === 1)
    }

    SettingsDates { id: dates }

    SettingsList {
        id: list
        api: root.api
        path: "/api/auth/passkey"
        failure: "Unable to load your passkeys."
        families: ["account"]
        held: dialog.busy
    }

    SettingsPasskeyDialog {
        id: dialog
        api: root.api
        auth: root.auth
        onDeleted: list.load()
    }

    Column {
        id: content
        x: 16
        y: 16
        width: parent.width - 32
        spacing: 8

        DesktopText {
            width: parent.width
            text: "Passkeys"
            typeRole: DesktopTheme.text.body
            fontWeight: 500
            color: DesktopTheme.color.cardForeground
        }

        DesktopText {
            width: parent.width
            text: "Passwordless authentication for your account"
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            width: parent.width
            visible: list.loading && !list.loaded
            text: "Loading passkeys…"
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            id: errorLabel
            objectName: "settingsPasskeysError"
            width: parent.width
            visible: list.errorMessage.length > 0
            text: list.errorMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopButton {
            id: retryButton
            objectName: "settingsPasskeysRetry"
            visible: list.errorMessage.length > 0 && !list.loading
            text: "Retry"
            size: "sm"
            variant: "ghost"
            onClicked: list.load()
        }

        DesktopText {
            id: emptyLabel
            objectName: "settingsPasskeysEmpty"
            width: parent.width
            visible: list.loaded && root.passkeys.length === 0 && list.errorMessage.length === 0
            text: "No passkeys registered yet"
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        Repeater {
            id: rows
            model: root.passkeys

            delegate: Rectangle {
                id: row
                required property var modelData
                width: content.width
                height: rowContent.implicitHeight + 16
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.border

                Row {
                    id: rowContent
                    x: 10
                    y: 8
                    width: parent.width - 20
                    spacing: 8

                    Column {
                        width: Math.max(0, parent.width - deleteButton.width - 8)
                        spacing: 2

                        DesktopText {
                            width: parent.width
                            text: row.modelData.name
                            typeRole: DesktopTheme.text.bodySm
                            fontWeight: 500
                            color: DesktopTheme.color.foreground
                            elide: Text.ElideRight
                        }

                        DesktopText {
                            objectName: "settingsPasskeyMeta-" + row.modelData.publicId
                            width: parent.width
                            text: "Created " + dates.day(row.modelData.createdAt)
                                + (row.modelData.lastUsedAt ? " · Last used " + dates.relative(row.modelData.lastUsedAt) : "")
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                    }

                    DesktopButton {
                        id: deleteButton
                        objectName: "settingsDeletePasskey-" + row.modelData.publicId
                        text: "Delete"
                        size: "sm"
                        variant: "ghost"
                        enabled: !root.keepsLast
                        onClicked: root.requestDelete(row.modelData)
                    }
                }
            }
        }

        DesktopText {
            id: keptNote
            objectName: "settingsPasskeyKept"
            width: parent.width
            visible: root.keepsLast
            text: "This passkey is the only way to sign in to your account. Add another passkey or set a password before you delete it."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }
}
