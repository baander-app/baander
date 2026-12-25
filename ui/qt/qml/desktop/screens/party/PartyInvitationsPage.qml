import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The party invitations that the signed-in user has not answered, each to join or to decline. */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string routeName: "party.invitations"

    readonly property string state: invitationsRead.loading ? "loading" : root.errorMessage.length > 0 ? "error" : "ready"
    readonly property alias errorMessage: invitationsRead.errorMessage
    readonly property alias invitations: invitationsRead.rows
    property string actionError: ""
    property string lastErrorReason: ""
    /** The party of the invitation that is being answered, and whether the answer is no. */
    property string pendingPartyId: ""
    property bool declining: false
    /** An invitation is being answered, or the list still shows one that was. */
    readonly property bool busy: root.pendingPartyId.length > 0 || invitationsRead.refreshing

    readonly property alias header: header
    readonly property alias invitationsRepeater: invitationsRepeater
    readonly property alias errorState: errorState
    readonly property alias emptyState: emptyState
    readonly property alias loadingSpinner: loadingSpinner
    readonly property alias entry: entry

    function focusInitial() { root.forceActiveFocus(); }

    function load() { invitationsRead.retry(); }

    /** Marks the invitation as being answered. False while another one is, which then goes first. */
    function beginAnswer(partyId, declining) {
        if (partyId.length === 0 || root.busy) return false;
        root.actionError = "";
        root.lastErrorReason = "";
        root.declining = declining;
        root.pendingPartyId = partyId;
        return true;
    }

    function joinInvitation(invitation) {
        const partyId = invitation && invitation.partyId ? String(invitation.partyId) : "";
        if (root.beginAnswer(partyId, false)) entry.join(partyId);
    }

    function declineInvitation(partyId) {
        if (!root.beginAnswer(partyId, true)) return;
        actions.call("party.declineInvitation", { publicId: partyId }, function(reply) {
            if (!reply.ok) return root.showRefusal("Could not decline the invitation: ", reply);
            invitationsRead.refresh();
            root.pendingPartyId = "";
            root.focusInitial();
        });
    }

    function openParty(partyId) {
        root.pendingPartyId = "";
        if (root.router && typeof root.router.navigate === "function") {
            root.router.navigate("/party/" + encodeURIComponent(partyId));
        }
    }

    function showRefusal(what, answer) {
        root.pendingPartyId = "";
        root.lastErrorReason = answer.reason;
        root.actionError = what + answer.error;
        invitationsRead.refresh();
    }

    ClientRead {
        id: invitationsRead
        client: root.client
        name: "party.invitations"
        held: entry.busy
    }

    ClientActions {
        id: actions
        client: root.client
    }

    PartyEntry {
        id: entry
        client: root.client
        controller: root.controller
        onEntered: partyId => root.openParty(partyId)
        onRefused: answer => root.showRefusal("Could not join the party: ", answer)
        onCancelled: root.pendingPartyId = ""
    }

    anchors.fill: parent
    focus: false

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
                title: "Party invitations"
                subtitle: "Parties that a host has invited you to."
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
                onRetryRequested: root.load()
            }

            DesktopEmptyState {
                id: emptyState
                width: parent.width
                height: Math.max(160, implicitHeight)
                visible: root.state === "ready" && root.invitations.length === 0
                iconName: "party"
                title: "You have no party invitations."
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
                        height: DesktopTheme.scaled(72)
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
                                    text: invitationData.kindLabel
                                    typeRole: DesktopTheme.text.bodySm
                                    fontWeight: 500
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopText {
                                    width: parent.width
                                    text: invitationData.hostLine
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }

                            DesktopButton {
                                id: joinButton
                                objectName: "partyInvitationJoin-" + partyId
                                Layout.alignment: Qt.AlignVCenter
                                text: root.pendingPartyId === partyId && !root.declining ? "Joining…" : "Join"
                                Accessible.name: text + ": " + invitationData.hostLine
                                size: "sm"
                                variant: "primary"
                                enabled: !root.busy
                                onClicked: root.joinInvitation(invitationData)
                            }

                            DesktopButton {
                                objectName: "partyInvitationDecline-" + partyId
                                Layout.alignment: Qt.AlignVCenter
                                text: root.pendingPartyId === partyId && root.declining ? "Declining…" : "Decline"
                                Accessible.name: text + ": " + invitationData.hostLine
                                size: "sm"
                                variant: "ghost"
                                enabled: !root.busy
                                onClicked: root.declineInvitation(partyId)
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }
}
