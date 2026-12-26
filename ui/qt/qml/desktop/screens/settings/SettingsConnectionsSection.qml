import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Personal access clients/connections: list, create by name and revoke.
 */
Column {
    id: root

    property var store: null
    readonly property var client: root.store ? root.store.client : null

    readonly property alias clients: clientList.rows
    readonly property alias loading: clientList.loading
    property bool creating: false
    property bool revoking: false
    readonly property alias errorMessage: clientList.errorMessage
    property string createError: ""
    property string createdNotice: ""
    property string actionError: ""
    property var revokeTarget: null

    readonly property alias read: clientList
    readonly property alias clientsRepeater: clientsRepeater
    readonly property alias nameField: nameField
    readonly property alias createButton: createButton
    readonly property alias errorLabel: errorLabel
    readonly property alias retryButton: retryButton
    readonly property alias emptyLabel: emptyLabel
    readonly property alias revokeDialog: revokeDialog
    readonly property alias revokeConfirmButton: revokeConfirmButton
    readonly property alias revokeCancelButton: revokeCancelButton

    spacing: 12

    function submitCreate() {
        if (root.creating) return
        const name = String(nameField.text).trim()
        root.creating = true
        root.createError = ""
        root.createdNotice = ""
        actions.call("account.createConnection", { name: name }, reply => {
            root.creating = false
            root.createError = reply.error
            if (!reply.ok) return
            root.createdNotice = "Connection created: " + name
            root.actionError = ""
            clientList.refresh()
            nameField.text = ""
        })
    }

    function requestRevoke(client) {
        if (!client) return
        root.revokeTarget = client
        revokeDialog.open()
    }

    function confirmRevoke() {
        if (!root.revokeTarget || root.revoking) return
        root.revoking = true
        actions.call("account.revokeConnection", { publicId: root.revokeTarget.publicId }, reply => {
            root.revoking = false
            root.actionError = reply.error
            if (!reply.ok) return
            root.createdNotice = ""
            clientList.refresh()
            revokeDialog.close()
        })
    }

    SettingsDates { id: dates }

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: clientList
        client: root.client
        name: "account.connections"
        held: root.creating || root.revoking
    }

    Rectangle {
        width: root.width
        implicitHeight: connectionsColumn.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: connectionsColumn
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 8

            DesktopText {
                width: parent.width
                text: "Connections"
                heading: true
                typeRole: DesktopTheme.text.body
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Personal access clients that can request tokens for your account."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Row {
                width: parent.width
                spacing: 8

                DesktopTextField {
                    id: nameField
                    objectName: "settingsConnectionName"
                    width: Math.max(120, parent.width - createButton.width - 8)
                    placeholderText: "Connection name"
                    maximumLength: 255
                    enabled: !root.creating
                    onAccepted: root.submitCreate()
                }

                Connections {
                    target: nameField.input
                    function onTextChanged() { root.createError = "" }
                }

                DesktopButton {
                    id: createButton
                    objectName: "settingsCreateConnection"
                    text: root.creating ? "Creating…" : "Create"
                    size: "sm"
                    variant: "primary"
                    enabled: !root.creating
                    onClicked: root.submitCreate()
                }
            }

            DesktopText {
                width: parent.width
                visible: root.loading
                text: "Loading connections…"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopErrorText {
                id: errorLabel
                objectName: "settingsConnectionsError"
                width: parent.width
                visible: root.errorMessage.length > 0 || root.createError.length > 0 || root.actionError.length > 0
                text: root.createError.length > 0 ? root.createError
                    : (root.actionError.length > 0 ? root.actionError : root.errorMessage)
                typeRole: DesktopTheme.text.caption
            }

            DesktopButton {
                id: retryButton
                objectName: "settingsConnectionsRetry"
                visible: root.errorMessage.length > 0 && !root.loading
                text: "Retry"
                size: "sm"
                variant: "ghost"
                onClicked: clientList.retry()
            }

            DesktopText {
                width: parent.width
                visible: root.createdNotice.length > 0
                text: root.createdNotice
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.success
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                id: emptyLabel
                objectName: "settingsEmptyConnections"
                width: parent.width
                visible: !root.loading && root.errorMessage.length === 0 && root.clients.length === 0
                text: "No personal access clients"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            Column {
                width: parent.width
                spacing: 6

                ArrowGroup {}

                Repeater {
                    id: clientsRepeater
                    model: root.clients
                    delegate: Rectangle {
                        readonly property var client: modelData
                        readonly property string created: dates.day(client.createdAt)
                        objectName: "settingsConnectionRow-" + String(client.publicId || "")
                        width: root.width - 32
                        height: clientContent.implicitHeight + 16
                        radius: DesktopTheme.radius.md
                        color: DesktopTheme.color.secondary
                        border.width: 1
                        border.color: DesktopTheme.color.border

                        Row {
                            id: clientContent
                            x: 10
                            y: 8
                            width: parent.width - 20
                            spacing: 8

                            Column {
                                width: Math.max(0, parent.width - revokeButton.width - 8)
                                spacing: 2

                                DesktopText {
                                    width: parent.width
                                    text: client.name ? String(client.name) : "Unnamed client"
                                    typeRole: DesktopTheme.text.bodySm
                                    fontWeight: 500
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopText {
                                    width: parent.width
                                    text: "Personal access client" + (created.length > 0 ? " · Created " + created : "")
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }

                            DesktopButton {
                                id: revokeButton
                                objectName: "settingsRevokeConnection-" + String(client.publicId || "")
                                text: "Revoke"
                                Accessible.name: "Revoke " + String(client.name || "unnamed client")
                                size: "sm"
                                variant: "ghost"
                                enabled: !root.revoking
                                onClicked: root.requestRevoke(client)
                            }
                        }
                    }
                }
            }
        }
    }

    DesktopPopup {
        id: revokeDialog
        accessibleName: "Revoke connection"
        objectName: "settingsRevokeConnectionDialog"
        parent: Overlay.overlay
        modal: true
        focus: true
        closePolicy: root.revoking ? Popup.NoAutoClose : Popup.CloseOnEscape | Popup.CloseOnPressOutside
        padding: 20
        width: Math.min(440, parent && parent.width > 0 ? parent.width - 48 : 440)
        height: Math.min(parent && parent.height > 0 ? Math.max(160, parent.height - 48) : 9999,
                       revokeColumn.implicitHeight + 40)
        x: parent ? Math.round((parent.width - width) / 2) : 0
        y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.xl
        }

        contentItem: DesktopScrollArea {
            id: dialogScroll

            Column {
                id: revokeColumn
                width: dialogScroll.availableWidth
                spacing: 12

                DesktopText {
                    width: parent.width
                    text: "Revoke connection"
                    heading: true
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.popoverForeground
                }

                DesktopText {
                    width: parent.width
                    text: "Revoke \"" + (root.revokeTarget && root.revokeTarget.name ? String(root.revokeTarget.name) : "this connection")
                        + "\"? Clients using it will no longer receive tokens."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Row {
                    anchors.right: parent.right
                    spacing: 8

                    DesktopButton {
                        id: revokeCancelButton
                        objectName: "settingsRevokeConnectionCancel"
                        text: "Cancel"
                        variant: "outline"
                        onClicked: revokeDialog.close()
                    }

                    DesktopButton {
                        id: revokeConfirmButton
                        objectName: "settingsRevokeConnectionConfirm"
                        text: "Revoke"
                        variant: "destructive"
                        enabled: !root.revoking && root.revokeTarget !== null
                        onClicked: root.confirmRevoke()
                    }
                }

            }
        }
    }
}
