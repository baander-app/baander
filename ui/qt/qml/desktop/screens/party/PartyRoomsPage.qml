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
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property string routeName: "party.rooms"

    property string roomsState: "loading"
    property string roomsError: ""
    property string hostingPermissionState: "loading"
    property string hostingError: ""
    property bool mayHost: false
    property var rooms: []
    property var membersByRoom: ({})
    property int membersTick: 0
    property string actionError: ""
    property string lastErrorReason: ""
    property string notice: ""
    property string newRoomName: ""
    property string renamingRoomId: ""
    property string renameText: ""
    property string pendingRoomId: ""
    property bool deleteDialogOpen: false
    property string pendingDeleteRoomId: ""
    property string pendingDeleteRoomName: ""
    property int roomsGeneration: 0

    readonly property string userId: {
        if (!root.auth) return "";
        if (root.auth.publicId !== undefined && root.auth.publicId !== null) return String(root.auth.publicId);
        if (root.auth.user && root.auth.user.publicId) return String(root.auth.user.publicId);
        return "";
    }
    readonly property bool isGuest: root.auth !== null && root.auth !== undefined && root.auth.guest === true

    readonly property alias header: header
    readonly property alias newRoomInput: newRoomInput
    readonly property alias createRoomButton: createRoomButton
    readonly property alias roomsRepeater: roomsRepeater
    readonly property alias loadingSpinner: loadingSpinner
    readonly property alias roomsErrorState: roomsErrorState
    readonly property alias roomsEmptyState: roomsEmptyState
    readonly property alias deleteDialog: deleteDialog

    function focusInitial() { root.forceActiveFocus(); }

    function responseError(response) {
        const reason = response && response.errorReason ? String(response.errorReason) : "";
        root.lastErrorReason = reason;
        if (reason.length > 0) return root.reasonMessage(reason);
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.status) return "The server answered with status " + response.status + ".";
        return "The party request failed.";
    }

    function reasonMessage(reason) {
        switch (String(reason || "")) {
        case "party_may_not_host": return "You may not host parties.";
        case "party_room_busy": return "A party is already running in this room.";
        case "party_ended": return "This party has ended.";
        case "party_concurrent_limit": return "The server's party limit has been reached.";
        default: return reason ? String(reason) : "The party request failed.";
        }
    }

    function payloadArray(response) {
        if (!response || response.ok !== true) return [];
        const payload = response.data && response.data.data !== undefined ? response.data.data : response.data;
        return Array.isArray(payload) ? payload : [];
    }

    function payloadObject(response) {
        if (!response || response.ok !== true) return null;
        const payload = response.data && response.data.data !== undefined ? response.data.data : response.data;
        return payload && typeof payload === "object" && !Array.isArray(payload) ? payload : null;
    }

    function loadHostingPermission() {
        if (root.isGuest) {
            root.mayHost = false;
            root.hostingPermissionState = "ready";
            root.hostingError = "";
            return;
        }
        if (!root.api) {
            root.mayHost = false;
            root.hostingPermissionState = "error";
            root.hostingError = "The desktop API bridge is not connected.";
            return;
        }
        root.hostingPermissionState = "loading";
        root.hostingError = "";
        root.api.get("/api/user/settings", function(response) {
            if (!response || response.ok !== true) {
                root.mayHost = false;
                root.hostingPermissionState = "error";
                root.hostingError = root.responseError(response);
                return;
            }
            const entries = root.payloadArray(response);
            let allowed = false;
            for (let i = 0; i < entries.length; ++i) {
                const entry = entries[i];
                if (entry && String(entry.key || "") === "party.may_host") {
                    allowed = entry.value === true;
                    break;
                }
            }
            root.mayHost = !root.isGuest && allowed;
            root.hostingPermissionState = "ready";
            root.hostingError = "";
        });
    }

    function loadRooms() {
        if (!root.api) {
            root.roomsState = "error";
            root.roomsError = "The desktop API bridge is not connected.";
            return;
        }
        root.roomsGeneration += 1;
        const generation = root.roomsGeneration;
        root.roomsState = "loading";
        root.roomsError = "";
        root.api.get("/api/party/rooms", function(response) {
            if (generation !== root.roomsGeneration) return;
            if (!response || response.ok !== true) {
                root.roomsState = "error";
                root.roomsError = root.responseError(response);
                return;
            }
            const list = root.payloadArray(response);
            root.rooms = list;
            root.roomsState = "ready";
            root.membersByRoom = ({});
            root.membersTick += 1;
            for (let i = 0; i < list.length; ++i) {
                if (list[i] && list[i].publicId) root.loadRoomMembers(String(list[i].publicId));
            }
        });
    }

    function reload() {
        root.actionError = "";
        root.loadHostingPermission();
        root.loadRooms();
    }

    function loadRoomMembers(roomId) {
        if (!root.api || !roomId) return;
        root.api.get("/api/party/rooms/" + encodeURIComponent(roomId) + "/members", function(response) {
            if (!response || response.ok !== true) return;
            const list = root.payloadArray(response);
            const updated = {};
            for (const key in root.membersByRoom) updated[key] = root.membersByRoom[key];
            updated[roomId] = list;
            root.membersByRoom = updated;
            root.membersTick += 1;
        });
    }

    function membersForRoom(roomId) {
        const tick = root.membersTick;
        if (tick < 0) return [];
        const list = root.membersByRoom ? root.membersByRoom[roomId] : null;
        return Array.isArray(list) ? list : [];
    }

    function createRoom(name) {
        if (root.isGuest) {
            root.actionError = "Guest accounts cannot host parties.";
            return;
        }
        if (!root.mayHost) {
            root.actionError = "You may not host parties.";
            return;
        }
        const value = String(name !== undefined && name !== null ? name : root.newRoomName).trim();
        if (value.length === 0) {
            root.actionError = "Enter a room name.";
            return;
        }
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.actionError = "";
        root.notice = "";
        root.pendingRoomId = "create";
        root.api.post("/api/party/rooms", { name: value }, function(response) {
            root.pendingRoomId = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not create the room: " + root.responseError(response);
                return;
            }
            const room = root.payloadObject(response);
            root.newRoomName = "";
            root.notice = "Room created.";
            if (room && room.publicId) {
                root.rooms = root.rooms.concat([room]);
                root.loadRoomMembers(String(room.publicId));
                root.loadRooms();
            } else {
                root.loadRooms();
            }
        });
    }

    function beginRename(room) {
        if (!room) return;
        root.renamingRoomId = String(room.publicId || "");
        root.renameText = String(room.name || "");
        root.actionError = "";
    }

    function cancelRename() {
        root.renamingRoomId = "";
        root.renameText = "";
    }

    function submitRename(roomId) {
        const id = roomId !== undefined && roomId !== null && String(roomId).length > 0
            ? String(roomId) : root.renamingRoomId;
        if (id.length === 0) return;
        const value = root.renameText.trim();
        if (value.length === 0) {
            root.actionError = "Enter a room name.";
            return;
        }
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.actionError = "";
        root.notice = "";
        root.pendingRoomId = id;
        root.api.patch("/api/party/rooms/" + encodeURIComponent(id), { name: value }, function(response) {
            root.pendingRoomId = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not rename the room: " + root.responseError(response);
                return;
            }
            const updated = root.payloadObject(response);
            const next = [];
            for (let i = 0; i < root.rooms.length; ++i) {
                const room = root.rooms[i];
                if (room && String(room.publicId || "") === id && updated) next.push(updated);
                else if (room) next.push(room);
            }
            root.rooms = next;
            root.cancelRename();
            root.notice = "Room renamed.";
            root.loadRooms();
        });
    }

    function askDelete(room) {
        if (!room) return;
        root.pendingDeleteRoomId = String(room.publicId || "");
        root.pendingDeleteRoomName = String(room.name || "Room");
        root.deleteDialogOpen = true;
        deleteDialog.open();
    }

    function confirmDelete() {
        const id = root.pendingDeleteRoomId;
        root.deleteDialogOpen = false;
        deleteDialog.close();
        if (id.length > 0) root.deleteRoom(id);
    }

    function deleteRoom(roomOrId) {
        const id = typeof roomOrId === "string"
            ? roomOrId : (roomOrId && roomOrId.publicId ? String(roomOrId.publicId) : "");
        if (id.length === 0) return;
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.actionError = "";
        root.notice = "";
        root.pendingRoomId = id;
        const callback = function(response) {
            root.pendingRoomId = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not delete the room: " + root.responseError(response);
                return;
            }
            const kept = [];
            for (let i = 0; i < root.rooms.length; ++i) {
                if (root.rooms[i] && String(root.rooms[i].publicId || "") !== id) kept.push(root.rooms[i]);
            }
            root.rooms = kept;
            root.notice = "Room deleted.";
        };
        if (typeof root.api.remove === "function") root.api.remove("/api/party/rooms/" + encodeURIComponent(id), {}, callback);
        else if (typeof root.api.del === "function") root.api.del("/api/party/rooms/" + encodeURIComponent(id), {}, callback);
        else {
            root.pendingRoomId = "";
            root.actionError = "The desktop API bridge does not support DELETE requests.";
        }
    }

    function forgetRoomMember(roomId, memberUserId) {
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.actionError = "";
        root.notice = "";
        const callback = function(response) {
            if (!response || response.ok !== true) {
                root.actionError = "Could not forget the person: " + root.responseError(response);
                return;
            }
            const current = root.membersForRoom(roomId);
            const kept = [];
            for (let i = 0; i < current.length; ++i) {
                if (current[i] && String(current[i].userId || "") !== String(memberUserId)) kept.push(current[i]);
            }
            const updated = {};
            for (const key in root.membersByRoom) updated[key] = root.membersByRoom[key];
            updated[roomId] = kept;
            root.membersByRoom = updated;
            root.membersTick += 1;
            root.notice = "Person forgotten.";
        };
        if (typeof root.api.remove === "function") {
            root.api.remove("/api/party/rooms/" + encodeURIComponent(roomId) + "/members/"
                + encodeURIComponent(memberUserId), {}, callback);
        } else if (typeof root.api.del === "function") {
            root.api.del("/api/party/rooms/" + encodeURIComponent(roomId) + "/members/"
                + encodeURIComponent(memberUserId), {}, callback);
        } else {
            root.actionError = "The desktop API bridge does not support DELETE requests.";
        }
    }

    function openRoom(room) {
        const id = typeof room === "string"
            ? room : (room && room.publicId ? String(room.publicId) : "");
        if (id.length === 0) return;
        if (root.router && typeof root.router.navigate === "function") {
            root.router.navigate("/party/rooms/" + encodeURIComponent(id));
        }
    }

    function roomLink(room) {
        return "/party/rooms/" + encodeURIComponent(room && room.publicId ? String(room.publicId) : "");
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 16

            ExtrasPageHeader {
                id: header
                width: parent.width
                title: "Party Rooms"
                subtitle: "Named rooms you own, with a permanent link for parties."
                iconName: "party"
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
                        onAccepted: root.createRoom(root.newRoomName)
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

            DesktopText {
                width: parent.width
                visible: root.hostingError.length > 0
                text: "Could not read the party hosting permission: " + root.hostingError
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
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

                DesktopText {
                    id: roomsActionErrorLabel
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.actionError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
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
                message: root.roomsError
                onRetryRequested: root.loadRooms()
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
                    model: root.rooms

                    delegate: Rectangle {
                        readonly property var roomData: modelData
                        readonly property string roomId: roomData && roomData.publicId ? String(roomData.publicId) : ""
                        readonly property bool renaming: root.renamingRoomId === roomId
                        readonly property bool busy: root.pendingRoomId === roomId
                        readonly property var roomMembers: root.membersForRoom(roomId)
                        width: parent.width
                        height: roomColumn.implicitHeight + 24
                        radius: DesktopTheme.radius.lg
                        color: DesktopTheme.color.card
                        border.width: 1
                        border.color: DesktopTheme.color.border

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
                                        text: (roomData && roomData.runningPartyId
                                            ? "Party running" : "Waiting for the next party")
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
                                        size: "sm"
                                        variant: "secondary"
                                        onClicked: root.openRoom(roomData)
                                    }

                                    DesktopButton {
                                        text: "Rename"
                                        size: "sm"
                                        variant: "ghost"
                                        enabled: !busy
                                        onClicked: root.beginRename(roomData)
                                    }

                                    DesktopButton {
                                        text: "Delete"
                                        size: "sm"
                                        variant: "destructive"
                                        enabled: !busy
                                        onClicked: root.askDelete(roomData)
                                    }
                                }
                            }

                            RowLayout {
                                width: parent.width
                                spacing: 8
                                visible: renaming

                                DesktopTextField {
                                    id: renameInput
                                    objectName: "partyRenameRoomInput"
                                    Layout.fillWidth: true
                                    Layout.minimumWidth: 0
                                    placeholderText: "Room name"
                                    maximumLength: 100
                                    text: root.renameText
                                    onTextChanged: root.renameText = text
                                }

                                DesktopButton {
                                    Layout.alignment: Qt.AlignVCenter
                                    text: root.busy ? "Saving…" : "Save"
                                    size: "sm"
                                    variant: "primary"
                                    enabled: !busy && root.renameText.trim().length > 0
                                    onClicked: root.submitRename(roomId)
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

                            DesktopText {
                                width: parent.width
                                text: "Room link: " + root.roomLink(roomData)
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideMiddle
                            }

                            Column {
                                width: parent.width
                                spacing: 4

                                DesktopText {
                                    width: parent.width
                                    text: "REMEMBERED PEOPLE"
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
        message: "The room and its ended parties, including their recaps, are deleted. A party running in the room plays on without it."
        confirmText: "Delete room"
        cancelText: "Cancel"
        danger: true
        showCancel: true
        onAccepted: root.confirmDelete()
        onRejected: {
            root.deleteDialogOpen = false;
        }
    }

    Component.onCompleted: {
        root.loadHostingPermission();
        root.loadRooms();
    }
}
