import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The keys that sign the member's music apps in to the Subsonic-compatible API, one per app. */
Rectangle {
    id: root

    property var client: null
    property var auth: null
    readonly property alias keys: list.rows

    property var revokeTarget: null
    property bool revoking: false
    property string revokeError: ""

    readonly property alias rows: rows
    readonly property alias read: list
    readonly property alias makeButton: makeButton
    readonly property alias errorLabel: errorLabel
    readonly property alias retryButton: retryButton
    readonly property alias emptyLabel: emptyLabel
    readonly property alias dialog: dialog
    readonly property alias revokeDialog: revokeDialog

    implicitHeight: content.implicitHeight + 32
    height: implicitHeight
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border

    function requestRevoke(key) {
        root.revokeTarget = key
        revokeDialog.open()
    }

    function revoke() {
        if (root.revoking) return
        root.revoking = true
        root.revokeError = ""
        actions.call("account.revokeAppKey", { publicId: root.revokeTarget.publicId }, reply => {
            root.revoking = false
            root.revokeError = reply.error
            if (reply.ok) list.refresh()
        })
    }

    SettingsDates { id: dates }

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: list
        client: root.client
        name: "account.appKeys"
        held: dialog.busy || root.revoking
    }

    SettingsAppKeyDialog {
        id: dialog
        client: root.client
        auth: root.auth
        onMade: list.refresh()
    }

    DesktopDialog {
        id: revokeDialog
        objectName: "settingsRevokeAppKeyDialog"
        parent: Overlay.overlay
        title: "Revoke the key for " + (root.revokeTarget ? root.revokeTarget.name : "") + "?"
        message: "The app can no longer play from this server until you give it a new key."
        confirmText: "Revoke"
        danger: true
        onAccepted: root.revoke()
    }

    Column {
        id: content
        x: 16
        y: 16
        width: parent.width - 32
        spacing: 8

        Row {
            width: parent.width
            spacing: 8

            Column {
                width: Math.max(0, parent.width - makeButton.width - parent.spacing)
                spacing: 4

                DesktopText {
                    width: parent.width
                    text: "App keys"
                    typeRole: DesktopTheme.text.body
                    fontWeight: 500
                    color: DesktopTheme.color.cardForeground
                }

                DesktopText {
                    width: parent.width
                    text: "Music apps made for Subsonic servers can play from your libraries. Make a key for each app and enter it there as the password."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopButton {
                id: makeButton
                objectName: "settingsMakeAppKey"
                anchors.verticalCenter: parent.verticalCenter
                text: "Make a key"
                size: "sm"
                variant: "outline"
                onClicked: dialog.openDialog()
            }
        }

        DesktopText {
            width: parent.width
            visible: list.loading && root.keys.length === 0
            text: "Loading app keys…"
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            id: errorLabel
            objectName: "settingsAppKeysError"
            width: parent.width
            visible: text.length > 0
            text: root.revokeError.length > 0 ? root.revokeError : list.errorMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopButton {
            id: retryButton
            objectName: "settingsAppKeysRetry"
            visible: list.errorMessage.length > 0 && !list.loading
            text: "Retry"
            size: "sm"
            variant: "ghost"
            onClicked: list.retry()
        }

        DesktopText {
            id: emptyLabel
            objectName: "settingsAppKeysEmpty"
            width: parent.width
            visible: list.empty
            text: "No app keys yet"
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        ArrowGroup {}

        Repeater {
            id: rows
            model: root.keys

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
                        width: Math.max(0, parent.width - revokeButton.width - 8)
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
                            objectName: "settingsAppKeyMeta-" + row.modelData.publicId
                            width: parent.width
                            text: "Made " + dates.day(row.modelData.createdAt)
                                + (row.modelData.lastUsedAt ? " · Last used " + dates.relative(row.modelData.lastUsedAt) : " · Not used yet")
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                    }

                    DesktopButton {
                        id: revokeButton
                        objectName: "settingsRevokeAppKey-" + row.modelData.publicId
                        text: "Revoke"
                        Accessible.name: "Revoke the key for " + row.modelData.name
                        size: "sm"
                        variant: "ghost"
                        enabled: !root.revoking
                        onClicked: root.requestRevoke(row.modelData)
                    }
                }
            }
        }

        DesktopText {
            width: parent.width
            visible: root.keys.length > 0
            text: "Every key ends when you change your password, two-factor sign-in, a passkey or your email address."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }
}
