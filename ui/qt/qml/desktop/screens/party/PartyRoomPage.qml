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
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string routeName: "party.room"

    readonly property string state: roomRead.loading ? "loading" : root.room !== null ? "ready" : "error"
    readonly property string errorMessage: root.roomPublicId.length === 0 ? "No party room was named." : roomRead.errorMessage
    readonly property bool notFound: root.roomPublicId.length === 0 || roomRead.notFound
    readonly property var room: roomRead.value
    readonly property string recapsState: recapsRead.loading ? "loading" : recapsRead.errorMessage.length > 0 ? "error" : "ready"
    readonly property alias recaps: recapsRead.rows
    property bool recapMode: false
    property string recapSessionId: ""
    property bool recapEndedByAdministrator: false
    readonly property bool mayHost: hostingRead.value !== null && hostingRead.value.mayHost
    readonly property bool ownedRoom: ownRoomsRead.rows.some(own => own.publicId === root.roomPublicId)

    readonly property string roomPublicId: root.params && root.params.publicId !== undefined
        ? String(root.params.publicId) : ""
    readonly property var roomParty: root.room ? root.room.party : null
    readonly property bool roomRunning: root.room !== null && root.room.running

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

    function loadPreview(silent) {
        if (silent) roomRead.refresh();
        else roomRead.retry();
        recapsRead.refresh();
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
    }

    /** An unreadable date is an empty string. */
    function endedText(iso) {
        const day = dates.day(iso);
        return day.length > 0 ? "Ended " + day + ", " + new Date(iso).toLocaleTimeString(Qt.locale(), Locale.ShortFormat) : "";
    }

    function openRooms() {
        if (root.router && typeof root.router.navigate === "function") {
            root.router.navigate("/party/rooms");
        }
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    SettingsDates { id: dates }

    ClientRead {
        id: roomRead
        client: root.client
        name: root.roomPublicId.length > 0 ? "party.room" : ""
        parameters: ({ publicId: root.roomPublicId })
        held: root.recapMode
    }

    ClientRead {
        id: recapsRead
        client: root.client
        name: root.roomPublicId.length > 0 ? "party.roomRecaps" : ""
        parameters: ({ publicId: root.roomPublicId })
        held: root.recapMode
    }

    ClientRead {
        id: hostingRead
        client: root.client
        name: "party.hosting"
    }

    ClientRead {
        id: ownRoomsRead
        client: root.client
        name: "party.rooms"
        active: root.mayHost
        // Whose room it is does not change under the page.
        held: true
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
                ? "What the party played, and who added it."
                : (root.room
                    ? root.room.ownerName + "’s room · " + root.room.statusLabel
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
                // The party itself has one.
                visible: !root.recapMode && !standingPanel.takesPart
                text: "Refresh"
                iconName: "refresh"
                size: "sm"
                variant: "ghost"
                onClicked: root.loadPreview(false)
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
                                    text: root.room ? root.room.ownerName + "’s room" : ""
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.mutedForeground
                                }

                                DesktopText {
                                    width: parent.width
                                    text: "No party is on right now. This page shows the next one as soon as it starts."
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
                                    text: "To start a party here, choose Start a watch party in a room or Start a jam in a room from the menu of a movie, an episode, a song or an album."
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
                    client: root.client
                    controller: root.controller
                    router: root.router
                    preview: root.roomParty
                    onReloadRequested: root.loadPreview(true)
                    onRecapRequested: function(partyId, endedByAdministrator) {
                        root.showRecap(partyId, endedByAdministrator);
                    }
                    onPartyLeft: root.loadPreview(true)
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
                        text: recapsRead.errorMessage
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
                        onClicked: recapsRead.retry()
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
                                    text: pastData.kindLabel
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopText {
                                    width: parent.width
                                    text: root.endedText(pastData.endedAt)
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }

                                DesktopButton {
                                    objectName: "partyRoomRecapButton-" + (pastData ? String(pastData.publicId || "") : "")
                                    text: "See what played"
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
            client: root.client
            sessionId: root.recapSessionId
            endedByAdministrator: root.recapEndedByAdministrator
            onCloseRequested: root.closeRecap()
        }
    }
}
