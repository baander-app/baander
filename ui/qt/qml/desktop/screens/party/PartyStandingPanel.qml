import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Renders where the signed-in user stands with a party link: join with an invitation or decline it, ask to
 * join, wait or cancel a request, see why they are barred or that it ended, or take part in the
 * session. `preview` is what `party.preview` says of the party.
 */
FocusScope {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: null
    property var router: null
    property var preview: null

    property string actionError: ""
    property string notice: ""
    property string pendingAction: ""

    readonly property string status: root.preview && root.preview.status ? String(root.preview.status) : ""
    /** Why the user is not taking part, or what they can do about it. */
    readonly property string message: root.preview ? String(root.preview.message) : ""

    /** The user takes part, so the panel shows the party itself. */
    readonly property bool takesPart: root.status === "member" && root.preview !== null

    readonly property alias joinButton: joinButton
    readonly property alias declineButton: declineButton
    readonly property alias askButton: askButton
    readonly property alias cancelRequestButton: cancelRequestButton
    readonly property alias showRecapButton: showRecapButton
    readonly property alias sessionPanel: sessionPanel
    readonly property alias entry: entry

    signal reloadRequested()
    signal recapRequested(string partyId, bool endedByAdministrator)
    signal partyLeft()

    function focusInitial() {
        if (joinButton.visible) joinButton.forceActiveFocus();
        else if (askButton.visible) askButton.forceActiveFocus();
        else if (showRecapButton.visible) showRecapButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

    function partyId() {
        return root.preview && root.preview.publicId ? String(root.preview.publicId) : "";
    }

    /** `refusal` begins the message of a failed operation. */
    function act(action, name, refusal, done) {
        root.pendingAction = action;
        root.actionError = "";
        root.notice = "";
        actions.call(name, { publicId: root.partyId() }, function(reply) {
            root.pendingAction = "";
            if (!reply.ok) {
                root.actionError = refusal + ": " + reply.error;
                return;
            }
            root.notice = reply.value.message;
            if (done) done();
        });
    }

    function joinParty() {
        root.pendingAction = "join";
        root.actionError = "";
        root.notice = "";
        entry.join(root.partyId());
    }

    function declineInvitation() {
        // The button goes with the invitation, and what follows it is Join.
        root.act("decline", "party.declineInvitation", "Could not decline the invitation", () => joinButton.forceActiveFocus());
    }
    function askToJoin() { root.act("ask", "party.askToJoin", "Could not ask to join"); }
    function cancelRequest() { root.act("cancel", "party.cancelRequest", "Could not cancel the request"); }

    function requestRecap() {
        if (!root.preview) return;
        root.recapRequested(root.partyId(), root.preview.endedByAdministrator === true);
    }

    onPreviewChanged: {
        root.actionError = "";
        root.notice = "";
    }

    ClientActions {
        id: actions
        client: root.client
    }

    PartyEntry {
        id: entry
        client: root.client
        controller: root.controller
        onEntered: root.pendingAction = ""
        onCancelled: root.pendingAction = ""
        onRefused: answer => {
            root.pendingAction = "";
            root.actionError = "Could not join the party: " + answer.error;
        }
    }

    anchors.fill: parent
    focus: false

    PartySessionPanel {
        id: sessionPanel
        anchors.fill: parent
        visible: root.takesPart
        client: root.client
        controller: root.controller
        router: root.router
        sessionId: root.status === "member" ? root.partyId() : ""
        onSessionLeft: root.partyLeft()
        onEnded: root.reloadRequested()
        onRecapRequested: function(partyId, endedByAdministrator) {
            root.recapRequested(partyId, endedByAdministrator);
        }
    }

    Rectangle {
        anchors.fill: parent
        visible: root.status !== "member"
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        anchors.fill: parent
        visible: root.status !== "member"

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            Column {
                width: parent.width
                spacing: 4

                DesktopText {
                    width: parent.width
                    text: root.preview ? String(root.preview.kindLabel) : ""
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }

                DesktopText {
                    width: parent.width
                    text: root.preview ? String(root.preview.hostLine) : ""
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            Rectangle {
                objectName: "partyStandingError"
                width: parent.width
                height: standingErrorText.implicitHeight + 18
                visible: root.actionError.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.destructive

                DesktopText {
                    id: standingErrorText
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
                objectName: "partyStandingNotice"
                width: parent.width
                height: standingNoticeText.implicitHeight + 18
                visible: root.notice.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.border

                DesktopText {
                    id: standingNoticeText
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.notice
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.foreground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopCard {
                width: parent.width
                visible: root.status === "invited"

                Column {
                    width: parent.width
                    spacing: 10

                    DesktopText {
                        width: parent.width
                        text: root.message
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    Row {
                        spacing: 8

                        DesktopButton {
                            id: joinButton
                            objectName: "partyJoinButton"
                            visible: root.status === "invited"
                            text: root.pendingAction === "join" ? "Joining…" : "Join"
                            variant: "primary"
                            size: "sm"
                            enabled: root.pendingAction.length === 0
                            onClicked: root.joinParty()
                        }

                        DesktopButton {
                            id: declineButton
                            objectName: "partyDeclineButton"
                            visible: root.preview !== null && root.preview.mayDecline === true
                            text: root.pendingAction === "decline" ? "Declining…" : "Decline"
                            variant: "ghost"
                            size: "sm"
                            enabled: root.pendingAction.length === 0
                            onClicked: root.declineInvitation()
                        }
                    }
                }
            }

            DesktopCard {
                width: parent.width
                visible: root.status === "can_ask"

                Column {
                    width: parent.width
                    spacing: 10

                    DesktopText {
                        width: parent.width
                        text: root.message
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        id: askButton
                        objectName: "partyAskButton"
                        visible: root.status === "can_ask"
                        text: root.pendingAction === "ask" ? "Asking…" : "Ask to join"
                        variant: "primary"
                        size: "sm"
                        enabled: root.pendingAction.length === 0
                        onClicked: root.askToJoin()
                    }
                }
            }

            DesktopCard {
                width: parent.width
                visible: root.status === "requested"

                Column {
                    width: parent.width
                    spacing: 10

                    DesktopText {
                        width: parent.width
                        text: root.message
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        text: root.preview !== null && root.preview.hint ? root.preview.hint : ""
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        id: cancelRequestButton
                        objectName: "partyCancelRequestButton"
                        visible: root.status === "requested"
                        text: root.pendingAction === "cancel" ? "Cancelling…" : "Cancel request"
                        variant: "ghost"
                        size: "sm"
                        enabled: root.pendingAction.length === 0
                        onClicked: root.cancelRequest()
                    }
                }
            }

            DesktopCard {
                width: parent.width
                visible: root.status === "barred"

                DesktopText {
                    width: parent.width
                    text: root.message
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopCard {
                width: parent.width
                visible: root.status === "ended"

                Column {
                    width: parent.width
                    spacing: 10

                    DesktopText {
                        width: parent.width
                        text: root.message
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        id: showRecapButton
                        objectName: "partyShowRecapButton"
                        visible: root.preview !== null && root.preview.recap === true
                        text: "See what played"
                        size: "sm"
                        variant: "secondary"
                        onClicked: root.requestRecap()
                    }
                }
            }

            Item { width: 1; height: 16 }
        }
    }
}
