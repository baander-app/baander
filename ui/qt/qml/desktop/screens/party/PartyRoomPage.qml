import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A party room's permanent link: waiting state, running party standing/session and recaps. */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property string routeName: "party.room"

    property string state: "idle"
    property string errorMessage: ""
    property bool notFound: false
    property var room: null
    property string recapsState: "idle"
    property string recapsError: ""
    property var recaps: []
    property bool recapMode: false
    property string recapSessionId: ""
    property bool recapEndedByAdministrator: false
    property bool ownedRoom: false
    property bool mayHost: false
    property int roomGeneration: 0
    property int recapsGeneration: 0

    readonly property string roomPublicId: root.params && root.params.publicId !== undefined
        ? String(root.params.publicId) : ""
    readonly property var roomParty: root.room ? root.room.party : null
    readonly property bool roomRunning: root.room !== null && root.room.status === "running"

    readonly property alias header: header
    readonly property alias refreshButton: refreshButton
    readonly property alias backButton: backButton
    readonly property alias loadingSpinner: loadingSpinner
    readonly property alias errorState: errorState
    readonly property alias waitingCard: waitingCard
    readonly property alias ownerHint: ownerHint
    readonly property alias standingPanel: standingPanel
    readonly property alias recapPanel: recapPanel
    readonly property alias recapsRepeater: recapsRepeater
    readonly property alias recapsEmptyText: recapsEmptyText

    function focusInitial() {
        if (root.recapMode && root.recapPanel) {
            root.recapPanel.focusInitial();
            return;
        }
        if (root.roomRunning && root.standingPanel.visible) {
            root.standingPanel.focusInitial();
            return;
        }
        root.forceActiveFocus();
    }

    function responseError(response) {
        if (!response) return "The request failed.";
        if (response.errorReason && String(response.errorReason).length > 0) {
            return root.reasonMessage(String(response.errorReason));
        }
        if (response.error && String(response.error).length > 0) return String(response.error);
        if (response.status === 404) return "No party room has that link.";
        if (response.status) return "The server answered with status " + response.status + ".";
        return "The request failed.";
    }

    function reasonMessage(reason) {
        switch (String(reason || "")) {
        case "party_ended": return "This party has ended.";
        case "parties_switched_off": return "Parties are switched off on this server.";
        case "party_may_not_host": return "You may not host parties.";
        default: return reason ? String(reason) : "The request failed.";
        }
    }

    function arrayPayload(response) {
        if (!response || response.ok !== true) return [];
        const payload = response.data && response.data.data !== undefined ? response.data.data : response.data;
        return Array.isArray(payload) ? payload : [];
    }

    function loadPreview(silent) {
        if (root.roomPublicId.length === 0) {
            root.state = "error";
            root.errorMessage = "No party room was named.";
            root.notFound = true;
            return;
        }
        if (!root.api) {
            root.state = "error";
            root.errorMessage = "The desktop API bridge is not connected.";
            root.notFound = false;
            return;
        }
        root.roomGeneration += 1;
        const generation = root.roomGeneration;
        if (silent !== true) {
            root.state = "loading";
            root.errorMessage = "";
            root.notFound = false;
        }
        root.api.get("/api/party/rooms/" + encodeURIComponent(root.roomPublicId) + "/preview",
                     function(response) {
            if (generation !== root.roomGeneration) return;
            if (!response || response.ok !== true) {
                if (silent === true && root.state === "ready") return;
                root.state = "error";
                root.notFound = response && response.status === 404;
                root.errorMessage = root.responseError(response);
                return;
            }
            const payload = response.data && response.data.data ? response.data.data : response.data;
            if (!payload || typeof payload !== "object") {
                root.state = "error";
                root.errorMessage = "The party room answer was empty.";
                return;
            }
            root.room = payload;
            root.state = "ready";
            root.errorMessage = "";
        });
    }

    function loadRecaps() {
        if (root.roomPublicId.length === 0 || !root.api) return;
        root.recapsGeneration += 1;
        const generation = root.recapsGeneration;
        root.recapsState = "loading";
        root.recapsError = "";
        root.api.get("/api/party/rooms/" + encodeURIComponent(root.roomPublicId) + "/recaps",
                     function(response) {
            if (generation !== root.recapsGeneration) return;
            if (!response || response.ok !== true) {
                root.recapsState = "error";
                root.recapsError = root.responseError(response);
                return;
            }
            root.recaps = root.arrayPayload(response);
            root.recapsState = "ready";
        });
    }

    function loadOwnership() {
        root.ownedRoom = false;
        root.mayHost = false;
        if (!root.auth || root.auth.guest === true || !root.api) return;
        root.api.get("/api/user/settings", function(settingsResponse) {
            if (!settingsResponse || settingsResponse.ok !== true) return;
            const entries = root.arrayPayload(settingsResponse);
            let allowed = false;
            for (let i = 0; i < entries.length; ++i) {
                if (entries[i] && String(entries[i].key || "") === "party.may_host" && entries[i].value === true) {
                    allowed = true;
                    break;
                }
            }
            root.mayHost = allowed;
            if (!allowed) return;
            root.api.get("/api/party/rooms", function(roomsResponse) {
                if (!roomsResponse || roomsResponse.ok !== true) return;
                const rooms = root.arrayPayload(roomsResponse);
                for (let j = 0; j < rooms.length; ++j) {
                    if (rooms[j] && String(rooms[j].publicId || "") === root.roomPublicId) {
                        root.ownedRoom = true;
                        break;
                    }
                }
            });
        });
    }

    function reload() {
        root.recapMode = false;
        root.recapSessionId = "";
        root.loadPreview(false);
        root.loadRecaps();
    }

    function onStandingUpdated(nextPreview) {
        if (!nextPreview || !root.room) return;
        const updated = {};
        for (const key in root.room) updated[key] = root.room[key];
        updated.party = nextPreview;
        updated.status = "running";
        root.room = updated;
    }

    function showRecap(partyIdOrPast, endedByAdministrator) {
        let partyId = "";
        let endedByAdmin = endedByAdministrator === true;
        if (partyIdOrPast && typeof partyIdOrPast === "object") {
            partyId = String(partyIdOrPast.publicId || "");
            endedByAdmin = partyIdOrPast.endedByAdministrator === true;
        } else {
            partyId = String(partyIdOrPast || "");
        }
        if (partyId.length === 0) return;
        root.recapSessionId = partyId;
        root.recapEndedByAdministrator = endedByAdmin;
        root.recapMode = true;
    }

    function closeRecap() {
        root.recapMode = false;
        root.loadPreview(true);
        root.loadRecaps();
    }

    function openRooms() {
        if (root.router && typeof root.router.navigate === "function") {
            root.router.navigate("/party/rooms");
        }
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    Timer {
        id: pollTimer
        interval: 5000
        repeat: true
        running: root.visible && root.state === "ready" && !root.recapMode && root.room !== null
        onTriggered: {
            root.loadPreview(true);
            root.loadRecaps();
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Item {
        id: headerArea
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.margins: 24
        height: Math.max(52, header.implicitHeight)

        ExtrasPageHeader {
            id: header
            anchors.left: parent.left
            anchors.right: buttonsRow.left
            anchors.rightMargin: 12
            anchors.verticalCenter: parent.verticalCenter
            title: root.recapMode ? "Party recap"
                : (root.room && root.room.name ? String(root.room.name) : "Party room")
            subtitle: root.recapMode
                ? "What an ended party in this room played and skipped."
                : (root.room
                    ? "Owned by " + String(root.room.ownerName || "Unknown")
                        + (root.roomRunning ? " · Party running" : " · Waiting for the next party")
                    : "A permanent party room link.")
            iconName: "party"
        }

        Row {
            id: buttonsRow
            anchors.right: parent.right
            anchors.verticalCenter: parent.verticalCenter
            spacing: 8

            DesktopButton {
                id: backButton
                objectName: "partyRoomBackButton"
                visible: root.recapMode
                text: "Back to room"
                size: "sm"
                variant: "ghost"
                onClicked: root.closeRecap()
            }

            DesktopButton {
                visible: !root.recapMode
                text: "Party rooms"
                size: "sm"
                variant: "ghost"
                onClicked: root.openRooms()
            }

            DesktopButton {
                id: refreshButton
                objectName: "partyRoomRefresh"
                visible: !root.recapMode
                text: "Refresh"
                iconName: "refresh"
                size: "sm"
                variant: "ghost"
                onClicked: {
                    root.loadPreview(false);
                    root.loadRecaps();
                }
            }
        }
    }

    Rectangle {
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: headerArea.bottom
        anchors.topMargin: 8
        height: 1
        color: DesktopTheme.color.border
    }

    Item {
        id: contentArea
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: headerArea.bottom
        anchors.bottom: parent.bottom
        anchors.topMargin: 9

        DesktopSpinner {
            id: loadingSpinner
            visible: root.state === "loading" && !root.recapMode
            running: visible
            anchors.centerIn: parent
        }

        DesktopErrorState {
            id: errorState
            anchors.centerIn: parent
            width: Math.min(parent.width - 48, 480)
            height: Math.max(170, implicitHeight)
            visible: root.state === "error" && !root.recapMode
            title: root.notFound ? "Party room not found" : "Could not load the party room"
            message: root.errorMessage
            retryText: root.notFound ? "" : "Try again"
            onRetryRequested: root.loadPreview(false)
        }

        Row {
            anchors.fill: parent
            visible: !root.recapMode && root.state === "ready" && root.room !== null
            spacing: 0

            Item {
                width: Math.max(0, parent.width - recapsSidebar.width)
                height: parent.height

                DesktopScrollArea {
                    anchors.fill: parent
                    visible: !root.roomRunning

                    Column {
                        x: 24
                        y: 20
                        width: Math.max(0, parent.width - 48)
                        spacing: 14

                        Rectangle {
                            id: waitingCard
                            objectName: "partyRoomWaitingCard"
                            visible: !root.roomRunning
                            width: parent.width
                            height: waitingColumn.implicitHeight + 28
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.width: 1
                            border.color: DesktopTheme.color.border

                            Column {
                                id: waitingColumn
                                x: 14
                                y: 14
                                width: parent.width - 28
                                spacing: 8

                                DesktopText {
                                    width: parent.width
                                    text: root.room ? String(root.room.name || "Party room") : "Party room"
                                    typeRole: DesktopTheme.text.title
                                    color: DesktopTheme.color.foreground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }

                                DesktopText {
                                    width: parent.width
                                    text: root.room ? "Owned by " + String(root.room.ownerName || "Unknown") : ""
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.mutedForeground
                                }

                                DesktopText {
                                    width: parent.width
                                    text: "No party is running in this room right now. Its link keeps working; the next party started here appears on this page."
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }

                                DesktopText {
                                    id: ownerHint
                                    objectName: "partyRoomOwnerHint"
                                    width: parent.width
                                    visible: root.ownedRoom && root.mayHost
                                    text: "You own this room. Start a party from a movie, episode, song or album and choose this room to open it here."
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.mutedForeground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }
                            }
                        }

                        Item { width: 1; height: 16 }
                    }
                }

                PartyStandingPanel {
                    id: standingPanel
                    anchors.fill: parent
                    visible: root.roomRunning
                    api: root.api
                    controller: root.controller
                    auth: root.auth
                    router: root.router
                    preview: root.roomParty
                    onStandingUpdated: function(nextPreview) { root.onStandingUpdated(nextPreview); }
                    onReloadRequested: {
                        root.loadPreview(true);
                        root.loadRecaps();
                    }
                    onRecapRequested: function(partyId, endedByAdministrator) {
                        root.showRecap(partyId, endedByAdministrator);
                    }
                    onPartyLeft: {
                        root.loadPreview(true);
                        root.loadRecaps();
                    }
                }
            }

            Rectangle {
                id: recapsSidebar
                width: Math.min(260, Math.max(120, Math.round(parent.width * 0.30)))
                height: parent.height
                color: DesktopTheme.color.sidebar
                border.width: 1
                border.color: DesktopTheme.color.border

                DesktopScrollArea {
                    id: recapsScroll
                    anchors.fill: parent

                    Column {
                        x: 14
                        y: 14
                        width: Math.max(0, recapsScroll.availableWidth - 28)
                        spacing: 10

                    DesktopText {
                        width: parent.width
                        text: "Past parties"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                    }

                    DesktopSpinner {
                        visible: root.recapsState === "loading"
                        running: visible
                        anchors.horizontalCenter: parent.horizontalCenter
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.recapsState === "error"
                        text: root.recapsError
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        visible: root.recapsState === "error"
                        text: "Try again"
                        size: "sm"
                        variant: "ghost"
                        onClicked: root.loadRecaps()
                    }

                    DesktopText {
                        id: recapsEmptyText
                        width: parent.width
                        visible: root.recapsState === "ready" && root.recaps.length === 0
                        text: "No ended parties in this room yet."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    Repeater {
                        id: recapsRepeater
                        model: root.recaps

                        delegate: Rectangle {
                            readonly property var pastData: modelData
                            width: parent.width
                            height: pastColumn.implicitHeight + 16
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.card
                            border.width: 1
                            border.color: DesktopTheme.color.border

                            Column {
                                id: pastColumn
                                x: 10
                                y: 8
                                width: parent.width - 20
                                spacing: 4

                                DesktopText {
                                    width: parent.width
                                    text: pastData
                                        ? (pastData.kind === "jam" ? "Jam" : "Watch party") : "Party"
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopText {
                                    width: parent.width
                                    text: pastData && pastData.endedAt
                                        ? "Ended " + String(pastData.endedAt) : ""
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }

                                DesktopButton {
                                    objectName: "partyRoomRecapButton-" + (pastData ? String(pastData.publicId || "") : "")
                                    text: "Show recap"
                                    size: "sm"
                                    variant: "secondary"
                                    onClicked: root.showRecap(pastData)
                                }
                            }
                        }
                    }

                        Item { width: 1; height: 12 }
                    }
                }
            }
        }

        PartyRecapPanel {
            id: recapPanel
            anchors.fill: parent
            visible: root.recapMode && root.recapSessionId.length > 0
            api: root.api
            controller: root.controller
            auth: root.auth
            router: root.router
            sessionId: root.recapSessionId
            endedByAdministrator: root.recapEndedByAdministrator
            onCloseRequested: root.closeRecap()
        }
    }

    Component.onCompleted: {
        root.loadPreview(false);
        root.loadRecaps();
        root.loadOwnership();
    }
}
