import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Party rooms owned by the signed-in user: create, rename, delete and remembered people. */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string routeName: "party.rooms"

    readonly property string roomsState: roomsRead.loading ? "loading" : roomsRead.errorMessage.length > 0 ? "error" : "ready"
    readonly property alias rooms: roomsRead.rows
    readonly property string hostingPermissionState: hostingRead.loading ? "loading" : hostingRead.errorMessage.length > 0 ? "error" : "ready"
    readonly property bool mayHost: hostingRead.value !== null && hostingRead.value.mayHost
    readonly property bool isGuest: hostingRead.value !== null && hostingRead.value.guest
    property string actionError: ""
    property string notice: ""
    property string newRoomName: ""
    property string renamingRoomId: ""
    property string renameText: ""
    property string pendingRoomId: ""
    property bool deleteDialogOpen: false
    property string pendingDeleteRoomId: ""
    property string pendingDeleteRoomName: ""

    readonly property alias header: header
    readonly property alias invitationsButton: invitationsButton
    readonly property alias newRoomInput: newRoomInput
    readonly property alias createRoomButton: createRoomButton
    readonly property alias roomsRepeater: roomsRepeater
    readonly property alias loadingSpinner: loadingSpinner
    readonly property alias roomsErrorState: roomsErrorState
    readonly property alias roomsEmptyState: roomsEmptyState
    readonly property alias deleteDialog: deleteDialog

    function focusInitial() { root.forceActiveFocus(); }

    /** `refusal` begins the message of a failed operation. */
    function act(pending, name, parameters, refusal, done) {
        root.actionError = "";
        root.notice = "";
        root.pendingRoomId = pending;
        actions.call(name, parameters, function(reply) {
            root.pendingRoomId = "";
            if (!reply.ok) {
                root.actionError = reply.code === "name_missing" ? reply.error : refusal + ": " + reply.error;
                return;
            }
            root.notice = reply.value.message;
            roomsRead.refresh();
            if (done) done();
        });
    }

    function createRoom(name) {
        if (!root.mayHost) {
            root.actionError = hostingRead.value !== null ? hostingRead.value.refusal : hostingRead.errorMessage;
            return;
        }
        root.act("create", "party.createRoom", { name: name }, "Could not create the room", function() { root.newRoomName = ""; });
    }

    function beginRename(room) {
        if (!room) return;
        root.renamingRoomId = String(room.publicId || "");
        root.renameText = String(room.name || "");
        root.actionError = "";
        root.renamedCard().renameInput.focusInput();
    }

    function renamedCard() { return roomsRepeater.itemAt(root.rooms.findIndex(room => room.publicId === root.renamingRoomId)); }

    function cancelRename() {
        const card = root.renamedCard();
        DesktopKeys.closeForm(card.renameForm, () => card.renameButton, () => {
            root.renamingRoomId = "";
            root.renameText = "";
        });
    }

    function submitRename() {
        root.act(root.renamingRoomId, "party.renameRoom", { publicId: root.renamingRoomId, name: root.renameText },
                 "Could not rename the room", root.cancelRename);
    }

    function askDelete(room) {
        if (!room) return;
        root.pendingDeleteRoomId = String(room.publicId || "");
        root.pendingDeleteRoomName = String(room.name || "Room");
        root.deleteDialogOpen = true;
        deleteDialog.open();
    }

    function confirmDelete() {
        root.deleteDialogOpen = false;
        deleteDialog.close();
        root.act(root.pendingDeleteRoomId, "party.deleteRoom", { publicId: root.pendingDeleteRoomId }, "Could not delete the room");
    }

    function forgetRoomMember(roomId, memberUserId) {
        root.act(roomId, "party.forgetPerson", { publicId: roomId, userId: memberUserId }, "Could not forget the person");
    }

    function openRoom(room) {
        const id = typeof room === "string"
            ? room : (room && room.publicId ? String(room.publicId) : "");
        if (id.length === 0) return;
        if (root.router && typeof root.router.navigate === "function") {
            root.router.navigate("/party/rooms/" + encodeURIComponent(id));
        }
    }

    function openInvitations() { root.router.navigate("/party/invitations"); }

    anchors.fill: parent
    focus: false

    ClientRead {
        id: roomsRead
        client: root.client
        name: "party.rooms"
        held: actions.busy
    }

    ClientRead {
        id: hostingRead
        client: root.client
        name: "party.hosting"
    }

    ClientActions {
        id: actions
        client: root.client
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: 16

            DesktopPageHeader {
                id: header
                width: parent.width
                title: "Party rooms"
                subtitle: "A room gives a group that meets again one permanent link. Everyone invited to one of its parties joins the later ones straight from the link."

                DesktopButton {
                    id: invitationsButton
                    objectName: "partyOpenInvitations"
                    text: "Party invitations"
                    size: "sm"
                    variant: "secondary"
                    onClicked: root.openInvitations()
                }
            }

            DesktopCard {
                width: parent.width
                visible: root.mayHost

                Row {
                    width: parent.width
                    spacing: 8

                    DesktopTextField {
                        id: newRoomInput
                        objectName: "partyNewRoomName"
                        width: Math.max(0, parent.width - createRoomButton.width - 8)
                        placeholderText: "New room name"
                        maximumLength: 100
                        text: root.newRoomName
                        onTextChanged: root.newRoomName = text
                        onAccepted: if (createRoomButton.enabled) root.createRoom(root.newRoomName)
                    }

                    DesktopButton {
                        id: createRoomButton
                        objectName: "partyCreateRoomButton"
                        text: root.pendingRoomId === "create" ? "Creating…" : "Create room"
                        size: "sm"
                        variant: "primary"
                        enabled: root.mayHost && root.pendingRoomId.length === 0 && root.newRoomName.trim().length > 0
                        onClicked: root.createRoom(root.newRoomName)
                    }
                }
            }

            DesktopText {
                width: parent.width
                visible: !root.mayHost && root.hostingPermissionState === "ready"
                text: root.isGuest
                    ? "Guest accounts cannot host parties or open party rooms."
                    : "You may not host parties on this account."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopErrorText {
                width: parent.width
                visible: hostingRead.errorMessage.length > 0
                text: "Could not read the party hosting permission: " + hostingRead.errorMessage
                typeRole: DesktopTheme.text.caption
            }

            Rectangle {
                objectName: "partyRoomsActionError"
                width: parent.width
                height: roomsActionErrorLabel.implicitHeight + 18
                visible: root.actionError.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.destructive

                DesktopErrorText {
                    id: roomsActionErrorLabel
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.actionError
                }
            }

            Rectangle {
                objectName: "partyRoomsNotice"
                width: parent.width
                height: roomsNoticeLabel.implicitHeight + 18
                visible: root.notice.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.border

                DesktopText {
                    id: roomsNoticeLabel
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.notice
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.foreground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopSpinner {
                id: loadingSpinner
                visible: root.roomsState === "loading"
                running: visible
                anchors.horizontalCenter: parent.horizontalCenter
            }

            DesktopErrorState {
                id: roomsErrorState
                width: parent.width
                height: Math.max(160, implicitHeight)
                visible: root.roomsState === "error"
                title: "Could not load your party rooms"
                message: roomsRead.errorMessage
                onRetryRequested: roomsRead.retry()
            }

            DesktopEmptyState {
                id: roomsEmptyState
                width: parent.width
                height: Math.max(160, implicitHeight)
                visible: root.roomsState === "ready" && root.rooms.length === 0
                iconName: "party"
                title: root.mayHost ? "No party rooms yet." : "No party rooms."
                description: root.mayHost
                    ? "Create a room to give your parties one permanent link."
                    : "Only a user who may host parties owns rooms."
            }

            Column {
                width: parent.width
                spacing: 12
                visible: root.roomsState === "ready" && root.rooms.length > 0

                Repeater {
                    id: roomsRepeater
                    model: DesktopRowModel { items: root.rooms }

                    delegate: Rectangle {
                        id: roomCard
                        readonly property var roomData: JSON.parse(model.json)
                        readonly property string roomId: roomData && roomData.publicId ? String(roomData.publicId) : ""
                        readonly property bool renaming: root.renamingRoomId === roomId
                        readonly property bool busy: root.pendingRoomId === roomId
                        readonly property alias roomMembers: membersRead.rows
                        readonly property alias linkField: linkField
                        readonly property alias renameForm: renameForm
                        readonly property alias renameInput: renameInput
                        readonly property alias renameButton: renameButton
                        width: parent.width
                        height: roomColumn.implicitHeight + 24
                        radius: DesktopTheme.radius.lg
                        color: DesktopTheme.color.card
                        border.width: 1
                        border.color: DesktopTheme.color.border

                        ClientRead {
                            id: membersRead
                            client: root.client
                            name: "party.roomMembers"
                            parameters: ({ publicId: roomId })
                            held: actions.busy
                        }

                        Column {
                            id: roomColumn
                            x: 14
                            y: 12
                            width: parent.width - 28
                            spacing: 10

                            RowLayout {
                                width: parent.width
                                spacing: 8

                                Column {
                                    Layout.fillWidth: true
                                    Layout.minimumWidth: 0
                                    Layout.alignment: Qt.AlignVCenter
                                    spacing: 2

                                    DesktopText {
                                        width: parent.width
                                        visible: !renaming
                                        text: roomData ? String(roomData.name || "Room") : "Room"
                                        typeRole: DesktopTheme.text.subtitle
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: roomData.statusLabel
                                            + (roomData && roomData.ownerName ? " · Owner: " + String(roomData.ownerName) : "")
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }
                                }

                                Row {
                                    Layout.alignment: Qt.AlignVCenter
                                    spacing: 6
                                    visible: !renaming

                                    DesktopButton {
                                        text: "Open"
                                        Accessible.name: "Open " + String(roomData.name || "room")
                                        size: "sm"
                                        variant: "secondary"
                                        onClicked: root.openRoom(roomData)
                                    }

                                    DesktopButton {
                                        id: renameButton
                                        text: "Rename"
                                        Accessible.name: "Rename " + String(roomData.name || "room")
                                        size: "sm"
                                        variant: "ghost"
                                        enabled: !busy
                                        onClicked: root.beginRename(roomData)
                                    }

                                    DesktopButton {
                                        text: "Delete"
                                        Accessible.name: "Delete " + String(roomData.name || "room")
                                        size: "sm"
                                        variant: "destructive"
                                        enabled: !busy
                                        onClicked: root.askDelete(roomData)
                                    }
                                }
                            }

                            RowLayout {
                                id: renameForm
                                width: parent.width
                                spacing: 8
                                visible: renaming
                                Keys.onEscapePressed: if (!busy) root.cancelRename()

                                DesktopTextField {
                                    id: renameInput
                                    objectName: "partyRenameRoomInput"
                                    Layout.fillWidth: true
                                    Layout.minimumWidth: 0
                                    placeholderText: "Room name"
                                    maximumLength: 100
                                    text: root.renameText
                                    onTextChanged: root.renameText = text
                                    onAccepted: if (saveNameButton.enabled) root.submitRename()
                                }

                                DesktopButton {
                                    id: saveNameButton
                                    Layout.alignment: Qt.AlignVCenter
                                    text: busy ? "Saving…" : "Save"
                                    size: "sm"
                                    variant: "primary"
                                    enabled: !busy && root.renameText.trim().length > 0
                                    onClicked: root.submitRename()
                                }

                                DesktopButton {
                                    Layout.alignment: Qt.AlignVCenter
                                    text: "Cancel"
                                    size: "sm"
                                    variant: "ghost"
                                    enabled: !busy
                                    onClicked: root.cancelRename()
                                }
                            }

                            PartyLinkField {
                                id: linkField
                                width: parent.width
                                client: root.client
                                roomId: roomCard.roomId
                                label: "Room link"
                                accessibleName: "Copy the link of " + roomData.name
                            }

                            Column {
                                width: parent.width
                                spacing: 4

                                DesktopText {
                                    width: parent.width
                                    text: "REMEMBERED PEOPLE"
                                    heading: true
                                    typeRole: DesktopTheme.text.label
                                    color: DesktopTheme.color.mutedForeground
                                }

                                DesktopText {
                                    width: parent.width
                                    visible: roomMembers.length === 0
                                    text: "No one is remembered by this room yet."
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }

                                Repeater {
                                    model: roomMembers

                                    delegate: RowLayout {
                                        readonly property var personData: modelData
                                        readonly property string personId: personData && personData.userId
                                            ? String(personData.userId) : ""
                                        width: parent.width
                                        spacing: 8

                                        DesktopText {
                                            Layout.fillWidth: true
                                            Layout.minimumWidth: 0
                                            Layout.alignment: Qt.AlignVCenter
                                            text: personData ? String(personData.displayName || personId) : ""
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }

                                        DesktopButton {
                                            id: forgetButton
                                            Layout.alignment: Qt.AlignVCenter
                                            text: "Forget"
                                            Accessible.name: "Forget " + (personData ? String(personData.displayName || personId) : "")
                                            size: "sm"
                                            variant: "ghost"
                                            onClicked: root.forgetRoomMember(roomId, personId)
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "partyDeleteRoomDialog"
        title: "Delete " + root.pendingDeleteRoomName + "?"
        message: "Its link stops working, and the recaps of its past parties are deleted with it. A party running in the room plays on without it."
        confirmText: "Delete room"
        cancelText: "Cancel"
        danger: true
        showCancel: true
        onAccepted: root.confirmDelete()
        onRejected: {
            root.deleteDialogOpen = false;
        }
    }
}
