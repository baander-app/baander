import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A party session's stage, members, join requests, queue and host/playback controls. Whether this
 * device plays the party, and stepping out, coming back and leaving here, go through the party
 * playback of `controller.party`, which holds the players.
 */
FocusScope {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: null
    property string sessionId: ""
    /** Plays the party shown here on this device; null while the account follows another party or none. */
    readonly property var playback: root.controller && root.controller.party && root.sessionId.length > 0
        && root.controller.party.sessionId === root.sessionId ? root.controller.party : null
    readonly property bool playsHere: root.playback !== null && root.playback.playsHere === true
    readonly property bool steppedOut: root.playsHere ? root.playback.mode === "stepped-out"
        : root.party !== null && root.party.steppedOut

    /** The party as `party.session` describes it to this account, or null. */
    readonly property var party: sessionRead.value !== null && sessionRead.value.publicId === root.sessionId ? sessionRead.value : null
    readonly property string state: root.sessionId.length === 0 ? "idle"
        : root.party !== null ? "ready" : sessionRead.errorMessage.length > 0 ? "error" : "loading"
    readonly property alias errorMessage: sessionRead.errorMessage
    property string actionError: ""
    property string notice: ""
    property string pendingAction: ""
    /** The party that the playback was told to follow. */
    property string followedId: ""
    readonly property alias joinRequests: requestsRead.rows
    readonly property string requestsError: requestsRead.errorMessage.length > 0 ? requestsRead.errorMessage
        : sessionRead.outdated || requestsRead.outdated ? "Refresh failed: The party request failed." : ""

    readonly property bool isHost: root.party !== null && root.party.isHost
    readonly property bool hasControl: root.party !== null && root.party.hasControl
    readonly property var members: root.party !== null ? root.party.members : []
    readonly property var waitingItems: root.party !== null ? root.party.waiting : []
    readonly property var currentQueueItem: root.party !== null ? root.party.current : null
    readonly property var me: root.party !== null ? root.party.me : null
    readonly property string hostName: root.party !== null ? root.party.hostName : ""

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

    function refresh() {
        sessionRead.refresh();
        requestsRead.refresh();
    }

    /** `pending` names the control that waits for the answer. */
    function act(pending, name, parameters, done) {
        root.pendingAction = pending;
        actions.call(name, Object.assign({ publicId: root.sessionId }, parameters), function(reply) {
            root.pendingAction = "";
            root.actionError = reply.error;
            if (!reply.ok) return;
            root.notice = reply.value.message;
            if (done) done();
        });
    }

    function admitRequest(userId) { root.act("admit:" + userId, "party.admit", { userId: userId }); }
    function declineRequest(userId) { root.act("decline:" + userId, "party.decline", { userId: userId }); }
    function transferHost(userId) { root.act("host:" + userId, "party.transferHost", { userId: userId }); }
    function removeMember(userId) { root.act("remove:" + userId, "party.removeMember", { userId: userId }); }
    function endParty() { root.act("end", "party.end", {}, root.ended); }

    function setSharedControl(enabled) { root.act("set_shared_control", "party.shareControl", { enabled: enabled }); }
    function setWaitForEveryone(enabled) { root.act("set_wait_for_everyone", "party.waitForEveryone", { enabled: enabled }); }
    function skipItem() { root.act("skip", "party.skipItem"); }
    function startItem() { root.act("start", "party.startItem"); }
    function cancelCountdown() { root.act("cancel_countdown", "party.cancelCountdown"); }

    function leaveParty() {
        if (root.playback === null) {
            root.act("leave", "party.leave", {}, root.sessionLeft);
            return;
        }
        root.pendingAction = "leave";
        root.playback.leave();
    }

    onPlaybackChanged: {
        if (root.playback !== null || root.pendingAction !== "leave") return;
        root.pendingAction = "";
        root.sessionLeft();
    }

    Connections {
        target: root.playback
        // The bar shows the reason as a toast.
        function onMessage(text, kind) { if (kind === "error" && root.pendingAction === "leave") root.pendingAction = "" }
    }

    function stepOut() {
        if (!root.playsHere || root.steppedOut) {
            root.act("step-out", "party.stepOut");
            return;
        }
        root.playback.stepOut();
        root.notice = "Stepped out of the party.";
    }

    function returnToParty() {
        if (!root.playsHere || !root.steppedOut) {
            root.act("return", "party.return");
            return;
        }
        root.playback.backToParty();
        root.notice = "Following the party again.";
    }

    function moveWaitingItem(itemId, delta) {
        const index = root.waitingItems.findIndex(item => item.publicId === itemId);
        const next = index + delta;
        if (index < 0 || next < 0 || next >= root.waitingItems.length) return;
        root.act("move:" + itemId, "party.moveItem", { itemId: itemId, index: next });
    }

    function removeQueueItem(itemId) { root.act("remove-queue:" + itemId, "party.removeItem", { itemId: itemId }); }

    /** The account may have joined this party on another device, so the playback here does not know it yet. */
    function followParty() {
        if (root.party === null || root.followedId === root.sessionId) return;
        root.followedId = root.sessionId;
        if (root.playback === null && root.controller && root.controller.party) root.controller.party.follow(root.sessionId);
    }

    function requestRecap() {
        if (!root.party) return;
        root.recapRequested(root.sessionId, root.party.endedByAdministrator === true);
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    ClientRead {
        id: sessionRead
        client: root.client
        name: root.sessionId.length > 0 ? "party.session" : ""
        parameters: ({ publicId: root.sessionId })
        held: actions.busy
        onChanged: root.followParty()
    }

    ClientRead {
        id: requestsRead
        client: root.client
        name: "party.joinRequests"
        parameters: ({ publicId: root.sessionId })
        active: root.isHost
        held: actions.busy
    }

    ClientActions {
        id: actions
        client: root.client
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
                        text: root.party !== null ? root.party.kindLabel : "Party"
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
                    onClicked: root.refresh()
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
                onRetryRequested: sessionRead.retry()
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
                                visible: root.party !== null && root.party.canStart
                                enabled: root.hasControl && root.pendingAction.length === 0
                                onClicked: root.startItem()
                            }

                            DesktopButton {
                                objectName: "partyCancelCountdownButton"
                                text: "Cancel countdown"
                                size: "sm"
                                variant: "ghost"
                                visible: root.party !== null && root.party.canCancelCountdown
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
                                readonly property bool self: memberData.isSelf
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
                                            text: memberData.stateLabel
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
                                            visible: memberData.mayBeRemoved
                                            text: "Make host"
                                            size: "sm"
                                            variant: "ghost"
                                            enabled: memberData.mayBecomeHost && root.pendingAction.length === 0
                                            onClicked: root.transferHost(memberUserId)
                                        }

                                        DesktopButton {
                                            visible: memberData.mayBeRemoved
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
        root.actionError = "";
        root.notice = "";
        root.followedId = "";
    }
}
