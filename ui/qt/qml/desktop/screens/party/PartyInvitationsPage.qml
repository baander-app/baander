import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Pending party invitations the signed-in user can join from their party link. */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property string routeName: "party.invitations"

    property string state: "loading"
    property string errorMessage: ""
    property string actionError: ""
    property string lastErrorReason: ""
    property string pendingPartyId: ""
    property var invitations: []
    property int loadGeneration: 0

    readonly property alias header: header
    readonly property alias invitationsRepeater: invitationsRepeater
    readonly property alias errorState: errorState
    readonly property alias emptyState: emptyState
    readonly property alias loadingSpinner: loadingSpinner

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
        case "party_ended": return "This party has ended.";
        case "party_full": return "This party is full.";
        case "party_not_invited": return "You need an invitation to join this party.";
        case "party_in_another_party": return "You already take part in another party.";
        case "parties_switched_off": return "Parties are switched off on this server.";
        case "party_may_not_host": return "You may not host parties.";
        case "party_room_busy": return "A party is already running in this room.";
        default: return reason ? String(reason) : "The party request failed.";
        }
    }

    function load() {
        if (!root.api) {
            root.state = "error";
            root.errorMessage = "The desktop API bridge is not connected.";
            return;
        }
        root.loadGeneration += 1;
        const generation = root.loadGeneration;
        root.state = "loading";
        root.errorMessage = "";
        root.api.get("/api/party/sessions/invitations", function(response) {
            if (generation !== root.loadGeneration) return;
            if (!response || response.ok !== true) {
                root.state = "error";
                root.errorMessage = root.responseError(response);
                return;
            }
            const payload = response.data && response.data.data !== undefined ? response.data.data : response.data;
            root.invitations = Array.isArray(payload) ? payload : [];
            root.state = "ready";
        });
    }

    function reload() { root.load(); }

    function joinInvitation(invitation) {
        const partyId = typeof invitation === "string"
            ? invitation : (invitation && invitation.partyId ? String(invitation.partyId) : "");
        if (partyId.length === 0 || root.pendingPartyId.length > 0) return;
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.actionError = "";
        root.pendingPartyId = partyId;
        root.api.post("/api/party/sessions/" + encodeURIComponent(partyId) + "/join", {}, function(response) {
            root.pendingPartyId = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not join the party: " + root.responseError(response);
                root.load();
                return;
            }
            root.actionError = "";
            if (root.controller && root.controller.party) root.controller.party.enter(partyId);
            if (root.router && typeof root.router.navigate === "function") {
                root.router.navigate("/party/" + encodeURIComponent(partyId));
            }
        });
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
                title: "Party Invitations"
                subtitle: "Party invitations waiting for your answer."
                iconName: "party"
            }

            Rectangle {
                objectName: "partyInvitationsError"
                width: parent.width
                height: errorLabel.implicitHeight + 18
                visible: root.actionError.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.destructive

                DesktopText {
                    id: errorLabel
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.actionError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopSpinner {
                id: loadingSpinner
                visible: root.state === "loading"
                running: visible
                anchors.horizontalCenter: parent.horizontalCenter
            }

            DesktopErrorState {
                id: errorState
                width: parent.width
                height: Math.max(160, implicitHeight)
                visible: root.state === "error"
                title: "Could not load party invitations"
                message: root.errorMessage
                onRetryRequested: root.reload()
            }

            DesktopEmptyState {
                id: emptyState
                width: parent.width
                height: Math.max(160, implicitHeight)
                visible: root.state === "ready" && root.invitations.length === 0
                iconName: "party"
                title: "No party invitations right now."
                description: "When a host invites you to a running party, it appears here."
            }

            Column {
                width: parent.width
                spacing: 10
                visible: root.state === "ready" && root.invitations.length > 0

                Repeater {
                    id: invitationsRepeater
                    model: root.invitations

                    delegate: Rectangle {
                        readonly property var invitationData: modelData
                        readonly property string partyId: invitationData && invitationData.partyId
                            ? String(invitationData.partyId) : ""
                        width: parent.width
                        height: 72
                        radius: DesktopTheme.radius.lg
                        color: DesktopTheme.color.card
                        border.width: 1
                        border.color: DesktopTheme.color.border

                        RowLayout {
                            anchors.fill: parent
                            anchors.leftMargin: 14
                            anchors.rightMargin: 14
                            spacing: 12

                            Column {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                Layout.alignment: Qt.AlignVCenter
                                spacing: 3

                                DesktopText {
                                    width: parent.width
                                    text: invitationData
                                        ? (invitationData.kind === "jam" ? "Jam" : "Watch party") : "Party"
                                    typeRole: DesktopTheme.text.bodySm
                                    fontWeight: 500
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopText {
                                    width: parent.width
                                    text: invitationData && invitationData.hostDisplayName
                                        ? "Hosted by " + String(invitationData.hostDisplayName)
                                        : "Host not named"
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }

                            DesktopButton {
                                id: joinButton
                                objectName: "partyInvitationJoin-" + partyId
                                Layout.alignment: Qt.AlignVCenter
                                text: root.pendingPartyId === partyId ? "Joining…" : "Join"
                                size: "sm"
                                variant: "primary"
                                enabled: root.pendingPartyId.length === 0
                                onClicked: root.joinInvitation(invitationData)
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    Component.onCompleted: root.load()
}
