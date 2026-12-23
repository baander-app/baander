import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A party's link: preview, join/request actions, the member session and the ended recap. */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string routeName: "party.link"

    readonly property string state: previewRead.loading ? "loading" : root.preview !== null ? "ready" : "error"
    readonly property string errorMessage: root.partyPublicId.length === 0 ? "No party link was named." : previewRead.errorMessage
    readonly property bool errorNotFound: root.partyPublicId.length === 0 || previewRead.notFound
    readonly property var preview: previewRead.value
    property bool recapMode: false
    property string recapSessionId: ""
    property bool recapEndedByAdministrator: false

    readonly property string partyPublicId: root.params && root.params.publicId !== undefined
        ? String(root.params.publicId) : ""

    readonly property alias header: header
    readonly property alias refreshButton: refreshButton
    readonly property alias backButton: backButton
    readonly property alias loadingSpinner: loadingSpinner
    readonly property alias errorState: errorState
    readonly property alias standingPanel: standingPanel
    readonly property alias recapPanel: recapPanel

    function focusInitial() {
        if (root.recapMode && root.recapPanel) {
            root.recapPanel.focusInitial();
            return;
        }
        if (root.standingPanel && root.standingPanel.visible) {
            root.standingPanel.focusInitial();
            return;
        }
        root.forceActiveFocus();
    }

    function loadPreview(silent) {
        if (silent) previewRead.refresh();
        else previewRead.retry();
    }

    function showRecap(partyId, endedByAdministrator) {
        root.recapSessionId = partyId && String(partyId).length > 0 ? String(partyId) : root.partyPublicId;
        root.recapEndedByAdministrator = endedByAdministrator === true;
        root.recapMode = true;
    }

    function closeRecap() {
        root.recapMode = false;
        root.loadPreview(true);
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    ClientRead {
        id: previewRead
        client: root.client
        name: root.partyPublicId.length > 0 ? "party.preview" : ""
        parameters: ({ publicId: root.partyPublicId })
        // An ended party stays as it is.
        held: root.recapMode || (value !== null && value.status === "ended")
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
            title: root.recapMode ? "Party recap" : "Party"
            subtitle: root.recapMode ? "What the party played, and who added it."
                : standingPanel.takesPart ? "" : "Join from the party link, wait for the host, or see what played."
            iconName: "party"
        }

        Row {
            id: buttonsRow
            anchors.right: parent.right
            anchors.verticalCenter: parent.verticalCenter
            spacing: 8

            DesktopButton {
                id: backButton
                objectName: "partyLinkBackButton"
                visible: root.recapMode
                text: "Back to party"
                size: "sm"
                variant: "ghost"
                onClicked: root.closeRecap()
            }

            DesktopButton {
                id: refreshButton
                objectName: "partyLinkRefresh"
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
            title: root.errorNotFound ? "Party not found" : "Could not load the party link"
            message: root.errorMessage
            retryText: root.errorNotFound ? "" : "Try again"
            onRetryRequested: root.loadPreview(false)
        }

        PartyStandingPanel {
            id: standingPanel
            anchors.fill: parent
            visible: root.state === "ready" && root.preview !== null && !root.recapMode
            client: root.client
            controller: root.controller
            router: root.router
            preview: root.preview
            onReloadRequested: root.loadPreview(true)
            onRecapRequested: function(partyId, endedByAdministrator) {
                root.showRecap(partyId, endedByAdministrator);
            }
            onPartyLeft: root.loadPreview(true)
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
