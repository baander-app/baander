import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A party session's stage, members, join requests, queue and host/playback controls. It reads
 * and changes state over the public party HTTP API and polls while visible. Whether this device
 * plays the party, and stepping out, coming back and leaving here, go through the party playback
 * of `controller.party`, which holds the players.
 */
FocusScope {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property string sessionId: ""
    /** Plays the party shown here on this device; null while the account follows another party or none. */
    readonly property var playback: root.controller && root.controller.party && root.sessionId.length > 0
        && root.controller.party.sessionId === root.sessionId ? root.controller.party : null
    readonly property bool playsHere: root.playback !== null && root.playback.playsHere === true
    readonly property bool steppedOut: root.playsHere ? root.playback.mode === "stepped-out"
        : root.me !== null && root.me.state === "stepped_out"
    property bool autoRefresh: true
    property int pollInterval: 5000

    property var party: null
    property string state: "idle"
    property string errorMessage: ""
    property string actionError: ""
    property string lastErrorReason: ""
    property string notice: ""
    property string pendingAction: ""
    property var joinRequests: []
    property string requestsError: ""
    property int loadGeneration: 0
    property int requestsGeneration: 0

    readonly property string userId: {
        if (!root.auth) return "";
        if (root.auth.publicId !== undefined && root.auth.publicId !== null) return String(root.auth.publicId);
        if (root.auth.user && root.auth.user.publicId) return String(root.auth.user.publicId);
        return "";
    }
    readonly property bool isGuest: root.auth !== null && root.auth !== undefined && root.auth.guest === true
    readonly property bool isHost: root.party !== null && root.userId.length > 0
        && root.party.hostUserId !== null && root.party.hostUserId !== undefined
        && String(root.party.hostUserId) === root.userId
    readonly property bool hasControl: root.isHost || (root.party !== null
        && root.party.controlShared === true
        && root.party.hostUserId !== null && root.party.hostUserId !== undefined)
    readonly property var members: root.party && root.party.members && Array.isArray(root.party.members) ? root.party.members : []
    readonly property var queue: root.party && root.party.queue && Array.isArray(root.party.queue) ? root.party.queue : []
    readonly property var waitingItems: root.computeWaitingItems()
    readonly property var currentQueueItem: root.computeCurrentQueueItem()
    readonly property var me: root.computeMe()
    readonly property string hostName: root.memberName(root.party ? root.party.hostUserId : null)

    readonly property alias headerTitle: titleText
    readonly property alias refreshButton: refreshButton
    readonly property alias sharedControlSwitch: sharedControlSwitch
    readonly property alias waitEveryoneSwitch: waitEveryoneSwitch
    readonly property alias endPartyButton: endPartyButton
    readonly property alias leaveButton: leaveButton
    readonly property alias stepOutButton: stepOutButton
    readonly property alias returnButton: returnButton
    readonly property alias playHereButton: playHereButton
    readonly property alias skipButton: skipButton
    readonly property alias queueRepeater: queueRepeater
    readonly property alias membersRepeater: membersRepeater
    readonly property alias requestsRepeater: requestsRepeater
    readonly property alias errorState: errorState
    readonly property alias loadingSpinner: loadingSpinner

    signal sessionLeft()
    signal ended()
    signal recapRequested(string partyId, bool endedByAdministrator)

    function focusInitial() { refreshButton.forceActiveFocus(); }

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
        case "access_ended": return "Access to this media has ended.";
        case "party_not_found": return "The party no longer exists.";
        default: return reason ? String(reason) : "The party request failed.";
        }
    }

    function memberName(memberUserId) {
        if (memberUserId === null || memberUserId === undefined) return "";
        for (let i = 0; i < root.members.length; ++i) {
            const member = root.members[i];
            if (member && String(member.userId || "") === String(memberUserId)) return String(member.displayName || "");
        }
        return "";
    }

    function computeMe() {
        for (let i = 0; i < root.members.length; ++i) {
            const member = root.members[i];
            if (member && root.userId.length > 0 && String(member.userId || "") === root.userId) return member;
        }
        return null;
    }

    function computeWaitingItems() {
        const result = [];
        const currentId = root.party && root.party.currentItem ? String(root.party.currentItem.publicId || "") : "";
        for (let i = 0; i < root.queue.length; ++i) {
            const item = root.queue[i];
            if (!item) continue;
            if (String(item.state || "") === "queued" && String(item.publicId || "") !== currentId) result.push(item);
        }
        return result;
    }

    function computeCurrentQueueItem() {
        if (!root.party || !root.party.currentItem) return null;
        const currentId = String(root.party.currentItem.publicId || "");
        for (let i = 0; i < root.queue.length; ++i) {
            if (root.queue[i] && String(root.queue[i].publicId || "") === currentId) return root.queue[i];
        }
        return null;
    }

    function memberStateText(member) {
        if (!member) return "";
        if (member.state === "stepped_out") return "Stepped out";
        if (member.state === "away") return "Away";
        if (member.syncHealth === "in_sync") return "In sync";
        if (member.syncHealth === "catching_up") return "Catching up";
        if (member.syncHealth === "buffering") return "Buffering";
        if (member.syncHealth === "no_stream") return "No stream";
        if (member.role === "host") return "Host";
        return "";
    }

    function load(silent) {
        if (!root.sessionId || String(root.sessionId).length === 0) {
            root.state = "error";
            root.errorMessage = "No party session was named.";
            return;
        }
        if (!root.api) {
            root.state = "error";
            root.errorMessage = "The desktop API bridge is not connected.";
            return;
        }
        root.loadGeneration += 1;
        const generation = root.loadGeneration;
        const isInitial = !silent;
        if (isInitial) root.state = "loading";
        root.errorMessage = "";
        root.api.get("/api/party/sessions/" + encodeURIComponent(root.sessionId), function(response) {
            if (generation !== root.loadGeneration) return;
            if (!response || response.ok !== true) {
                const message = root.responseError(response);
                if (isInitial || root.state !== "ready") {
                    root.state = "error";
                    root.errorMessage = message;
                } else {
                    root.requestsError = "Refresh failed: " + message;
                }
                return;
            }
            const payload = response.data && response.data.data ? response.data.data : response.data;
            if (!payload || typeof payload !== "object") {
                root.state = "error";
                root.errorMessage = "The party session answer was empty.";
                return;
            }
            root.party = payload;
            root.state = "ready";
            root.errorMessage = "";
            if (root.playback === null && root.controller && root.controller.party) root.controller.party.follow(root.sessionId);
            if (root.isHost) root.loadJoinRequests();
            else root.joinRequests = [];
        });
    }

    function refresh(silent) { root.load(silent === true); }

    function loadJoinRequests() {
        if (!root.isHost || !root.api || !root.party) {
            root.joinRequests = [];
            return;
        }
        root.requestsGeneration += 1;
        const generation = root.requestsGeneration;
        root.requestsError = "";
        root.api.get("/api/party/sessions/" + encodeURIComponent(root.sessionId) + "/requests/", function(response) {
            if (generation !== root.requestsGeneration) return;
            if (!response || response.ok !== true) {
                root.requestsError = root.responseError(response);
                return;
            }
            const payload = response.data && response.data.data ? response.data.data : response.data;
            root.joinRequests = Array.isArray(payload) ? payload : [];
        });
    }

    function guardHost(label) {
        if (root.isGuest) {
            root.actionError = "Guest accounts cannot " + label + ".";
            return false;
        }
        if (!root.isHost) {
            root.actionError = "Only the party host can " + label + ".";
            return false;
        }
        return true;
    }

    function guardControl(label) {
        if (root.hasControl) return true;
        root.actionError = "Only the party host can " + label + " unless playback control is shared.";
        return false;
    }

    function applyActionParty(response, successText) {
        if (!response || response.ok !== true) {
            root.actionError = root.responseError(response);
            return false;
        }
        const payload = response.data && response.data.data ? response.data.data : null;
        if (payload && payload.party && typeof payload.party === "object") {
            root.party = payload.party;
        }
        root.actionError = "";
        root.notice = successText;
        return true;
    }

    function refreshAfterAction() {
        root.refresh(true);
        if (root.isHost) root.loadJoinRequests();
    }

    function admitRequest(targetUserId) {
        if (!root.guardHost("admit join requests")) return;
        root.pendingAction = "admit:" + targetUserId;
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.sessionId)
            + "/requests/" + encodeURIComponent(targetUserId) + "/admit", {}, function(response) {
                root.pendingAction = "";
                if (!response || response.ok !== true) {
                    root.actionError = root.responseError(response);
                    return;
                }
                root.actionError = "";
                root.notice = "Join request admitted.";
                root.loadJoinRequests();
                root.refresh(true);
            });
    }

    function declineRequest(targetUserId) {
        if (!root.guardHost("decline join requests")) return;
        root.pendingAction = "decline:" + targetUserId;
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.sessionId)
            + "/requests/" + encodeURIComponent(targetUserId) + "/decline", {}, function(response) {
                root.pendingAction = "";
                if (!response || response.ok !== true) {
                    root.actionError = root.responseError(response);
                    return;
                }
                root.actionError = "";
                root.notice = "Join request declined.";
                root.loadJoinRequests();
                root.refresh(true);
            });
    }

    function transferHost(targetUserId) {
        if (!root.guardHost("transfer host")) return;
        if (!targetUserId || String(targetUserId) === root.userId) {
            root.actionError = "Choose another member to become host.";
            return;
        }
        for (let i = 0; i < root.members.length; ++i) {
            const member = root.members[i];
            if (member && String(member.userId || "") === String(targetUserId) && member.state === "away") {
                root.actionError = "An away member cannot become host.";
                return;
            }
        }
        root.pendingAction = "host:" + targetUserId;
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.sessionId)
            + "/members/transfer-host", { newHostUserId: targetUserId }, function(response) {
                root.pendingAction = "";
                if (root.applyActionParty(response, "Host role transferred.")) root.refreshAfterAction();
            });
    }

    function removeMember(targetUserId) {
        if (!root.guardHost("remove members")) return;
        if (!targetUserId || String(targetUserId) === root.userId) {
            root.actionError = "The host cannot remove themself; transfer the host role or leave instead.";
            return;
        }
        root.pendingAction = "remove:" + targetUserId;
        root.api.remove("/api/party/sessions/" + encodeURIComponent(root.sessionId)
            + "/members/" + encodeURIComponent(targetUserId), {}, function(response) {
                root.pendingAction = "";
                if (!response || response.ok !== true) {
                    root.actionError = root.responseError(response);
                    return;
                }
                root.actionError = "";
                root.notice = "Member removed.";
                root.refreshAfterAction();
            });
    }

    function leaveParty() {
        if (!root.party || !root.api) return;
        root.pendingAction = "leave";
        if (root.playback) {
            root.playback.leave();
            return;
        }
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.sessionId) + "/leave", {}, function(response) {
            root.pendingAction = "";
            if (!response || response.ok !== true) {
                root.actionError = root.responseError(response);
                return;
            }
            root.actionError = "";
            root.notice = "Left the party.";
            root.emitLeft();
        });
    }

    onPlaybackChanged: {
        if (root.playback !== null || root.pendingAction !== "leave") return;
        root.pendingAction = "";
        root.emitLeft();
    }

    Connections {
        target: root.playback
        // The bar shows the reason as a toast.
        function onMessage(text, kind) { if (kind === "error" && root.pendingAction === "leave") root.pendingAction = "" }
    }

    function emitLeft() { root.sessionLeft(); }

    function endParty() {
        if (!root.guardHost("end the party")) return;
        root.pendingAction = "end";
        root.api.remove("/api/party/sessions/" + encodeURIComponent(root.sessionId), {}, function(response) {
            root.pendingAction = "";
            if (!response || response.ok !== true) {
                root.actionError = root.responseError(response);
                return;
            }
            root.actionError = "";
            root.notice = "Party ended.";
            root.emitEnded();
        });
    }

    function emitEnded() { root.ended(); }

    function steer(action, enabled) {
        if (!root.party || !root.api) return;
        const hostOnly = action === "set_shared_control" || action === "set_wait_for_everyone";
        if (hostOnly) {
            if (!root.guardHost("change " + (action === "set_shared_control" ? "shared control" : "wait for everyone"))) return;
        } else if (!root.guardControl("steer playback")) {
            return;
        }
        const body = { requestId: DesktopUuid.create(), action: action };
        if (enabled !== undefined && enabled !== null) body.enabled = enabled === true;
        root.pendingAction = action;
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.sessionId) + "/commands", body, function(response) {
            root.pendingAction = "";
            if (root.applyActionParty(response, "Party updated.")) root.refreshAfterAction();
        });
    }

    function setSharedControl(enabled) { root.steer("set_shared_control", enabled); }
    function setWaitForEveryone(enabled) { root.steer("set_wait_for_everyone", enabled); }
    function skipItem() { root.steer("skip"); }
    function startItem() { root.steer("start"); }
    function cancelCountdown() { root.steer("cancel_countdown"); }

    function stepOut() {
        if (!root.party || !root.api) return;
        if (root.steppedOut) {
            root.actionError = "You have already stepped out.";
            return;
        }
        if (root.playsHere) {
            root.playback.stepOut();
            root.notice = "Stepped out of the party.";
            return;
        }
        root.pendingAction = "step-out";
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.sessionId) + "/step-out",
                      { requestId: DesktopUuid.create() }, function(response) {
            root.pendingAction = "";
            if (root.applyActionParty(response, "Stepped out of the party.")) root.refreshAfterAction();
        });
    }

    function returnToParty() {
        if (!root.party || !root.api) return;
        if (!root.steppedOut) {
            root.actionError = "You are not stepped out of the party.";
            return;
        }
        if (root.playsHere) {
            root.playback.backToParty();
            root.notice = "Following the party again.";
            return;
        }
        root.pendingAction = "return";
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.sessionId) + "/return",
                      { requestId: DesktopUuid.create() }, function(response) {
            root.pendingAction = "";
            if (root.applyActionParty(response, "Following the party again.")) root.refreshAfterAction();
        });
    }

    function moveQueueItem(itemId, index) {
        if (!root.guardHost("reorder the queue")) return;
        if (index < 0 || index > Math.max(0, root.waitingItems.length - 1)) {
            root.actionError = "The queue position is out of range.";
            return;
        }
        root.pendingAction = "move:" + itemId;
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.sessionId)
            + "/queue/" + encodeURIComponent(itemId) + "/move",
            { requestId: DesktopUuid.create(), index: index }, function(response) {
                root.pendingAction = "";
                if (root.applyActionParty(response, "Queue reordered.")) root.refreshAfterAction();
            });
    }

    function moveWaitingItem(itemId, delta) {
        let index = -1;
        for (let i = 0; i < root.waitingItems.length; ++i) {
            if (root.waitingItems[i] && String(root.waitingItems[i].publicId || "") === String(itemId)) {
                index = i;
                break;
            }
        }
        if (index < 0) return;
        const next = Math.max(0, Math.min(root.waitingItems.length - 1, index + delta));
        if (next === index) return;
        root.moveQueueItem(itemId, next);
    }

    function removeQueueItem(itemId) {
        if (!root.guardHost("remove queue items")) return;
        root.pendingAction = "remove-queue:" + itemId;
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.sessionId)
            + "/queue/" + encodeURIComponent(itemId) + "/remove",
            { requestId: DesktopUuid.create() }, function(response) {
                root.pendingAction = "";
                if (root.applyActionParty(response, "Removed from the queue.")) root.refreshAfterAction();
            });
    }

    function requestRecap() {
        if (!root.party) return;
        root.recapRequested(root.party.publicId || root.sessionId,
                            root.party.endedByAdministrator === true);
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    Timer {
        id: pollTimer
        interval: root.pollInterval
        repeat: true
        running: root.autoRefresh && root.visible && root.sessionId.length > 0 && root.state === "ready"
        onTriggered: root.refresh(true)
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        id: scroll
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            RowLayout {
                width: parent.width
                spacing: 10

                Column {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    spacing: 3

                    DesktopText {
                        id: titleText
                        width: parent.width
                        text: root.party
                            ? (root.party.kind === "jam" ? "Jam" : "Watch party")
                            : "Party"
                        typeRole: DesktopTheme.text.title
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.party !== null
                        text: {
                            if (!root.party) return "";
                            const parts = [];
                            if (root.hostName.length > 0) parts.push("Hosted by " + root.hostName);
                            if (root.party.roomId) parts.push("Room: " + String(root.party.roomName || root.party.roomId));
                            parts.push("Revision " + String(root.party.revision !== undefined ? root.party.revision : 0));
                            return parts.join(" · ");
                        }
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }

                DesktopButton {
                    id: refreshButton
                    objectName: "partySessionRefresh"
                    Layout.alignment: Qt.AlignTop
                    text: "Refresh"
                    iconName: "refresh"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.refresh(false)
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
                title: "Could not read the party"
                message: root.errorMessage
                onRetryRequested: root.refresh(false)
            }

            Rectangle {
                objectName: "partySessionActionError"
                width: parent.width
                height: actionErrorLabel.implicitHeight + 18
                visible: root.actionError.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.destructive

                DesktopText {
                    id: actionErrorLabel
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
                objectName: "partySessionNotice"
                width: parent.width
                height: noticeLabel.implicitHeight + 18
                visible: root.notice.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.border

                DesktopText {
                    id: noticeLabel
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.notice
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.foreground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            Column {
                width: parent.width
                spacing: 14
                visible: root.state === "ready" && root.party !== null

                DesktopCard {
                    width: parent.width
                    title: "Now playing"

                    Column {
                        width: parent.width
                        spacing: 6

                        DesktopText {
                            width: parent.width
                            text: {
                                if (!root.party) return "";
                                const item = root.currentQueueItem;
                                if (item) return String(item.title || "Current item");
                                if (root.party.currentItem) return String(root.party.currentItem.publicId || "Current item");
                                return "Nothing is queued yet.";
                            }
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopText {
                            width: parent.width
                            text: root.party
                                ? String(root.party.playbackState || "stopped")
                                    + (root.party.stateDeadlineKind ? " · " + String(root.party.stateDeadlineKind) : "")
                                : ""
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopText {
                            objectName: "partyPlaysWhere"
                            width: parent.width
                            visible: playHereButton.visible
                            text: root.playback !== null && root.playback.mode === "elsewhere"
                                ? "The party is playing on another of your devices."
                                : "The party is not playing on any of your devices."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        Flow {
                            width: parent.width
                            spacing: 8

                            DesktopButton {
                                id: playHereButton
                                objectName: "partyPlayHereButton"
                                text: "Play here"
                                size: "sm"
                                variant: "primary"
                                visible: root.playback !== null
                                    && (root.playback.mode === "standby" || root.playback.mode === "elsewhere")
                                enabled: root.playback !== null && root.playback.connected === true
                                onClicked: root.playback.playHere()
                            }

                            DesktopButton {
                                id: skipButton
                                objectName: "partySkipButton"
                                text: "Skip"
                                size: "sm"
                                variant: "secondary"
                                visible: root.currentQueueItem !== null
                                enabled: root.hasControl && root.pendingAction.length === 0
                                onClicked: root.skipItem()
                            }

                            DesktopButton {
                                objectName: "partyStartButton"
                                text: "Start"
                                size: "sm"
                                variant: "primary"
                                visible: root.party !== null && root.party.playbackState === "stopped"
                                    && root.party.currentItem !== null && root.party.currentItem.state === "queued"
                                enabled: root.hasControl && root.pendingAction.length === 0
                                onClicked: root.startItem()
                            }

                            DesktopButton {
                                objectName: "partyCancelCountdownButton"
                                text: "Cancel countdown"
                                size: "sm"
                                variant: "ghost"
                                visible: root.party !== null && root.party.stateDeadlineKind === "countdown"
                                enabled: root.hasControl && root.pendingAction.length === 0
                                onClicked: root.cancelCountdown()
                            }
                        }
                    }
                }

                DesktopCard {
                    width: parent.width
                    title: "Members"

                    Column {
                        width: parent.width
                        spacing: 8

                        Repeater {
                            id: membersRepeater
                            model: root.members

                            delegate: Rectangle {
                                readonly property var memberData: modelData
                                readonly property string memberUserId: memberData && memberData.userId ? String(memberData.userId) : ""
                                readonly property bool self: root.userId.length > 0 && memberUserId === root.userId
                                width: parent.width
                                height: memberRow.implicitHeight + 16
                                radius: DesktopTheme.radius.md
                                color: DesktopTheme.color.secondary

                                RowLayout {
                                    id: memberRow
                                    x: 10
                                    y: 8
                                    width: parent.width - 20
                                    spacing: 8

                                    Column {
                                        Layout.fillWidth: true
                                        Layout.minimumWidth: 0
                                        Layout.alignment: Qt.AlignVCenter
                                        spacing: 2

                                        RowLayout {
                                            width: parent.width
                                            spacing: 6

                                            DesktopText {
                                                Layout.fillWidth: true
                                                Layout.minimumWidth: 0
                                                Layout.alignment: Qt.AlignVCenter
                                                text: memberData ? String(memberData.displayName || "Member") : "Member"
                                                typeRole: DesktopTheme.text.bodySm
                                                fontWeight: 500
                                                color: DesktopTheme.color.foreground
                                                elide: Text.ElideRight
                                            }

                                            DesktopBadge {
                                                Layout.alignment: Qt.AlignVCenter
                                                visible: memberData && memberData.role === "host"
                                                text: "Host"
                                                variant: "secondary"
                                            }

                                            DesktopBadge {
                                                Layout.alignment: Qt.AlignVCenter
                                                visible: self
                                                text: "You"
                                                variant: "outline"
                                            }
                                        }

                                        DesktopText {
                                            width: parent.width
                                            text: root.memberStateText(memberData)
                                            visible: text.length > 0
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }
                                    }

                                    Row {
                                        Layout.alignment: Qt.AlignVCenter
                                        spacing: 6

                                        DesktopButton {
                                            visible: self && root.steppedOut
                                            text: "Return to party"
                                            size: "sm"
                                            variant: "primary"
                                            enabled: root.pendingAction.length === 0
                                            onClicked: root.returnToParty()
                                        }

                                        DesktopButton {
                                            visible: root.isHost && !self && memberData !== null
                                            text: "Make host"
                                            size: "sm"
                                            variant: "ghost"
                                            enabled: memberData !== null && memberData.state !== "away"
                                                && root.pendingAction.length === 0
                                            onClicked: root.transferHost(memberUserId)
                                        }

                                        DesktopButton {
                                            visible: root.isHost && !self && memberData !== null
                                            text: "Remove"
                                            size: "sm"
                                            variant: "destructive"
                                            enabled: root.pendingAction.length === 0
                                            onClicked: root.removeMember(memberUserId)
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                DesktopCard {
                    width: parent.width
                    title: "Join requests"
                    visible: root.isHost

                    Column {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            width: parent.width
                            visible: root.requestsError.length > 0
                            text: root.requestsError
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopText {
                            width: parent.width
                            visible: root.joinRequests.length === 0 && root.requestsError.length === 0
                            text: "No pending requests."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                        }

                        Repeater {
                            id: requestsRepeater
                            model: root.joinRequests

                            delegate: RowLayout {
                                readonly property var requestData: modelData
                                readonly property string requestUserId: requestData && requestData.userId ? String(requestData.userId) : ""
                                width: parent.width
                                spacing: 8

                                DesktopText {
                                    Layout.fillWidth: true
                                    Layout.minimumWidth: 0
                                    Layout.alignment: Qt.AlignVCenter
                                    text: requestData ? String(requestData.displayName || requestUserId) : ""
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopButton {
                                    objectName: "partyAdmit-" + requestUserId
                                    Layout.alignment: Qt.AlignVCenter
                                    text: "Admit"
                                    size: "sm"
                                    variant: "primary"
                                    enabled: root.pendingAction.length === 0
                                    onClicked: root.admitRequest(requestUserId)
                                }

                                DesktopButton {
                                    objectName: "partyDecline-" + requestUserId
                                    Layout.alignment: Qt.AlignVCenter
                                    text: "Decline"
                                    size: "sm"
                                    variant: "ghost"
                                    enabled: root.pendingAction.length === 0
                                    onClicked: root.declineRequest(requestUserId)
                                }
                            }
                        }
                    }
                }

                DesktopCard {
                    width: parent.width
                    title: "Queue"

                    Column {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            width: parent.width
                            visible: root.currentQueueItem !== null
                            text: root.currentQueueItem
                                ? "Now: " + String(root.currentQueueItem.title || "")
                                : ""
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopText {
                            width: parent.width
                            visible: root.waitingItems.length === 0
                            text: "The queue has no waiting items."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                        }

                        Repeater {
                            id: queueRepeater
                            model: root.waitingItems

                            delegate: Rectangle {
                                readonly property var itemData: modelData
                                readonly property string itemId: itemData && itemData.publicId ? String(itemData.publicId) : ""
                                width: parent.width
                                height: queueRow.implicitHeight + 14
                                radius: DesktopTheme.radius.md
                                color: DesktopTheme.color.secondary

                                RowLayout {
                                    id: queueRow
                                    x: 10
                                    y: 7
                                    width: parent.width - 20
                                    spacing: 6

                                    Column {
                                        Layout.fillWidth: true
                                        Layout.minimumWidth: 0
                                        Layout.alignment: Qt.AlignVCenter
                                        spacing: 2

                                        DesktopText {
                                            width: parent.width
                                            text: itemData ? String(itemData.title || "Item") : "Item"
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }

                                        DesktopText {
                                            width: parent.width
                                            visible: itemData && itemData.subtitle && String(itemData.subtitle).length > 0
                                            text: itemData && itemData.subtitle ? String(itemData.subtitle) : ""
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }

                                        DesktopText {
                                            width: parent.width
                                            visible: itemData && itemData.mediaId === null
                                            text: "Unavailable"
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.destructive
                                        }
                                    }

                                    Row {
                                        Layout.alignment: Qt.AlignVCenter
                                        spacing: 4
                                        visible: root.isHost

                                        DesktopButton {
                                            text: "Up"
                                            size: "sm"
                                            variant: "ghost"
                                            enabled: root.pendingAction.length === 0
                                            onClicked: root.moveWaitingItem(itemId, -1)
                                        }

                                        DesktopButton {
                                            text: "Down"
                                            size: "sm"
                                            variant: "ghost"
                                            enabled: root.pendingAction.length === 0
                                            onClicked: root.moveWaitingItem(itemId, 1)
                                        }

                                        DesktopButton {
                                            text: "Remove"
                                            size: "sm"
                                            variant: "destructive"
                                            enabled: root.pendingAction.length === 0
                                            onClicked: root.removeQueueItem(itemId)
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                DesktopCard {
                    width: parent.width
                    title: "Host controls"
                    visible: root.isHost

                    Column {
                        width: parent.width
                        spacing: 10

                        Flow {
                            width: parent.width
                            spacing: 12

                            DesktopSwitch {
                                id: sharedControlSwitch
                                objectName: "partySharedControlSwitch"
                                text: "Shared control"
                                checked: root.party !== null && root.party.controlShared === true
                                enabled: root.pendingAction.length === 0
                                onToggled: function(checked) { root.setSharedControl(checked); }
                            }

                            DesktopSwitch {
                                id: waitEveryoneSwitch
                                objectName: "partyWaitEveryoneSwitch"
                                text: "Wait for everyone"
                                checked: root.party !== null && root.party.waitForEveryone === true
                                enabled: root.pendingAction.length === 0
                                onToggled: function(checked) { root.setWaitForEveryone(checked); }
                            }
                        }

                        DesktopButton {
                            id: endPartyButton
                            objectName: "partyEndButton"
                            text: "End party"
                            size: "sm"
                            variant: "destructive"
                            enabled: root.pendingAction.length === 0
                            onClicked: root.endParty()
                        }
                    }
                }

                DesktopText {
                    width: parent.width
                    visible: !root.isHost && root.party !== null && root.party.controlShared === true
                    text: "Playback control is shared; every member can steer or step out."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Flow {
                    width: parent.width
                    spacing: 8

                    DesktopButton {
                        id: stepOutButton
                        objectName: "partyStepOutButton"
                        text: "Step out"
                        size: "sm"
                        variant: "secondary"
                        visible: !root.steppedOut
                        enabled: root.pendingAction.length === 0
                        onClicked: root.stepOut()
                    }

                    DesktopButton {
                        id: returnButton
                        objectName: "partyReturnButton"
                        text: "Return to party"
                        size: "sm"
                        variant: "primary"
                        visible: root.steppedOut
                        enabled: root.pendingAction.length === 0
                        onClicked: root.returnToParty()
                    }

                    DesktopButton {
                        id: leaveButton
                        objectName: "partyLeaveButton"
                        text: "Leave party"
                        size: "sm"
                        variant: "ghost"
                        enabled: root.pendingAction.length === 0
                        onClicked: root.leaveParty()
                    }
                }
            }

            Item { width: 1; height: 16 }
        }
    }

    onSessionIdChanged: {
        root.party = null;
        root.state = "idle";
        root.actionError = "";
        root.notice = "";
        if (root.sessionId.length > 0) root.refresh(false);
    }

    Component.onCompleted: {
        if (root.sessionId.length > 0) root.refresh(false);
    }
}
