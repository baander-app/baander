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

    readonly property var parties: partiesRead.rows
    readonly property bool partiesLoading: partiesRead.loading
    readonly property string partiesError: partiesRead.errorMessage
    readonly property var rooms: roomsRead.rows
    readonly property bool roomsLoading: roomsRead.loading
    readonly property string roomsError: roomsRead.errorMessage

    component PartyRead: ClientRead {
        client: root.client
        active: root.allowed
        held: actions.busy
    }

    PartyRead { id: partiesRead; name: "adminParties.list" }
    PartyRead { id: roomsRead; name: "adminParties.rooms" }
    ClientActions { id: actions; client: root.client }
    DesktopRowModel { id: partyRows; items: root.parties; keyField: "publicId" }
    DesktopRowModel { id: roomRows; items: root.rooms; keyField: "publicId" }

    property string actionMessage: ""
    property string actionKind: "info"

    /** The operation that the dialog confirms, its parameters, and what to say when it is done. */
    property string dialogAction: ""
    property var dialogTarget: ({})
    property string dialogDoneText: ""
    property string dialogTitleText: ""
    property string dialogMessageText: ""
    property string dialogConfirmText: "Confirm"
    property bool dialogOpen: false

    function loadAll() {
        partiesRead.retry()
        roomsRead.retry()
    }

    function ask(action, target, title, message, confirmText, doneText) {
        root.dialogAction = action
        root.dialogTarget = target
        root.dialogTitleText = title
        root.dialogMessageText = message
        root.dialogConfirmText = confirmText
        root.dialogDoneText = doneText
        root.dialogOpen = true
    }

    function askEndParty(party) {
        root.ask("adminParties.end", { publicId: party.publicId }, "End party?",
            "End this " + party.kindText.toLowerCase() + " for every member? This cannot be undone.", "End Party", "Party ended.")
    }

    function askRemoveMember(partyId, userId, memberName) {
        if (!partyId || !userId) return
        root.ask("adminParties.removeMember", { publicId: partyId, userPublicId: userId }, "Remove party member?",
            "Remove " + String(memberName || "this member") + " from the party? They will be barred from joining again.",
            "Remove Member", "Member removed from the party.")
    }

    function askDeleteRoom(room) {
        root.ask("adminParties.deleteRoom", { publicId: room.publicId }, "Delete party room?",
            "Delete room " + String(room.name || "") + "? This cannot be undone.", "Delete Room", "Party room deleted.")
    }

    function runConfirmAction() {
        root.dialogOpen = false
        root.actionMessage = ""
        const doneText = root.dialogDoneText
        actions.call(root.dialogAction, root.dialogTarget, function(answer) {
            root.actionKind = answer.ok ? "success" : "error"
            root.actionMessage = answer.ok ? doneText : "Request failed: " + answer.error
            partiesRead.refresh()
            roomsRead.refresh()
        })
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
                    heading: true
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
                    onActionActivated: partiesRead.retry()
                }

                DesktopText {
                    visible: !root.partiesLoading && root.partiesError.length === 0 && root.parties.length === 0
                    text: "No parties are running."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                Column {
                    width: parent.width
                    spacing: 8

                    ArrowGroup {}

                    Repeater {
                        model: partyRows
                        delegate: DesktopCard {
                            id: partyCard
                            readonly property var party: JSON.parse(model.json)
                            objectName: "partyCard-" + String(party.publicId)
                            width: parent.width
                            title: party.kindText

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
                                            text: party.currentItem ? String(party.currentItem.title || "") : "Nothing playing"
                                            typeRole: DesktopTheme.text.subtitle
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }
                                        DesktopText {
                                            width: parent.width
                                            visible: party.currentItem && party.currentItem.subtitle
                                            text: party.currentItem && party.currentItem.subtitle ? String(party.currentItem.subtitle) : ""
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }
                                    }
                                    DesktopButton {
                                        objectName: "partyEndButton-" + String(party.publicId)
                                        Layout.alignment: Qt.AlignVCenter
                                        text: "End Party"
                                        Accessible.name: text + ": " + String(party.currentItem ? party.currentItem.title || "" : "nothing playing")
                                        size: "sm"
                                        variant: "destructive"
                                        onClicked: root.askEndParty(party)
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
                                        value: party.hostName ? String(party.hostName) : "No host"
                                    }
                                    OpsKeyValue {
                                        width: (statsGrid.width - statsGrid.columnSpacing * (statsGrid.columns - 1)) / statsGrid.columns
                                        label: "Room"
                                        value: party.roomName ? String(party.roomName) : "No room"
                                    }
                                    OpsKeyValue {
                                        width: (statsGrid.width - statsGrid.columnSpacing * (statsGrid.columns - 1)) / statsGrid.columns
                                        label: "Playback"
                                        value: party.playbackText
                                    }
                                    OpsKeyValue {
                                        width: (statsGrid.width - statsGrid.columnSpacing * (statsGrid.columns - 1)) / statsGrid.columns
                                        label: "Running time"
                                        value: party.runningText
                                    }
                                    OpsKeyValue {
                                        width: (statsGrid.width - statsGrid.columnSpacing * (statsGrid.columns - 1)) / statsGrid.columns
                                        label: "Members"
                                        value: party.membersText
                                    }
                                    OpsKeyValue {
                                        width: (statsGrid.width - statsGrid.columnSpacing * (statsGrid.columns - 1)) / statsGrid.columns
                                        label: "Transcode slots"
                                        value: String(party.transcodeSlotsInUse)
                                    }
                                }

                                DesktopText {
                                    text: "Members"
                                    heading: true
                                    typeRole: DesktopTheme.text.label
                                    color: DesktopTheme.color.mutedForeground
                                }

                                PartyMemberList {
                                    party: partyCard.party
                                    onRemoveMemberRequested: function(partyId, userId, memberName) {
                                        root.askRemoveMember(partyId, userId, memberName)
                                    }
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
                    heading: true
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
                    onActionActivated: roomsRead.retry()
                }

                DesktopText {
                    visible: !root.roomsLoading && root.roomsError.length === 0 && root.rooms.length === 0
                    text: "No party rooms yet."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                Column {
                    width: parent.width
                    spacing: 8

                    ArrowGroup {}

                    Repeater {
                        model: roomRows
                        delegate: Rectangle {
                            readonly property var room: JSON.parse(model.json)
                            objectName: "partyRoomRow-" + String(room.publicId)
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
                                        text: String(room.name || "")
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }
                                    DesktopText {
                                        Layout.alignment: Qt.AlignVCenter
                                        text: room.runningPartyId ? "Party running" : "Waiting"
                                        typeRole: DesktopTheme.text.caption
                                        color: room.runningPartyId ? DesktopTheme.color.success : DesktopTheme.color.mutedForeground
                                    }
                                    DesktopButton {
                                        objectName: "partyRoomDelete-" + String(room.publicId)
                                        Layout.alignment: Qt.AlignVCenter
                                        text: "Delete Room"
                                        Accessible.name: text + ": " + String(room.name || "")
                                        size: "sm"
                                        variant: "destructive"
                                        onClicked: root.askDeleteRoom(room)
                                    }
                                }

                                DesktopText {
                                    width: parent.width
                                    text: "Owner: " + String(room.ownerName || "—")
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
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
