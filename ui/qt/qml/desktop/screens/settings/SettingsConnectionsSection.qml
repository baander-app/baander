import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Personal access clients/connections (`/api/oauth/clients/`): list, create by name and revoke.
 */
Column {
    id: root

    property var store: null
    readonly property var api: root.store ? root.store.api : null

    property var clients: []
    property bool loading: false
    property bool creating: false
    property bool revoking: false
    property bool ready: false
    property string errorMessage: ""
    property string createError: ""
    property string createdNotice: ""
    property string actionError: ""
    property var revokeTarget: null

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

    function errorText(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error)
        if (response && response.status > 0) return fallback + " (HTTP " + response.status + ")."
        return fallback
    }

    function httpDelete(path, done) {
        if (!root.api || (typeof root.api.remove !== "function" && typeof root.api.del !== "function")) {
            done({ ok: false, error: "The desktop API bridge is not connected." })
            return
        }
        if (typeof root.api.remove === "function") root.api.remove(path, {}, done)
        else root.api.del(path, {}, done)
    }

    function loadClients() {
        if (!root.api || typeof root.api.get !== "function") return
        root.loading = true
        root.errorMessage = ""
        root.api.get("/api/oauth/clients/", function(response) {
            root.loading = false
            if (!response || !response.ok) {
                root.errorMessage = root.errorText(response, "Unable to load your connections.")
                return
            }
            const list = response.data && Array.isArray(response.data.data) ? response.data.data : []
            root.clients = list
        })
    }

    function createClient(name, done) {
        if (!root.api || typeof root.api.post !== "function") {
            if (done) done(false, "The desktop API bridge is not connected.")
            return
        }
        const trimmed = String(name === undefined || name === null ? "" : name).trim()
        if (trimmed.length === 0) {
            root.createError = "Enter a name for the connection."
            if (done) done(false, root.createError)
            return
        }
        if (trimmed.length > 255) {
            root.createError = "Use at most 255 characters."
            if (done) done(false, root.createError)
            return
        }
        root.creating = true
        root.createError = ""
        root.createdNotice = ""
        root.api.post("/api/oauth/clients/", { name: trimmed }, function(response) {
            root.creating = false
            if (!response || !response.ok) {
                const message = root.errorText(response, "Unable to create the connection.")
                root.createError = message
                if (done) done(false, message)
                return
            }
            root.createdNotice = "Connection created: " + trimmed
            root.actionError = ""
            root.loadClients()
            if (done) done(true, "")
        })
    }

    function revokeClient(publicId, done) {
        if (!publicId) return
        root.revoking = true
        root.httpDelete("/api/oauth/clients/" + encodeURIComponent(publicId), function(response) {
            root.revoking = false
            if (!response || !response.ok) {
                const message = root.errorText(response, "Unable to revoke this connection.")
                root.actionError = message
                if (done) done(false, message)
                return
            }
            root.actionError = ""
            root.createdNotice = ""
            root.loadClients()
            if (done) done(true, "")
        })
    }

    function submitCreate() {
        if (root.creating) return
        root.createClient(nameField.text, function(ok, message) {
            if (ok) nameField.text = ""
        })
    }

    function requestRevoke(client) {
        if (!client) return
        root.revokeTarget = client
        revokeDialog.open()
    }

    function confirmRevoke() {
        if (!root.revokeTarget || root.revoking) return
        root.revokeClient(root.revokeTarget.publicId, function(ok, message) {
            if (ok) revokeDialog.close()
        })
    }

    function formatDate(iso) {
        if (!iso) return ""
        const parsed = Date.parse(String(iso))
        if (isNaN(parsed)) return ""
        return new Date(parsed).toLocaleDateString(Qt.locale(), "MMM d, yyyy")
    }

    onApiChanged: if (root.ready) root.loadClients()
    Component.onCompleted: {
        root.ready = true
        if (root.api) root.loadClients()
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

            DesktopText {
                id: errorLabel
                objectName: "settingsConnectionsError"
                width: parent.width
                visible: root.errorMessage.length > 0 || root.createError.length > 0 || root.actionError.length > 0
                text: root.createError.length > 0 ? root.createError
                    : (root.actionError.length > 0 ? root.actionError : root.errorMessage)
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopButton {
                id: retryButton
                objectName: "settingsConnectionsRetry"
                visible: root.errorMessage.length > 0 && !root.loading
                text: "Retry"
                size: "sm"
                variant: "ghost"
                onClicked: root.loadClients()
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

                Repeater {
                    id: clientsRepeater
                    model: root.clients
                    delegate: Rectangle {
                        readonly property var client: modelData
                        readonly property string created: root.formatDate(client.createdAt)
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

    Popup {
        id: revokeDialog
        objectName: "settingsRevokeConnectionDialog"
        modal: true
        focus: true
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
