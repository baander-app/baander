import QtQuick
import Baander.Theme
import Baander.Components

/**
 * Who's listening, over the whole screen: the members of this TV, those who watch together, and the code or the PIN that
 * comes before some of them.
 */
FocusScope {
    id: root
    objectName: "pickerScreen"
    property var members: []
    property string activeMemberId: ""
    property var sendArbitrator: null
    /** A group watches together now. */
    property bool watchingTogether: false
    /** The way out of the TV mode, for a computer where nobody has got to the settings yet. */
    property bool offersDesktopMode: false

    property string signInState: "idle"
    property string userCode: ""
    property string verificationUri: ""
    property string verificationUriComplete: ""
    property var qrMatrix: []
    property string errorMessage: ""
    property string noticeMessage: ""
    property string mismatchDisplayName: ""

    property bool watchTogetherMode: false
    /** In the order in which they were chosen. The TV shows the pages of the first. */
    property var watchTogetherSelection: []
    readonly property string watchTogetherStarterId: root.watchTogetherSelection[0] ?? ""
    property var watchTogetherPinQueue: []
    property var watchTogetherPinVerifiedMembers: []
    property bool watchTogetherPinFlow: false

    property bool signInOpen: false
    property string pendingSignInMemberId: ""
    property bool pinPromptOpen: false
    property string pendingPinMemberId: ""
    property string pinErrorMessage: ""
    property int pinLockedForSeconds: 0
    /** Why the last thing that somebody asked for has not happened. */
    property string problem: ""
    /** The change to another member waits for the server, which may be away. */
    property bool changing: false
    property bool changeTakesLong: false
    /** Who has just signed in and gets the focus. */
    property string arrivedMemberId: ""
    property int activeIndex: -1
    property var savedFocusItem: null

    readonly property int memberCount: root.members ? root.members.length : 0
    readonly property bool canGoBack: root.signInOpen || root.pinPromptOpen || root.watchTogetherMode || root.activeMemberId.length > 0
    readonly property var buttons: [watchTogetherControl, endTogetherControl, cancelWatchTogetherControl, startWatchTogetherControl,
        addMemberControl, anotherServerControl, desktopControl]

    readonly property alias headingText: headingLabel
    readonly property alias memberRepeater: memberRepeater
    readonly property alias addMemberButton: addMemberControl
    readonly property alias anotherServerButton: anotherServerControl
    readonly property alias switchToDesktopButton: desktopControl
    readonly property alias emptyText: emptyLabel
    readonly property alias problemText: problemLabel
    readonly property alias waitText: waitLabel
    readonly property alias pinEntry: pinEntry
    readonly property alias signInScreen: signInScreen
    readonly property alias watchTogetherButton: watchTogetherControl
    readonly property alias endWatchTogetherButton: endTogetherControl
    readonly property alias startWatchTogetherButton: startWatchTogetherControl
    readonly property alias cancelWatchTogetherButton: cancelWatchTogetherControl
    readonly property alias watchTogetherHintLabel: hintLabel

    signal memberChosen(var member)
    signal reapprovalRequested(string memberId)
    signal pinSubmitted(string memberId, string pin)
    signal pinForgotten(string memberId)
    signal watchTogetherStarted(var memberIds, string starterId)
    signal watchTogetherEnded()
    signal addMemberRequested()
    /** The menu of a member has only this, so its key asks at once. */
    signal signOutRequested(var member)
    signal signInCancelled()
    signal serverRequested()
    signal switchToDesktopRequested()
    signal retryRequested()
    signal backRequested()

    // The focus

    function memberItems(): var {
        return Array.from({ length: memberRepeater.count }, (_, index) => memberRepeater.itemAt(index));
    }

    function focusMember(index) {
        if (memberRepeater.count === 0) return;
        root.activeIndex = Math.max(0, Math.min(memberRepeater.count - 1, index));
        memberRepeater.itemAt(root.activeIndex)?.forceActiveFocus();
    }

    function indexOf(memberId): int {
        return (root.members || []).findIndex(member => String(member.id) === memberId);
    }

    function focusInitial() {
        if (root.signInOpen) return signInScreen.focusInitial();
        if (root.pinPromptOpen) return pinEntry.focusInitial();
        const arrived = root.indexOf(root.arrivedMemberId);
        root.arrivedMemberId = "";
        if (arrived >= 0) root.activeIndex = arrived;
        else if (root.activeIndex < 0) root.activeIndex = Math.max(0, root.indexOf(root.activeMemberId));
        if (memberRepeater.count > 0) root.focusMember(root.activeIndex);
        else addMemberControl.forceActiveFocus();
    }

    /** Opened anew: the member who listens has the focus, and nothing is left of the last visit. */
    function open() {
        root.activeIndex = -1;
        root.problem = "";
        root.changing = false;
        root.focusInitial();
    }

    /** Back from a page that lay over this one: to the button that led there, or to whoever has signed in on it. */
    function returnFocus() {
        const had = root.buttons.concat(root.memberItems()).some(item => item && item.visible && item.focus);
        if (had && root.arrivedMemberId.length === 0) root.forceActiveFocus();
        else root.focusInitial();
    }

    function saveFocus() {
        root.savedFocusItem = root.Window.activeFocusItem;
    }

    function restoreFocus() {
        const target = root.savedFocusItem;
        root.savedFocusItem = null;
        if (target && target.visible) target.forceActiveFocus();
        else root.focusInitial();
    }

    /** Some button always stands where the one was that has gone. */
    function keepFocus() {
        if (!root.activeFocus || root.signInOpen || root.pinPromptOpen) return;
        if (Arrows.focused(root.buttons.concat(root.memberItems())) === null) root.focusInitial();
    }

    function goBack() {
        if (root.signInOpen) root.cancelSignIn();
        else if (root.pinPromptOpen) root.cancelPinPrompt();
        else if (root.watchTogetherMode) root.exitWatchTogetherMode();
        else if (root.activeMemberId.length > 0) root.backRequested();
    }

    // Choosing

    function memberById(memberId) {
        return (root.members || [])[root.indexOf(memberId)] ?? null;
    }

    function noteFor(member): string {
        if (member.needsApproval === true) return "Approve again";
        if (root.watchTogetherMode && root.watchTogetherSelection.includes(String(member.id))) return "Watches";
        if (!root.watchTogetherMode && root.activeMemberId.length > 0 && String(member.id) === root.activeMemberId) return "Listening";
        return member.hasPin === true ? "PIN" : "";
    }

    function iconFor(member): string {
        const note = root.noteFor(member);
        return note === "PIN" ? "lock" : note === "Watches" ? "check" : note === "Listening" ? "headphones" : "";
    }

    /** The one who was let in here owes no PIN for what they have sent. */
    function notifyMemberPicked(memberId) {
        if (root.sendArbitrator && typeof root.sendArbitrator.noteMemberPicked === "function") root.sendArbitrator.noteMemberPicked(memberId);
    }

    function chooseMember(member) {
        if (!member || root.changing) return;
        const memberId = String(member.id || "");
        root.problem = "";
        if (member.needsApproval === true) {
            root.saveFocus();
            root.pendingSignInMemberId = memberId;
            root.signInOpen = true;
            root.reapprovalRequested(memberId);
        } else if (root.watchTogetherMode) {
            root.toggleWatchTogetherMember(member);
        } else if (member.hasPin === true) {
            root.askPin(memberId);
        } else {
            root.pick(member);
        }
    }

    function pick(member) {
        root.notifyMemberPicked(String(member.id || ""));
        root.changing = true;
        root.memberChosen(member);
    }

    /** What became of the change to another member, of a group or of a sign-out. */
    function finished(ok, message) {
        root.changing = false;
        root.problem = ok ? "" : message;
    }

    // Watching together

    function enterWatchTogetherMode() {
        root.problem = "";
        root.watchTogetherSelection = [];
        root.watchTogetherMode = true;
        root.focusMember(0);
    }

    function leaveWatchTogetherMode() {
        root.watchTogetherMode = false;
        root.watchTogetherSelection = [];
        root.watchTogetherPinQueue = [];
        root.watchTogetherPinVerifiedMembers = [];
        root.watchTogetherPinFlow = false;
    }

    function exitWatchTogetherMode() {
        if (!root.watchTogetherMode) return;
        root.leaveWatchTogetherMode();
        root.problem = "";
        watchTogetherControl.forceActiveFocus();
    }

    function toggleWatchTogetherMember(member) {
        const memberId = String(member.id || "");
        const rest = root.watchTogetherSelection.filter(id => id !== memberId);
        root.watchTogetherSelection = rest.length < root.watchTogetherSelection.length ? rest : rest.concat([memberId]);
    }

    function startWatchTogether() {
        if (!root.watchTogetherMode || root.watchTogetherSelection.length < 2) return;
        root.problem = "";
        root.watchTogetherPinVerifiedMembers = [];
        root.watchTogetherPinQueue = root.watchTogetherSelection.filter(id => root.memberById(id)?.hasPin === true);
        root.askNextWatchTogetherPin();
    }

    function askNextWatchTogetherPin() {
        const [memberId, ...others] = root.watchTogetherPinQueue;
        if (memberId === undefined) return root.finishWatchTogetherStart();
        root.watchTogetherPinQueue = others;
        root.watchTogetherPinFlow = true;
        root.askPin(memberId);
    }

    function finishWatchTogetherStart() {
        const memberIds = root.watchTogetherSelection.slice();
        const starterId = root.watchTogetherStarterId;
        for (const id of memberIds) if (!root.watchTogetherPinVerifiedMembers.includes(id)) root.notifyMemberPicked(id);
        root.leaveWatchTogetherMode();
        root.changing = true;
        root.watchTogetherStarted(memberIds, starterId);
        root.restoreFocus();
    }

    // The PIN of a member

    function askPin(memberId) {
        if (!root.pinPromptOpen) root.saveFocus();
        root.pendingPinMemberId = memberId;
        root.pinErrorMessage = "";
        root.pinLockedForSeconds = root.memberById(memberId)?.lockedForSeconds || 0;
        pinEntry.reset();
        root.pinPromptOpen = true;
        pinEntry.focusInitial();
    }

    function closePinPrompt() {
        root.pinPromptOpen = false;
        root.pendingPinMemberId = "";
        root.pinErrorMessage = "";
        root.pinLockedForSeconds = 0;
        pinEntry.reset();
    }

    function pinAccepted() {
        if (!root.pinPromptOpen) return;
        const memberId = root.pendingPinMemberId;
        if (root.watchTogetherPinFlow) {
            root.notifyMemberPicked(memberId);
            root.watchTogetherPinVerifiedMembers = root.watchTogetherPinVerifiedMembers.concat([memberId]);
            if (root.watchTogetherPinQueue.length > 0) return root.askNextWatchTogetherPin();
            root.closePinPrompt();
            return root.finishWatchTogetherStart();
        }
        const member = root.memberById(memberId);
        root.closePinPrompt();
        root.restoreFocus();
        if (member) root.pick(member);
    }

    function pinRejected(message, attemptsRemaining, lockedForSeconds) {
        root.pinErrorMessage = message || "That PIN is incorrect.";
        root.pinLockedForSeconds = Math.max(0, lockedForSeconds || 0);
        pinEntry.reset();
        pinEntry.focusInitial();
    }

    function cancelPinPrompt() {
        if (!root.pinPromptOpen) return;
        root.closePinPrompt();
        root.watchTogetherPinFlow = false;
        root.watchTogetherPinQueue = [];
        root.watchTogetherPinVerifiedMembers = [];
        root.restoreFocus();
    }

    /** The member has approved this TV anew instead of entering the PIN, or why not. */
    function pinForgottenResult(ok, message) {
        if (!root.pinPromptOpen) return;
        if (!ok) return root.pinRejected(message, 0, 0);
        const memberId = root.pendingPinMemberId;
        root.cancelPinPrompt();
        root.focusMember(root.indexOf(memberId));
    }

    // Signing in and out

    function closeSignIn() {
        if (!root.signInOpen) return;
        root.signInOpen = false;
        root.pendingSignInMemberId = "";
        root.restoreFocus();
    }

    function cancelSignIn() {
        root.closeSignIn();
        root.signInCancelled();
    }

    /** Somebody has signed in, here or on the page of a new member. */
    function welcome(memberId) {
        root.arrivedMemberId = memberId;
        if (!root.signInOpen) return;
        root.closeSignIn();
        root.focusInitial();
    }

    onChangingChanged: root.changeTakesLong = false
    onSignInOpenChanged: if (root.signInOpen) signInScreen.focusInitial()
    onMembersChanged: Qt.callLater(root.keepFocus)
    onWatchingTogetherChanged: Qt.callLater(root.keepFocus)
    onActiveMemberIdChanged: Qt.callLater(root.keepFocus)

    Timer {
        interval: 600
        running: root.changing
        onTriggered: root.changeTakesLong = true
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Column {
        anchors.centerIn: parent
        visible: !root.signInOpen && !root.pinPromptOpen
        spacing: 56

        TypeText {
            id: headingLabel
            objectName: "pickerHeading"
            anchors.horizontalCenter: parent.horizontalCenter
            text: root.watchTogetherMode ? "Who watches together?" : "Who’s listening?"
            typeRole: Theme.text.hero
            Accessible.role: Accessible.Heading
            Accessible.name: text
        }

        Flickable {
            id: row
            objectName: "pickerMembers"
            readonly property int margin: Theme.focus.ringOffset + Theme.focus.ringWidth
            anchors.horizontalCenter: parent.horizontalCenter
            visible: root.memberCount > 0
            width: Math.min(tiles.width + 2 * row.margin, root.width)
            height: tiles.height + 2 * row.margin
            contentWidth: tiles.width + 2 * (row.fits ? row.margin : Theme.safeArea.horizontal)
            // The page moves the focus and scrolls by itself.
            interactive: false
            clip: !row.fits
            readonly property bool fits: tiles.width + 2 * row.margin <= root.width - 2 * Theme.safeArea.horizontal

            function show(tile: Item) {
                const from = row.contentX;
                const left = tile.x, right = tile.x + tile.width + 2 * Theme.safeArea.horizontal;
                row.contentX = Math.max(0, Math.min(row.contentWidth - row.width, Math.max(right - row.width, Math.min(left, row.contentX))));
                glide.movedX(row.contentX - from);
            }

            Glide { id: glide; limit: root.width }

            Row {
                id: tiles
                x: row.fits ? row.margin : Theme.safeArea.horizontal
                y: row.margin
                spacing: 40
                transform: glide

                Repeater {
                    id: memberRepeater
                    model: root.members

                    delegate: PersonTile {
                        id: memberTile
                        required property int index
                        required property var modelData
                        readonly property string memberId: String(memberTile.modelData.id || "")

                        objectName: "pickerMember-" + memberTile.memberId
                        name: String(memberTile.modelData.displayName || "")
                        avatarUrl: String(memberTile.modelData.avatar || "")
                        note: root.noteFor(memberTile.modelData)
                        icon: root.iconFor(memberTile.modelData)
                        choosable: root.watchTogetherMode && memberTile.modelData.needsApproval !== true
                        chosen: root.watchTogetherMode && root.watchTogetherSelection.includes(memberTile.memberId)

                        onActivated: root.chooseMember(memberTile.modelData)
                        onMenuRequested: if (!root.watchTogetherMode) root.signOutRequested(memberTile.modelData)
                        onActiveFocusChanged: {
                            if (!activeFocus) return;
                            root.activeIndex = memberTile.index;
                            row.show(memberTile);
                        }
                    }
                }
            }
        }

        TypeText {
            id: emptyLabel
            objectName: "pickerEmpty"
            anchors.horizontalCenter: parent.horizontalCenter
            visible: root.memberCount === 0
            text: "Nobody is signed in on this TV yet."
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
        }

        TypeText {
            id: hintLabel
            objectName: "pickerWatchTogetherHint"
            readonly property string starterName: String(root.memberById(root.watchTogetherStarterId)?.displayName || "")
            anchors.horizontalCenter: parent.horizontalCenter
            width: Math.min(implicitWidth, root.width - 2 * Theme.safeArea.horizontal)
            visible: root.watchTogetherMode
            text: root.watchTogetherSelection.length < 2 ? "Choose at least two. Progress is saved for each of them."
                : "The TV shows the pages of " + hintLabel.starterName + ". Progress is saved for everybody."
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
        }

        TypeText {
            id: problemLabel
            objectName: "pickerProblem"
            anchors.horizontalCenter: parent.horizontalCenter
            width: Math.min(implicitWidth, root.width - 2 * Theme.safeArea.horizontal)
            visible: text.length > 0
            text: root.problem
            typeRole: Theme.text.body
            color: Theme.color.destructive
            wrapMode: Text.Wrap
            maximumLineCount: 3
            horizontalAlignment: Text.AlignHCenter
            Accessible.role: Accessible.AlertMessage
            Accessible.name: text
        }

        TypeText {
            id: waitLabel
            objectName: "pickerWait"
            anchors.horizontalCenter: parent.horizontalCenter
            visible: root.changeTakesLong
            text: "Your server is changing the member…"
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
        }

        Row {
            anchors.horizontalCenter: parent.horizontalCenter
            spacing: 24

            FocusButton {
                id: watchTogetherControl
                objectName: "pickerWatchTogether"
                visible: !root.watchTogetherMode && !root.watchingTogether && root.memberCount > 1
                text: "Watch together"
                onActivated: root.enterWatchTogetherMode()
            }

            FocusButton {
                id: endTogetherControl
                objectName: "pickerEndWatchTogether"
                visible: !root.watchTogetherMode && root.watchingTogether
                text: "Stop watching together"
                onActivated: root.watchTogetherEnded()
            }

            FocusButton {
                id: cancelWatchTogetherControl
                objectName: "pickerCancelWatchTogether"
                visible: root.watchTogetherMode
                text: "Cancel"
                onActivated: root.exitWatchTogetherMode()
            }

            FocusButton {
                id: startWatchTogetherControl
                objectName: "pickerStartWatchTogether"
                visible: root.watchTogetherMode
                enabled: root.watchTogetherSelection.length >= 2
                opacity: enabled ? 1 : 0.45
                text: "Start"
                variant: "primary"
                onActivated: root.startWatchTogether()
            }

            FocusButton {
                id: addMemberControl
                objectName: "pickerAddMember"
                visible: !root.watchTogetherMode
                text: "Add a member"
                variant: root.memberCount === 0 ? "primary" : "secondary"
                onActivated: root.addMemberRequested()
            }

            FocusButton {
                id: anotherServerControl
                objectName: "pickerAnotherServer"
                visible: !root.watchTogetherMode && root.memberCount === 0
                text: "Another server"
                onActivated: root.serverRequested()
            }

            FocusButton {
                id: desktopControl
                objectName: "pickerSwitchToDesktopButton"
                visible: !root.watchTogetherMode && root.offersDesktopMode && root.activeMemberId.length === 0
                text: "Switch to desktop mode"
                onActivated: root.switchToDesktopRequested()
            }
        }
    }

    PinEntryScreen {
        id: pinEntry
        objectName: "pickerPinEntry"
        anchors.fill: parent
        visible: root.pinPromptOpen
        enabled: visible
        memberName: String(root.memberById(root.pendingPinMemberId)?.displayName || "")
        errorMessage: root.pinErrorMessage
        lockedForSeconds: root.pinLockedForSeconds
        linkText: "Forgot the PIN?"
        onSubmitted: pin => root.pinSubmitted(root.pendingPinMemberId, pin)
        onLinkActivated: root.pinForgotten(root.pendingPinMemberId)
        onCancelled: root.cancelPinPrompt()
    }

    SignInScreen {
        id: signInScreen
        objectName: "pickerSignInScreen"
        anchors.fill: parent
        visible: root.signInOpen
        enabled: visible
        memberName: String(root.memberById(root.pendingSignInMemberId)?.displayName || "")
        signInState: root.signInState
        userCode: root.userCode
        verificationUri: root.verificationUri
        verificationUriComplete: root.verificationUriComplete
        qrMatrix: root.qrMatrix
        errorMessage: root.errorMessage
        noticeMessage: root.noticeMessage
        mismatchDisplayName: root.mismatchDisplayName
        onRetryRequested: root.retryRequested()
        onAddMemberRequested: root.addMemberRequested()
        onCancelled: root.cancelSignIn()
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.goBack();
            event.accepted = root.canGoBack;
            return;
        }
        const items = root.memberItems().concat(root.buttons);
        const next = Arrows.next(Arrows.focused(items), items, event.key);
        if (!next) return;
        next.forceActiveFocus();
        event.accepted = true;
    }
}
