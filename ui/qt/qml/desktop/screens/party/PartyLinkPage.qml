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
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property string routeName: "party.link"

    property string state: "idle"
    property string errorMessage: ""
    property bool errorNotFound: false
    property var preview: null
    property bool recapMode: false
    property string recapSessionId: ""
    property bool recapEndedByAdministrator: false
    property int loadGeneration: 0

    readonly property string partyPublicId: root.params && root.params.publicId !== undefined
        ? String(root.params.publicId) : ""

    readonly property alias header: header
    readonly property alias refreshButton: refreshButton
    readonly property alias backButton: backButton
    readonly property alias loadingSpinner: loadingSpinner
    readonly property alias errorState: errorState
    readonly property alias standingPanel: standingPanel
    readonly property alias recapPanel: recapPanel

    signal previewLoaded(var partyPreview)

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

    function responseError(response) {
        if (!response) return "The request failed.";
        if (response.errorReason && String(response.errorReason).length > 0) {
            return root.reasonMessage(String(response.errorReason));
        }
        if (response.error && String(response.error).length > 0) return String(response.error);
        if (response.status === 404) return "The party link does not exist or the party has ended.";
        if (response.status) return "The server answered with status " + response.status + ".";
        return "The request failed.";
    }

    function reasonMessage(reason) {
        switch (String(reason || "")) {
        case "party_ended": return "This party has ended.";
        case "party_full": return "This party is full.";
        case "party_not_invited": return "You need an invitation to join this party.";
        case "party_in_another_party": return "You already take part in another party.";
        case "parties_switched_off": return "Parties are switched off on this server.";
        default: return reason ? String(reason) : "The request failed.";
        }
    }

    function loadPreview(silent) {
        if (root.partyPublicId.length === 0) {
            root.state = "error";
            root.errorMessage = "No party link was named.";
            root.errorNotFound = true;
            return;
        }
        if (!root.api) {
            root.state = "error";
            root.errorMessage = "The desktop API bridge is not connected.";
            root.errorNotFound = false;
            return;
        }
        root.loadGeneration += 1;
        const generation = root.loadGeneration;
        if (silent !== true) {
            root.state = "loading";
            root.errorMessage = "";
            root.errorNotFound = false;
        }
        root.api.get("/api/party/sessions/" + encodeURIComponent(root.partyPublicId) + "/preview",
                     function(response) {
            if (generation !== root.loadGeneration) return;
            if (!response || response.ok !== true) {
                if (silent === true && root.state === "ready") return;
                root.state = "error";
                root.errorNotFound = response && response.status === 404;
                root.errorMessage = response && response.status === 404
                    ? "The party link does not exist or the party has ended."
                    : root.responseError(response);
                return;
            }
            const payload = response.data && response.data.data ? response.data.data : response.data;
            if (!payload || typeof payload !== "object") {
                root.state = "error";
                root.errorMessage = "The party link answer was empty.";
                return;
            }
            root.preview = payload;
            root.state = "ready";
            root.errorMessage = "";
            root.previewLoaded(payload);
        });
    }

    function reload() {
        root.recapMode = false;
        root.recapSessionId = "";
        root.loadPreview(false);
    }

    function onStandingUpdated(nextPreview) {
        if (!nextPreview) return;
        root.preview = nextPreview;
        if (root.state !== "ready") root.state = "ready";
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

    Timer {
        id: pollTimer
        interval: 4000
        repeat: true
        running: root.visible && root.state === "ready" && !root.recapMode && root.preview !== null
            && root.preview.status !== "member" && root.preview.status !== "ended"
        onTriggered: root.loadPreview(true)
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
            subtitle: root.recapMode ? "What the party played and added."
                : "Join from the party link, wait for the host, or read the ended recap."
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
                visible: !root.recapMode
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
            api: root.api
            controller: root.controller
            auth: root.auth
            router: root.router
            preview: root.preview
            onStandingUpdated: function(nextPreview) { root.onStandingUpdated(nextPreview); }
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
            api: root.api
            controller: root.controller
            auth: root.auth
            router: root.router
            sessionId: root.recapSessionId
            endedByAdministrator: root.recapEndedByAdministrator
            onCloseRequested: root.closeRecap()
        }
    }

    Component.onCompleted: root.loadPreview(false)
}
