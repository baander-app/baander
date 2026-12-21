import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "ops"

/** Super-admin party oversight: running parties with their members and all party rooms. */
OpsPage {
    id: root
    routeName: "admin.parties"
    title: "Parties"
    subtitle: "Running watch parties and jams, their members, and party rooms."
    iconName: "admin"
    requiresSuperAdmin: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    property bool _started: false
    property var parties: []
    property bool partiesLoading: false
    property string partiesError: ""
    property var rooms: []
    property bool roomsLoading: false
    property string roomsError: ""

    property string actionMessage: ""
    property string actionKind: "info"
    property bool deleting: false

    property string dialogAction: ""
    property string dialogPartyId: ""
    property string dialogUserId: ""
    property string dialogRoomId: ""
    property string dialogTitleText: ""
    property string dialogMessageText: ""
    property string dialogConfirmText: "Confirm"
    property bool dialogOpen: false

    function start() {
        if (root._started || !root.allowed) return
        root._started = true
        root.loadAll()
    }
    Component.onCompleted: root.start()
    onAllowedChanged: if (root.allowed) root.start()

    function loadAll() {
        loadParties()
        loadRooms()
    }

    function loadParties() {
        root.partiesLoading = true
        root.partiesError = ""
        net.get("/api/admin/parties", {}, function(response) {
            root.partiesLoading = false
            if (!response || !response.ok) {
                root.partiesError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response)
            root.parties = Array.isArray(data) ? data : []
        })
    }

    function loadRooms() {
        root.roomsLoading = true
        root.roomsError = ""
        net.get("/api/admin/party-rooms", {}, function(response) {
            root.roomsLoading = false
            if (!response || !response.ok) {
                root.roomsError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response)
            root.rooms = Array.isArray(data) ? data : []
        })
    }

    function askEndParty(party) {
        if (!party) return
        root.dialogAction = "endParty"
        root.dialogPartyId = String(party.publicId || "")
        root.dialogUserId = ""
        root.dialogRoomId = ""
        root.dialogTitleText = "End party?"
        root.dialogMessageText = "End this " + String(party.kind || "party") + " for every member? This cannot be undone."
        root.dialogConfirmText = "End Party"
        root.dialogOpen = true
    }

    function askRemoveMember(partyId, userId, memberName) {
        if (!partyId || !userId) return
        root.dialogAction = "removeMember"
        root.dialogPartyId = String(partyId || "")
        root.dialogUserId = String(userId || "")
        root.dialogRoomId = ""
        root.dialogTitleText = "Remove party member?"
        root.dialogMessageText = "Remove " + String(memberName || "this member")
            + " from the party? They will be barred from joining again."
        root.dialogConfirmText = "Remove Member"
        root.dialogOpen = true
    }

    function askDeleteRoom(room) {
        if (!room) return
        root.dialogAction = "deleteRoom"
        root.dialogPartyId = ""
        root.dialogUserId = ""
        root.dialogRoomId = String(room.publicId || "")
        root.dialogTitleText = "Delete party room?"
        root.dialogMessageText = "Delete room " + String(room.name || "") + "? This cannot be undone."
        root.dialogConfirmText = "Delete Room"
        root.dialogOpen = true
    }

    function runConfirmAction() {
        const action = root.dialogAction
        const partyId = root.dialogPartyId
        const userId = root.dialogUserId
        const roomId = root.dialogRoomId
        root.dialogOpen = false
        root.dialogAction = ""
        let path = ""
        let successText = ""
        if (action === "endParty") {
            path = "/api/admin/parties/" + encodeURIComponent(partyId)
            successText = "Party ended."
        } else if (action === "removeMember") {
            path = "/api/admin/parties/" + encodeURIComponent(partyId) + "/members/" + encodeURIComponent(userId)
            successText = "Member removed from the party."
        } else if (action === "deleteRoom") {
            path = "/api/admin/party-rooms/" + encodeURIComponent(roomId)
            successText = "Party room deleted."
        } else {
            return
        }
        root.deleting = true
        root.actionMessage = ""
        net.remove(path, {}, function(response) {
            root.deleting = false
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Request failed: " + fmt.apiError(response)
            } else {
                root.actionKind = "success"
                root.actionMessage = successText
            }
            root.loadAll()
        })
    }

    function roleLabel(role) {
        return String(role || "") === "host" ? "Host" : "Member"
    }

    function stateLabel(state) {
        const value = String(state || "")
        if (value === "following") return "Following"
        if (value === "stepped_out") return "Stepped out"
        if (value === "away") return "Away"
        return value
    }

    function playbackLabel(state) {
        const value = String(state || "")
        if (value === "playing") return "Playing"
        if (value === "paused") return "Paused"
        if (value === "stopped") return "Stopped"
        return value
    }

    function kindLabel(kind) {
        const value = String(kind || "")
        if (value === "watch") return "Watch party"
        if (value === "jam") return "Jam"
        return value
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            Row {
                spacing: 8
                DesktopButton {
                    objectName: "partiesRefresh"
                    text: "Refresh"
                    size: "sm"
                    variant: "secondary"
                    iconName: "refresh"
                    onClicked: root.loadAll()
                }
            }

            OpsNotice {
                objectName: "partiesActionNotice"
                width: parent.width
                text: root.actionMessage
                kind: root.actionKind
            }

            // Running parties
            Column {
                width: parent.width
                spacing: 8

                DesktopText {
                    text: "Running parties"
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.foreground
                }

                Row {
                    visible: root.partiesLoading
                    spacing: 8
                    DesktopSpinner { width: 16; height: 16 }
                    DesktopText { text: "Loading parties..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                }

                OpsNotice {
                    objectName: "partiesLoadError"
                    width: parent.width
                    visible: root.partiesError.length > 0
                    text: root.partiesError.length > 0 ? "Failed to load parties: " + root.partiesError : ""
                    kind: "error"
                    actionText: "Retry"
                    onActionActivated: root.loadParties()
                }

                DesktopText {
                    visible: !root.partiesLoading && root.partiesError.length === 0 && root.parties.length === 0
                    text: "No parties are running."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                Repeater {
                    model: root.parties
                    delegate: DesktopCard {
                        objectName: "partyCard-" + String(modelData.publicId)
                        width: parent.width
                        title: root.kindLabel(modelData.kind)

                        Column {
                            width: parent.width
                            spacing: 8

                            RowLayout {
                                width: parent.width
                                spacing: 10
                                Column {
                                    Layout.fillWidth: true
                                    Layout.minimumWidth: 0
                                    spacing: 2
                                    DesktopText {
                                        width: parent.width
                                        text: modelData.currentItem ? String(modelData.currentItem.title || "") : "Nothing playing"
                                        typeRole: DesktopTheme.text.subtitle
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }
                                    DesktopText {
                                        width: parent.width
                                        visible: modelData.currentItem && modelData.currentItem.subtitle
                                        text: modelData.currentItem && modelData.currentItem.subtitle ? String(modelData.currentItem.subtitle) : ""
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }
                                }
                                DesktopButton {
                                    objectName: "partyEndButton-" + String(modelData.publicId)
                                    Layout.alignment: Qt.AlignVCenter
                                    text: "End Party"
                                    size: "sm"
                                    variant: "destructive"
                                    onClicked: root.askEndParty(modelData)
                                }
                            }

                            Grid {
                                id: statsGrid
                                width: parent.width
                                columns: width >= 520 ? 3 : 2
                                columnSpacing: 16
                                rowSpacing: 6
                                OpsKeyValue {
                                    width: (statsGrid.width - statsGrid.columnSpacing * (statsGrid.columns - 1)) / statsGrid.columns
                                    label: "Host"
                                    value: modelData.hostName ? String(modelData.hostName) : "No host"
                                }
                                OpsKeyValue {
                                    width: (statsGrid.width - statsGrid.columnSpacing * (statsGrid.columns - 1)) / statsGrid.columns
                                    label: "Room"
                                    value: modelData.roomName ? String(modelData.roomName) : "No room"
                                }
                                OpsKeyValue {
                                    width: (statsGrid.width - statsGrid.columnSpacing * (statsGrid.columns - 1)) / statsGrid.columns
                                    label: "Playback"
                                    value: root.playbackLabel(modelData.playbackState)
                                }
                                OpsKeyValue {
                                    width: (statsGrid.width - statsGrid.columnSpacing * (statsGrid.columns - 1)) / statsGrid.columns
                                    label: "Running time"
                                    value: fmt.durationSeconds(modelData.runningSeconds)
                                }
                                OpsKeyValue {
                                    width: (statsGrid.width - statsGrid.columnSpacing * (statsGrid.columns - 1)) / statsGrid.columns
                                    label: "Members"
                                    value: String(modelData.members && modelData.members.length !== undefined ? modelData.members.length : 0)
                                        + " / " + String(modelData.maxMembers)
                                }
                                OpsKeyValue {
                                    width: (statsGrid.width - statsGrid.columnSpacing * (statsGrid.columns - 1)) / statsGrid.columns
                                    label: "Transcode slots"
                                    value: String(modelData.transcodeSlotsInUse)
                                }
                            }

                            DesktopText {
                                text: "Members"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            PartyMemberList {
                                party: modelData
                                onRemoveMemberRequested: function(partyId, userId, memberName) {
                                    root.askRemoveMember(partyId, userId, memberName)
                                }
                            }
                        }
                    }
                }
            }

            // Party rooms
            Column {
                width: parent.width
                spacing: 8

                DesktopText {
                    text: "Party rooms"
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.foreground
                }

                DesktopText {
                    text: "Named rooms with a permanent link; their owners start parties in them."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                Row {
                    visible: root.roomsLoading
                    spacing: 8
                    DesktopSpinner { width: 16; height: 16 }
                    DesktopText { text: "Loading party rooms..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                }

                OpsNotice {
                    objectName: "partyRoomsLoadError"
                    width: parent.width
                    visible: root.roomsError.length > 0
                    text: root.roomsError.length > 0 ? "Failed to load party rooms: " + root.roomsError : ""
                    kind: "error"
                    actionText: "Retry"
                    onActionActivated: root.loadRooms()
                }

                DesktopText {
                    visible: !root.roomsLoading && root.roomsError.length === 0 && root.rooms.length === 0
                    text: "No party rooms yet."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                Repeater {
                    model: root.rooms
                    delegate: Rectangle {
                        objectName: "partyRoomRow-" + String(modelData.publicId)
                        width: parent.width
                        implicitHeight: roomColumn.implicitHeight + 16
                        height: implicitHeight
                        radius: DesktopTheme.radius.md
                        color: DesktopTheme.color.card
                        border.width: 1
                        border.color: DesktopTheme.color.border

                        Column {
                            id: roomColumn
                            x: 12
                            y: 8
                            width: parent.width - 20
                            spacing: 4

                            RowLayout {
                                width: parent.width
                                spacing: 8
                                DesktopText {
                                    Layout.fillWidth: true
                                    Layout.minimumWidth: 40
                                    Layout.alignment: Qt.AlignVCenter
                                    text: String(modelData.name || "")
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }
                                DesktopText {
                                    Layout.alignment: Qt.AlignVCenter
                                    text: modelData.runningPartyId ? "Party running" : "Waiting"
                                    typeRole: DesktopTheme.text.caption
                                    color: modelData.runningPartyId ? DesktopTheme.color.success : DesktopTheme.color.mutedForeground
                                }
                                DesktopButton {
                                    objectName: "partyRoomDelete-" + String(modelData.publicId)
                                    Layout.alignment: Qt.AlignVCenter
                                    text: "Delete Room"
                                    size: "sm"
                                    variant: "destructive"
                                    onClicked: root.askDeleteRoom(modelData)
                                }
                            }

                            DesktopText {
                                width: parent.width
                                text: "Owner: " + String(modelData.ownerName || "—")
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 16 }
        }
    }

    DesktopDialog {
        id: confirmDialog
        objectName: "partiesConfirmDialog"
        title: root.dialogTitleText
        message: root.dialogMessageText
        confirmText: root.dialogConfirmText
        danger: true
        onAccepted: root.runConfirmAction()
        onRejected: root.dialogOpen = false
    }

    Connections {
        target: root
        function onDialogOpenChanged() {
            if (root.dialogOpen && !confirmDialog.opened) confirmDialog.open()
            else if (!root.dialogOpen && confirmDialog.opened) confirmDialog.close()
        }
    }
}
