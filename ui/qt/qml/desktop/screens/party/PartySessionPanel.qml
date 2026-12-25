import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A party for one of its members: what plays and what comes next, who is there, its link, and what the
 * host decides. Whether this device plays the party, and stepping out, coming back and leaving here, go
 * through the party playback of `controller.party`, which holds the players.
 */
FocusScope {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: null
    /** Opens the party's room and the media to add; null where the panel lies over a player. */
    property var router: null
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
        : requestsRead.refreshError

    readonly property bool isHost: root.party !== null && root.party.isHost
    readonly property bool hasControl: root.party !== null && root.party.hasControl
    readonly property var members: root.party !== null ? root.party.members : []
    readonly property var waitingItems: root.party !== null ? root.party.waiting : []
    readonly property var currentQueueItem: root.party !== null ? root.party.current : null
    readonly property var me: root.party !== null ? root.party.me : null
    readonly property string hostName: root.party !== null ? root.party.hostName : ""
    readonly property var readyCheck: root.party !== null ? root.party.readyCheck : null
    /** Until the next item starts by itself; null while nothing counts down. */
    readonly property var countdown: root.party !== null ? countdownWatch.state : null
    /** The state is the one from before the connection dropped. */
    readonly property bool reconnecting: root.playback !== null && root.playback.connected !== true
    readonly property bool mayPlayHere: root.playback !== null
        && (root.playback.mode === "standby" || root.playback.mode === "elsewhere")
    readonly property bool maySkip: root.currentQueueItem !== null && root.hasControl
    readonly property bool wide: root.width >= 900
    /** What waits for a yes: `title`, `message`, `confirm`, `danger` and the function `run`. */
    property var question: null

    readonly property alias headerTitle: titleText
    readonly property alias refreshButton: refreshButton
    readonly property alias roomLink: roomLink
    readonly property alias sharedControlSwitch: sharedControlSwitch
    readonly property alias waitEveryoneSwitch: waitEveryoneSwitch
    readonly property alias endPartyButton: endPartyButton
    readonly property alias leaveButton: leaveButton
    readonly property alias stepOutButton: stepOutButton
    readonly property alias returnButton: returnButton
    readonly property alias playHereButton: playHereButton
    readonly property alias skipButton: skipButton
    readonly property alias inviteCard: inviteCard
    readonly property alias queueList: queueList
    readonly property alias membersList: membersList
    readonly property alias requestsRepeater: requestsRepeater
    readonly property alias confirmDialog: confirmDialog
    readonly property alias errorState: errorState
    readonly property alias loadingSpinner: loadingSpinner

    signal sessionLeft()
    signal ended()
    signal recapRequested(string partyId, bool endedByAdministrator)

    function focusInitial() { refreshButton.forceActiveFocus(); }

    function refresh() {
        sessionRead.refresh();
        requestsRead.refresh();
        inviteCard.refresh();
    }

    /** `pending` names the control that waits for the answer. `answered` runs after a refusal too, `done` does not. */
    function act(pending, name, parameters, done, answered) {
        root.pendingAction = pending;
        actions.call(name, Object.assign({ publicId: root.sessionId }, parameters), function(reply) {
            root.pendingAction = "";
            root.actionError = reply.error;
            root.showSwitches();
            if (answered) answered();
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

    function ask(question) {
        root.question = question;
        confirmDialog.open();
    }

    function askMakeHost(member) {
        root.ask({
            title: "Make " + member.displayName + " the host?",
            message: member.displayName + " will steer the party, and you will no longer host it.",
            confirm: "Make host",
            danger: false,
            run: () => root.transferHost(member.userId)
        });
    }

    function askRemove(member) {
        root.ask({
            title: "Remove " + member.displayName + " from the party?",
            message: member.displayName + " cannot rejoin or ask to join this party unless you invite them by name.",
            confirm: "Remove",
            danger: true,
            run: () => root.removeMember(member.userId)
        });
    }

    function askEnd() {
        root.ask({
            title: "End the party?",
            message: "Playback stops for everyone, and every member sees what played.",
            confirm: "End party",
            danger: true,
            run: root.endParty
        });
    }

    /** A switch keeps the value it was set to, also when the party refuses it. */
    function showSwitches() {
        if (root.party === null) return;
        sharedControlSwitch.checked = root.party.controlShared === true;
        waitEveryoneSwitch.checked = root.party.waitForEveryone === true;
    }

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
        const index = queueList.shown.findIndex(item => item.publicId === itemId);
        queueList.move(index, index + delta);
    }

    function moveItem(itemId, index) {
        root.act("move:" + itemId, "party.moveItem", { itemId: itemId, index: index }, null, queueList.settle);
    }

    function addToQueue() { root.router.navigate(root.party.kind === "jam" ? "/music/albums" : "/movies"); }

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

    onPartyChanged: root.showSwitches()

    anchors.fill: parent
    focus: false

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

    ClientWatch {
        id: countdownWatch
        client: root.client
        name: root.sessionId.length > 0 ? "party.countdown" : ""
        parameters: ({ publicId: root.sessionId })
    }

    ClientActions {
        id: actions
        client: root.client
    }

    component Message: DesktopText {
        property bool failed: false
        width: parent.width
        visible: text.length > 0
        typeRole: DesktopTheme.text.bodySm
        color: failed ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    // Stays in view, because the control it answers may be far down the page.
    Column {
        id: messages
        x: 24
        y: 12
        width: Math.max(0, parent.width - 48)
        spacing: 4

        Message {
            objectName: "partySessionActionError"
            text: root.actionError
            failed: true
        }

        Message {
            objectName: "partyRefreshError"
            text: sessionRead.outdated ? sessionRead.refreshError : ""
            failed: true
        }

        Message {
            objectName: "partySessionNotice"
            text: root.actionError.length === 0 ? root.notice : ""
        }

        Message {
            objectName: "partyReconnecting"
            text: root.reconnecting ? "Reconnecting… This is the party as it was when the connection dropped." : ""
        }
    }

    DesktopScrollArea {
        id: scroll
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: messages.bottom
        anchors.bottom: parent.bottom

        Column {
            x: 24
            y: 8
            width: Math.max(0, parent.width - 48)
            spacing: 16

            RowLayout {
                width: parent.width
                spacing: 10

                Column {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    spacing: 2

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
                        text: root.hostName.length > 0 ? "Hosted by " + root.hostName : "Nobody hosts this party right now."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        elide: Text.ElideRight
                    }

                    DesktopTextLink {
                        id: roomLink
                        objectName: "partyRoomLink"
                        width: Math.min(implicitWidth, parent.width)
                        visible: root.party !== null && !!root.party.roomId && !!root.party.roomName
                        enabled: root.router !== null
                        text: visible ? "Room: " + root.party.roomName : ""
                        onClicked: root.router.navigate("/party/rooms/" + encodeURIComponent(root.party.roomId))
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

            DesktopCard {
                width: parent.width
                title: "Asking to join"
                visible: root.isHost && (root.joinRequests.length > 0 || root.requestsError.length > 0)

                Column {
                    width: parent.width
                    spacing: 8

                    Message {
                        text: root.requestsError
                        failed: true
                    }

                    ArrowGroup {}

                    Repeater {
                        id: requestsRepeater
                        model: DesktopRowModel { items: root.joinRequests; keyField: "userId" }

                        delegate: RowLayout {
                            readonly property var requestData: JSON.parse(model.json)
                            readonly property string requestUserId: String(requestData.userId || "")
                            width: parent.width
                            spacing: 8

                            DesktopText {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                text: String(requestData.displayName || requestUserId)
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }

                            DesktopButton {
                                objectName: "partyAdmit-" + requestUserId
                                text: "Admit"
                                Accessible.name: text + ": " + String(requestData.displayName || requestUserId)
                                size: "sm"
                                variant: "primary"
                                enabled: root.pendingAction.length === 0
                                onClicked: root.admitRequest(requestUserId)
                            }

                            DesktopButton {
                                objectName: "partyDecline-" + requestUserId
                                text: "Decline"
                                Accessible.name: text + ": " + String(requestData.displayName || requestUserId)
                                size: "sm"
                                variant: "ghost"
                                enabled: root.pendingAction.length === 0
                                onClicked: root.declineRequest(requestUserId)
                            }
                        }
                    }
                }
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: root.party !== null

                Column {
                    width: root.wide ? Math.floor((parent.width - 16) * 0.58) : parent.width
                    spacing: 16

                    DesktopCard {
                        objectName: "partyCountdownCard"
                        width: parent.width
                        title: "Next item"
                        visible: root.countdown !== null

                        RowLayout {
                            width: parent.width
                            spacing: 8

                            Column {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                spacing: 2

                                DesktopText {
                                    width: parent.width
                                    text: root.countdown !== null ? root.countdown.title : ""
                                    typeRole: DesktopTheme.text.body
                                    color: DesktopTheme.color.foreground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }

                                DesktopText {
                                    objectName: "partyCountdownText"
                                    width: parent.width
                                    text: root.countdown !== null ? root.countdown.text : ""
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }
                            }

                            DesktopButton {
                                objectName: "partyCancelCountdownButton"
                                text: "Cancel"
                                size: "sm"
                                variant: "outline"
                                visible: root.hasControl
                                enabled: root.pendingAction.length === 0
                                onClicked: root.cancelCountdown()
                            }
                        }
                    }

                    DesktopCard {
                        objectName: "partyReadyCard"
                        width: parent.width
                        title: "Ready check"
                        visible: root.readyCheck !== null

                        Column {
                            id: ready
                            readonly property bool starting: root.readyCheck !== null && root.readyCheck.starting
                            readonly property bool everyoneReady: root.readyCheck !== null && root.readyCheck.everyoneReady
                            width: parent.width
                            spacing: 8

                            Message {
                                objectName: "partyReadyText"
                                text: root.readyCheck !== null ? root.readyCheck.text : ""
                            }

                            Message { text: root.hasControl ? "" : "Waiting for the host to start." }

                            Flow {
                                width: parent.width
                                spacing: 8
                                visible: root.hasControl

                                DesktopButton {
                                    objectName: "partyStartButton"
                                    text: ready.starting ? "Start now" : "Start"
                                    size: "sm"
                                    variant: "primary"
                                    enabled: root.pendingAction.length === 0 && (ready.starting || ready.everyoneReady)
                                    onClicked: root.startItem()
                                }

                                DesktopButton {
                                    objectName: "partyStartAnywayButton"
                                    text: "Start anyway"
                                    size: "sm"
                                    variant: "outline"
                                    visible: !ready.starting && !ready.everyoneReady
                                    enabled: root.pendingAction.length === 0
                                    onClicked: root.startItem()
                                }
                            }
                        }
                    }

                    DesktopCard {
                        width: parent.width
                        title: "Now playing"

                        Column {
                            width: parent.width
                            spacing: 8

                            Column {
                                width: parent.width
                                spacing: 2

                                DesktopText {
                                    width: parent.width
                                    text: root.currentQueueItem !== null ? String(root.currentQueueItem.title || "") : "Nothing is playing yet."
                                    typeRole: DesktopTheme.text.body
                                    color: DesktopTheme.color.foreground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }

                                DesktopText {
                                    objectName: "partyCurrentFacts"
                                    readonly property var item: root.currentQueueItem || ({})
                                    width: parent.width
                                    visible: text.length > 0
                                    text: [item.mark, item.subtitle, item.addedByLine].filter(part => part).join(" · ")
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }
                            }

                            Message {
                                objectName: "partyPlaysWhere"
                                visible: root.mayPlayHere
                                text: root.playback !== null && root.playback.mode === "elsewhere"
                                    ? "The party is playing on another of your devices."
                                    : "The party is not playing on any of your devices."
                            }

                            Flow {
                                width: parent.width
                                spacing: 8
                                visible: root.mayPlayHere || root.maySkip

                                DesktopButton {
                                    id: playHereButton
                                    objectName: "partyPlayHereButton"
                                    text: "Play here"
                                    size: "sm"
                                    variant: "primary"
                                    visible: root.mayPlayHere
                                    enabled: root.playback !== null && root.playback.connected === true
                                    onClicked: root.playback.playHere()
                                }

                                DesktopButton {
                                    id: skipButton
                                    objectName: "partySkipButton"
                                    text: "Skip"
                                    size: "sm"
                                    variant: "outline"
                                    visible: root.maySkip
                                    enabled: root.pendingAction.length === 0
                                    onClicked: root.skipItem()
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

                            PartyQueueList {
                                id: queueList
                                width: parent.width
                                height: implicitHeight
                                visible: count > 0
                                items: root.waitingItems
                                editable: root.isHost
                                busy: root.pendingAction.length > 0
                                onMoveRequested: (itemId, index) => root.moveItem(itemId, index)
                                onRemoveRequested: itemId => root.removeQueueItem(itemId)
                            }

                            Row {
                                visible: queueList.count === 0
                                spacing: 8

                                DesktopText {
                                    anchors.verticalCenter: parent.verticalCenter
                                    text: "Nothing is queued."
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.mutedForeground
                                }

                                DesktopButton {
                                    objectName: "partyAddToQueue"
                                    text: "Add to party"
                                    size: "sm"
                                    variant: "ghost"
                                    visible: root.router !== null
                                    onClicked: root.addToQueue()
                                }
                            }
                        }
                    }
                }

                Column {
                    width: root.wide ? parent.width - 16 - Math.floor((parent.width - 16) * 0.58) : parent.width
                    spacing: 16

                    PartyInviteCard {
                        id: inviteCard
                        width: parent.width
                        client: root.client
                        partyId: root.sessionId
                        isHost: root.isHost
                    }

                    DesktopCard {
                        width: parent.width
                        title: "People"

                        PartyMembersList {
                            id: membersList
                            width: parent.width
                            members: root.members
                            busy: root.pendingAction.length > 0
                            steppedOut: root.steppedOut
                            onHostRequested: member => root.askMakeHost(member)
                            onRemoveRequested: member => root.askRemove(member)
                            onReturnRequested: root.returnToParty()
                        }
                    }

                    DesktopCard {
                        width: parent.width
                        title: "Controls"
                        visible: root.isHost

                        Column {
                            width: parent.width
                            spacing: 16

                            Column {
                                width: parent.width
                                spacing: 4

                                DesktopSwitch {
                                    id: sharedControlSwitch
                                    objectName: "partySharedControlSwitch"
                                    text: "Everyone controls playback"
                                    enabled: root.pendingAction.length === 0
                                    onToggled: function(checked) { root.setSharedControl(checked); }
                                }

                                Message { text: "While this is on, anyone’s pause, seek or skip steers the party for everyone." }
                            }

                            Column {
                                width: parent.width
                                spacing: 4

                                DesktopSwitch {
                                    id: waitEveryoneSwitch
                                    objectName: "partyWaitEveryoneSwitch"
                                    text: "Wait for everyone"
                                    enabled: root.pendingAction.length === 0
                                    onToggled: function(checked) { root.setWaitForEveryone(checked); }
                                }

                                Message { text: "Playback holds for up to 30 seconds while a member buffers." }
                            }

                            DesktopButton {
                                id: endPartyButton
                                objectName: "partyEndButton"
                                text: "End party"
                                size: "sm"
                                variant: "destructive"
                                enabled: root.pendingAction.length === 0
                                onClicked: root.askEnd()
                            }
                        }
                    }

                    Message {
                        objectName: "partySharedNote"
                        text: !root.isHost && root.party !== null && root.party.controlShared === true
                            ? "Everyone controls playback, so your pause, seek or skip steers the party for everyone." : ""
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
                            text: "Back to the party"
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
            }

            Item { width: 1; height: 16 }
        }
    }

    DesktopDialog {
        id: confirmDialog
        objectName: "partyConfirmDialog"
        parent: Overlay.overlay
        title: root.question !== null ? root.question.title : ""
        message: root.question !== null ? root.question.message : ""
        confirmText: root.question !== null ? root.question.confirm : ""
        danger: root.question !== null && root.question.danger
        onAccepted: root.question.run()
    }

    onSessionIdChanged: {
        confirmDialog.close();
        root.actionError = "";
        root.notice = "";
        root.followedId = "";
    }
}
