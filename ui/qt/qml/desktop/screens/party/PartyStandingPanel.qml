import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Renders where the signed-in user stands with a party link: join with an invitation, ask to
 * join, wait or cancel a request, see why they are barred or that it ended, or take part in the
 * session. Preview updates come from the public party endpoints.
 */
FocusScope {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var preview: null

    property string actionError: ""
    property string lastErrorReason: ""
    property string notice: ""
    property string pendingAction: ""

    readonly property string status: root.preview && root.preview.status ? String(root.preview.status) : ""
    readonly property string kindText: root.preview && root.preview.kind === "jam" ? "Jam" : "Watch party"
    readonly property string hostText: {
        if (!root.preview) return "";
        return root.preview.hostDisplayName && String(root.preview.hostDisplayName).length > 0
            ? "Hosted by " + String(root.preview.hostDisplayName)
            : "The party has no host";
    }

    readonly property alias joinButton: joinButton
    readonly property alias askButton: askButton
    readonly property alias cancelRequestButton: cancelRequestButton
    readonly property alias showRecapButton: showRecapButton
    readonly property alias sessionPanel: sessionPanel

    signal standingUpdated(var preview)
    signal reloadRequested()
    signal recapRequested(string partyId, bool endedByAdministrator)
    signal partyLeft()

    function focusInitial() {
        if (joinButton.visible) joinButton.forceActiveFocus();
        else if (askButton.visible) askButton.forceActiveFocus();
        else if (showRecapButton.visible) showRecapButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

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
        case "party_join_declined": return "The host declined the request to join this party.";
        case "party_removed_by_host": return "The host removed this member from the party.";
        case "party_removed_by_administrator": return "An administrator removed this member from the party.";
        case "parties_switched_off": return "Parties are switched off on this server.";
        case "party_concurrent_limit": return "The server's party limit has been reached.";
        case "party_no_stream_free": return "No party stream is free right now.";
        case "party_may_not_host": return "You may not host parties.";
        case "party_queue_full": return "The party queue is full.";
        case "party_in_another_party": return "You already take part in another party.";
        case "party_not_invited": return "You need an invitation to join this party.";
        case "party_invitee_removed_by_administrator": return "An administrator removed this user from the party.";
        case "party_room_busy": return "A party is already running in this room.";
        default: return reason ? String(reason) : "The party request failed.";
        }
    }

    function barredMessage() {
        if (!root.preview) return "";
        switch (String(root.preview.barSource || "")) {
        case "removed_by_host": return "The host removed you from this party.";
        case "removed_by_administrator": return "An administrator removed you from this party.";
        case "declined_by_host":
        default:
            return "The host declined your request to join this party.";
        }
    }

    function copyPreview(overrides) {
        const base = {};
        if (root.preview) {
            for (const key in root.preview) base[key] = root.preview[key];
        }
        if (overrides) {
            for (const other in overrides) base[other] = overrides[other];
        }
        return base;
    }

    function partyId() {
        return root.preview && root.preview.publicId ? String(root.preview.publicId) : "";
    }

    function joinParty() {
        const id = root.partyId();
        if (id.length === 0 || !root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.pendingAction = "join";
        root.actionError = "";
        root.notice = "";
        root.api.post("/api/party/sessions/" + encodeURIComponent(id) + "/join", {}, function(response) {
            root.pendingAction = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not join the party: " + root.responseError(response);
                return;
            }
            root.notice = "Joined the party.";
            if (root.controller && root.controller.party) root.controller.party.enter(id);
            root.standingUpdated(root.copyPreview({ status: "member" }));
        });
    }

    function askToJoin() {
        const id = root.partyId();
        if (id.length === 0 || !root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.pendingAction = "ask";
        root.actionError = "";
        root.notice = "";
        root.api.post("/api/party/sessions/" + encodeURIComponent(id) + "/requests/", {}, function(response) {
            root.pendingAction = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not ask to join: " + root.responseError(response);
                return;
            }
            const payload = response.data && response.data.data ? response.data.data : null;
            root.notice = "The host has been asked to let you in.";
            root.standingUpdated(payload && typeof payload === "object"
                ? payload : root.copyPreview({ status: "requested" }));
        });
    }

    function cancelRequest() {
        const id = root.partyId();
        if (id.length === 0 || !root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.pendingAction = "cancel";
        root.actionError = "";
        root.notice = "";
        const callback = function(response) {
            root.pendingAction = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not cancel the request: " + root.responseError(response);
                return;
            }
            root.notice = "Join request cancelled.";
            root.reloadRequested();
        };
        if (typeof root.api.remove === "function") {
            root.api.remove("/api/party/sessions/" + encodeURIComponent(id) + "/requests/me", {}, callback);
        } else if (typeof root.api.del === "function") {
            root.api.del("/api/party/sessions/" + encodeURIComponent(id) + "/requests/me", {}, callback);
        } else {
            root.pendingAction = "";
            root.actionError = "The desktop API bridge does not support DELETE requests.";
        }
    }

    function requestRecap() {
        if (!root.preview) return;
        root.recapRequested(root.partyId(), root.preview.endedByAdministrator === true);
    }

    Timer {
        id: requestLapseTimer
        repeat: false
        onTriggered: root.reloadRequested()
    }

    onPreviewChanged: {
        root.actionError = "";
        root.lastErrorReason = "";
        root.notice = "";
        requestLapseTimer.stop();
        if (root.preview && String(root.preview.status || "") === "requested" && root.preview.requestExpiresAt) {
            const expires = Date.parse(String(root.preview.requestExpiresAt));
            if (isFinite(expires)) requestLapseTimer.interval = Math.max(0, Math.min(2147483647, expires - Date.now()));
            if (requestLapseTimer.interval > 0) requestLapseTimer.restart();
        }
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    PartySessionPanel {
        id: sessionPanel
        anchors.fill: parent
        visible: root.status === "member" && root.preview !== null
        api: root.api
        controller: root.controller
        auth: root.auth
        router: root.router
        sessionId: root.preview && root.preview.publicId ? String(root.preview.publicId) : ""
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
                    text: root.kindText
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }

                DesktopText {
                    width: parent.width
                    text: root.hostText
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
                        text: "You have been invited to this party."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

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
                        text: "This party is running. Ask the host to let you in."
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
                        text: root.preview && root.preview.hostDisplayName
                            ? "Waiting for " + String(root.preview.hostDisplayName) + " to answer your request."
                            : "Waiting for the host to answer your request."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        text: "The request lapses after 15 minutes."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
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
                    text: root.barredMessage()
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
                        text: root.preview && root.preview.endedByAdministrator === true
                            ? "An administrator ended this party." : "This party has ended."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        id: showRecapButton
                        objectName: "partyShowRecapButton"
                        visible: root.preview !== null && root.preview.recap === true
                        text: "Show recap"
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
