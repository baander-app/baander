import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    objectName: "pickerScreen"
    property var members: []
    property string activeMemberId: ""
    property string settingsMemberId: ""
    property bool showAddMember: true
    property bool showSettings: true
    property bool showWatchTogether: true
    property string keyStorageSummary: ""
    property int columns: 4
    property int activeIndex: 0

    property bool watchTogetherMode: false
    property var watchTogetherSelection: []
    property string watchTogetherStarterId: ""
    property var watchTogetherPinQueue: []
    property var watchTogetherPinVerifiedMembers: []
    property bool watchTogetherPinFlow: false
    property var sendArbitrator: null

    property string serverBaseUrl: ""
    property string signInState: "idle"
    property string userCode: ""
    property string verificationUri: ""
    property string verificationUriComplete: ""
    property var qrMatrix: []
    property string errorMessage: ""
    property string noticeMessage: ""
    property string mismatchDisplayName: ""

    property bool signInOpen: false
    property string pendingSignInMemberId: ""
    property string pendingSignInName: ""
    property bool pinPromptOpen: false
    property var pinMember: null
    property string pendingPinMemberId: ""
    property string pendingPinMemberName: ""
    property string pinErrorMessage: ""
    property int pinLockedForSeconds: 0
    property var savedFocusItem: null

    readonly property string reapprovalNotice: pendingSignInName.length > 0
        ? "Approve " + pendingSignInName + " again on a phone or in the web app." : ""
    readonly property int memberCount: members ? members.length : 0

    property alias headingText: headingLabel
    property alias memberRepeater: memberRepeater
    property alias memberGrid: memberGridContent
    property alias addMemberButton: addMemberControl
    property alias settingsButton: settingsControl
    property alias keyStorageText: keyStorageLabel
    property alias emptyText: emptyLabel
    property alias pinEntry: pinEntry
    property alias signInScreen: signInScreen
    property alias watchTogetherButton: watchTogetherControl
    property alias startWatchTogetherButton: startWatchTogetherControl
    property alias cancelWatchTogetherButton: cancelWatchTogetherControl
    property alias watchTogetherHintLabel: watchTogetherHintLabel

    signal memberChosen(var member)
    signal reapprovalRequested(string memberId)
    signal pinPromptRequested(string memberId)
    signal pinSubmitted(string memberId, string pin)
    signal pinCancelled(string memberId)
    signal memberPickConfirmed(string memberId)
    signal watchTogetherStarted(var memberIds, string starterId)
    signal watchTogetherCancelled()
    signal addMemberRequested()
    signal settingsRequested(string memberId)
    signal retryRequested()
    signal backRequested()

    function isDescendant(item, ancestor) {
        let node = item;
        while (node) {
            if (node === ancestor) return true;
            node = node.parent;
        }
        return false;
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

    function focusMember(index) {
        const count = root.memberRepeater.count;
        if (count === 0) return;
        const clamped = Math.max(0, Math.min(count - 1, index));
        root.activeIndex = clamped;
        const item = root.memberRepeater.itemAt(clamped);
        if (item) item.forceActiveFocus();
    }

    function focusAddMember() {
        if (root.addMemberButton.visible) root.addMemberButton.forceActiveFocus();
        else if (root.settingsButton.visible) root.settingsButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

    function focusSettings() {
        if (root.settingsButton.visible) root.settingsButton.forceActiveFocus();
        else if (root.addMemberButton.visible) root.addMemberButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

    function focusInitial() {
        if (root.signInOpen) {
            root.signInScreen.focusInitial();
            return;
        }
        if (root.pinPromptOpen) {
            root.pinEntry.focusInitial();
            return;
        }
        if (root.memberRepeater.count > 0) root.focusMember(root.activeIndex);
        else root.focusAddMember();
    }

    function footerControls() {
        const controls = [];
        if (root.watchTogetherMode) {
            if (cancelWatchTogetherControl.visible) controls.push(cancelWatchTogetherControl);
            if (startWatchTogetherControl.visible) controls.push(startWatchTogetherControl);
            return controls;
        }
        if (addMemberControl.visible) controls.push(addMemberControl);
        if (settingsControl.visible) controls.push(settingsControl);
        if (watchTogetherControl.visible) controls.push(watchTogetherControl);
        return controls;
    }

    function focusFooterFirst() {
        const controls = root.footerControls();
        if (controls.length > 0) controls[0].forceActiveFocus();
        else root.forceActiveFocus();
    }

    function focusFooterLast() {
        const controls = root.footerControls();
        if (controls.length > 0) controls[controls.length - 1].forceActiveFocus();
        else root.forceActiveFocus();
    }

    function memberById(memberId) {
        const list = root.members || [];
        for (let i = 0; i < list.length; ++i) {
            if (list[i] && String(list[i].id || "") === memberId) return list[i];
        }
        return null;
    }

    function isWatchTogetherSelected(memberId) {
        return root.watchTogetherSelection.indexOf(memberId) >= 0;
    }

    function enterWatchTogetherMode() {
        if (!root.showWatchTogether) return;
        root.watchTogetherSelection = [];
        root.watchTogetherStarterId = "";
        root.watchTogetherPinQueue = [];
        root.watchTogetherPinVerifiedMembers = [];
        root.watchTogetherPinFlow = false;
        root.watchTogetherMode = true;
        root.focusInitial();
    }

    function exitWatchTogetherMode() {
        if (!root.watchTogetherMode) return;
        root.watchTogetherMode = false;
        root.watchTogetherSelection = [];
        root.watchTogetherStarterId = "";
        root.watchTogetherPinQueue = [];
        root.watchTogetherPinVerifiedMembers = [];
        root.watchTogetherPinFlow = false;
        root.watchTogetherCancelled();
        if (root.watchTogetherButton.visible) root.watchTogetherButton.forceActiveFocus();
        else root.focusInitial();
    }

    function toggleWatchTogetherMember(member) {
        if (!root.watchTogetherMode || !member) return;
        const memberId = String(member.id || "");
        if (memberId.length === 0) return;
        const selection = (root.watchTogetherSelection || []).slice();
        const existing = selection.indexOf(memberId);
        if (existing >= 0) {
            selection.splice(existing, 1);
            if (root.watchTogetherStarterId === memberId) {
                root.watchTogetherStarterId = selection.length > 0 ? selection[0] : "";
            }
        } else {
            selection.push(memberId);
            if (root.watchTogetherStarterId.length === 0) root.watchTogetherStarterId = memberId;
        }
        root.watchTogetherSelection = selection;
    }

    function notifyMemberPicked(memberId) {
        if (!memberId) return;
        if (root.sendArbitrator && typeof root.sendArbitrator.noteMemberPicked === "function") {
            root.sendArbitrator.noteMemberPicked(memberId);
        }
        root.memberPickConfirmed(memberId);
    }

    function chooseMember(member) {
        if (!member) return;
        if (member.needsApproval === true) {
            root.saveFocus();
            root.pendingSignInMemberId = member.id || "";
            root.pendingSignInName = member.displayName || "";
            root.signInOpen = true;
            root.reapprovalRequested(root.pendingSignInMemberId);
            return;
        }
        if (root.watchTogetherMode) {
            root.toggleWatchTogetherMember(member);
            return;
        }
        if (member.hasPin === true) {
            root.saveFocus();
            root.pinMember = member;
            root.pendingPinMemberId = member.id || "";
            root.pendingPinMemberName = member.displayName || "";
            root.pinErrorMessage = "";
            root.pinLockedForSeconds = member.lockedForSeconds || 0;
            root.pinEntry.reset();
            root.pinEntry.errorMessage = root.pinErrorMessage;
            root.pinEntry.lockedForSeconds = root.pinLockedForSeconds;
            root.pinPromptOpen = true;
            root.pinPromptRequested(root.pendingPinMemberId);
            return;
        }
        root.notifyMemberPicked(String(member.id || ""));
        root.memberChosen(member);
    }

    function activateMemberIndex(index) {
        const member = root.members && root.members[index] ? root.members[index] : null;
        root.chooseMember(member);
    }

    function startWatchTogether() {
        if (!root.watchTogetherMode) return;
        if (root.watchTogetherSelection.length < 2) return;
        root.watchTogetherPinQueue = [];
        root.watchTogetherPinVerifiedMembers = [];
        for (let i = 0; i < root.watchTogetherSelection.length; ++i) {
            const member = root.memberById(root.watchTogetherSelection[i]);
            if (member && member.hasPin === true) root.watchTogetherPinQueue.push(root.watchTogetherSelection[i]);
        }
        root.askNextWatchTogetherPin();
    }

    function askNextWatchTogetherPin() {
        if (root.watchTogetherPinQueue.length === 0) {
            root.finishWatchTogetherStart();
            return;
        }
        const memberId = root.watchTogetherPinQueue[0];
        root.watchTogetherPinQueue = root.watchTogetherPinQueue.slice(1);
        const member = root.memberById(memberId);
        if (!member) {
            root.askNextWatchTogetherPin();
            return;
        }
        root.saveFocus();
        root.watchTogetherPinFlow = true;
        root.pinMember = member;
        root.pendingPinMemberId = memberId;
        root.pendingPinMemberName = member.displayName || "";
        root.pinErrorMessage = "";
        root.pinLockedForSeconds = member.lockedForSeconds || 0;
        root.pinEntry.reset();
        root.pinEntry.errorMessage = root.pinErrorMessage;
        root.pinEntry.lockedForSeconds = root.pinLockedForSeconds;
        root.pinPromptOpen = true;
        root.pinEntry.focusInitial();
        root.pinPromptRequested(memberId);
    }

    function finishWatchTogetherStart() {
        if (!root.watchTogetherMode) return;
        const memberIds = (root.watchTogetherSelection || []).slice();
        if (memberIds.length < 2) return;
        const starterId = root.watchTogetherStarterId.length > 0
            ? root.watchTogetherStarterId : memberIds[0];
        for (let i = 0; i < memberIds.length; ++i) {
            if (root.watchTogetherPinVerifiedMembers.indexOf(memberIds[i]) < 0) {
                root.notifyMemberPicked(memberIds[i]);
            }
        }
        root.watchTogetherMode = false;
        root.watchTogetherSelection = [];
        root.watchTogetherStarterId = "";
        root.watchTogetherPinQueue = [];
        root.watchTogetherPinVerifiedMembers = [];
        root.watchTogetherPinFlow = false;
        root.watchTogetherStarted(memberIds, starterId);
        root.restoreFocus();
    }

    function pinAccepted() {
        if (!root.pinPromptOpen) return;
        const member = root.pinMember;
        const memberId = root.pendingPinMemberId;
        root.pinPromptOpen = false;
        root.pinMember = null;
        root.pendingPinMemberId = "";
        root.pendingPinMemberName = "";
        root.pinErrorMessage = "";
        root.pinLockedForSeconds = 0;
        if (root.watchTogetherPinFlow) {
            if (memberId.length > 0) {
                const verified = (root.watchTogetherPinVerifiedMembers || []).slice();
                if (verified.indexOf(memberId) < 0) verified.push(memberId);
                root.watchTogetherPinVerifiedMembers = verified;
                root.notifyMemberPicked(memberId);
            }
            if (root.watchTogetherPinQueue.length > 0) {
                root.askNextWatchTogetherPin();
                return;
            }
            root.watchTogetherPinFlow = false;
            root.finishWatchTogetherStart();
            root.restoreFocus();
            return;
        }
        if (member) {
            root.notifyMemberPicked(memberId || String(member.id || ""));
            root.memberChosen(member);
        } else if (memberId.length > 0) root.pinCancelled(memberId);
        root.restoreFocus();
    }

    function pinRejected(message, attemptsRemaining, lockedForSeconds) {
        let text = message || "";
        if (text.length === 0) {
            text = attemptsRemaining > 0
                ? "Incorrect PIN. " + attemptsRemaining + " attempts left."
                : "Incorrect PIN.";
        }
        root.pinErrorMessage = text;
        root.pinLockedForSeconds = lockedForSeconds && lockedForSeconds > 0 ? lockedForSeconds : 0;
        root.pinEntry.enteredPin = "";
        root.pinEntry.errorMessage = root.pinErrorMessage;
        root.pinEntry.lockedForSeconds = root.pinLockedForSeconds;
        root.pinEntry.focusInitial();
    }

    function cancelPinPrompt() {
        if (!root.pinPromptOpen) return;
        const memberId = root.pendingPinMemberId;
        root.pinPromptOpen = false;
        root.pinMember = null;
        root.pendingPinMemberId = "";
        root.pendingPinMemberName = "";
        root.pinErrorMessage = "";
        root.pinLockedForSeconds = 0;
        if (root.watchTogetherPinFlow) {
            root.watchTogetherPinFlow = false;
            root.watchTogetherPinQueue = [];
            root.watchTogetherPinVerifiedMembers = [];
            if (memberId.length > 0) root.pinCancelled(memberId);
            root.restoreFocus();
            return;
        }
        root.pinCancelled(memberId);
        root.restoreFocus();
    }

    function closeSignIn() {
        if (!root.signInOpen) return;
        root.signInOpen = false;
        root.pendingSignInMemberId = "";
        root.pendingSignInName = "";
        root.restoreFocus();
    }

    function openSignIn(memberId) {
        const list = root.members || [];
        let name = "";
        for (let i = 0; i < list.length; ++i) {
            if (list[i] && list[i].id === memberId) name = list[i].displayName || "";
        }
        root.saveFocus();
        root.pendingSignInMemberId = memberId || "";
        root.pendingSignInName = name;
        root.signInOpen = true;
    }

    onSignInOpenChanged: {
        if (root.signInOpen) root.signInScreen.focusInitial();
    }

    onSignInStateChanged: {
        if (root.signInOpen) root.signInScreen.focusInitial();
    }

    onPinPromptOpenChanged: {
        if (root.pinPromptOpen) {
            root.pinEntry.enteredPin = "";
            root.pinEntry.focusInitial();
        }
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Item {
        id: mainContent
        anchors.fill: parent
        visible: !root.signInOpen && !root.pinPromptOpen

        TypeText {
            id: headingLabel
            x: Theme.safeArea.horizontal
            y: Theme.safeArea.vertical
            width: parent.width - 2 * Theme.safeArea.horizontal
            text: root.watchTogetherMode ? "Watch together" : "Who's listening"
            typeRole: Theme.text.title
            color: Theme.color.foreground
            horizontalAlignment: Text.AlignLeft
        }

        Grid {
            id: memberGridContent
            x: Theme.safeArea.horizontal
            y: headingLabel.y + headingLabel.height + Theme.space.md
            width: parent.width - 2 * Theme.safeArea.horizontal
            columns: root.columns
            spacing: Theme.space.md

            Repeater {
                id: memberRepeater
                model: root.members
                // Any change of a member replaces every card, the focused one included.
                onItemRemoved: (index, item) => { if (item.activeFocus) Qt.callLater(root.focusInitial); }

                delegate: Focusable {
                    id: memberCard
                    readonly property var memberData: modelData
                    readonly property string memberId: modelData && modelData.id ? String(modelData.id) : ""
                    readonly property string avatarSource: modelData && modelData.avatar ? String(modelData.avatar) : ""
                    readonly property bool hasImageAvatar: avatarSource.indexOf("http") === 0
                    readonly property bool showsApprovalMark: modelData && modelData.needsApproval === true
                    readonly property bool showsPinMark: modelData && modelData.hasPin === true
                    readonly property bool isActiveMember: modelData && modelData.isActive === true
                    readonly property bool isSelected: root.watchTogetherMode
                        && root.isWatchTogetherSelected(memberId)
                    readonly property bool isStarter: root.watchTogetherMode
                        && root.watchTogetherStarterId === memberId
                    objectName: "pickerMember-" + memberId
                    width: 300
                    height: 360
                    radius: Theme.radius.xl

                    property alias nameText: nameLabel
                    property alias avatar: avatarItem
                    property alias avatarImage: avatarImage
                    property alias approvalMark: approvalMarkItem
                    property alias approvalMarkText: approvalLabel
                    property alias pinMark: pinMarkItem
                    property alias pinMarkText: pinMarkLabel
                    property alias activeMark: activeMarkItem
                    property alias selectionMark: selectionMarkItem
                    property alias selectionMarkText: selectionMarkLabel

                    onActivated: root.chooseMember(memberData)
                    onActiveFocusChanged: {
                        if (activeFocus) root.activeIndex = index;
                    }

                    Rectangle {
                        anchors.fill: parent
                        radius: Theme.radius.xl
                        color: memberCard.isSelected
                            ? Theme.color.highlight
                            : (memberCard.isActiveMember && !root.watchTogetherMode
                                ? Theme.color.highlight : Theme.color.card)
                        border.color: memberCard.isSelected
                            ? Theme.color.accentText
                            : (memberCard.isActiveMember && !root.watchTogetherMode
                                ? Theme.color.accentText : Theme.color.border)
                        border.width: memberCard.isSelected || memberCard.isStarter ? 4 : 2
                    }

                    Item {
                        id: avatarItem
                        objectName: "pickerAvatar-" + memberCard.memberId
                        anchors.horizontalCenter: parent.horizontalCenter
                        anchors.top: parent.top
                        anchors.topMargin: Theme.space.md
                        width: 160
                        height: 160
                        visible: true

                        Rectangle {
                            anchors.fill: parent
                            radius: width / 2
                            color: Theme.color.secondary
                            border.color: Theme.color.border
                            border.width: 2
                        }

                        Image {
                            id: avatarImage
                            anchors.fill: parent
                            anchors.margins: 2
                            source: memberCard.hasImageAvatar ? memberCard.avatarSource : ""
                            fillMode: Image.PreserveAspectCrop
                            asynchronous: true
                            smooth: true
                            visible: memberCard.hasImageAvatar && status === Image.Ready
                        }

                        TypeText {
                            anchors.fill: parent
                            visible: !avatarImage.visible
                            text: modelData && modelData.displayName
                                ? String(modelData.displayName).charAt(0).toUpperCase() : "?"
                            typeRole: Theme.text.title
                            color: Theme.color.foreground
                            horizontalAlignment: Text.AlignHCenter
                            verticalAlignment: Text.AlignVCenter
                        }
                    }

                    TypeText {
                        id: nameLabel
                        anchors.top: avatarItem.bottom
                        anchors.topMargin: Theme.space.sm
                        anchors.left: parent.left
                        anchors.right: parent.right
                        anchors.leftMargin: Theme.space.sm
                        anchors.rightMargin: Theme.space.sm
                        text: modelData && modelData.displayName ? String(modelData.displayName) : ""
                        typeRole: Theme.text.subtitle
                        color: Theme.color.foreground
                        horizontalAlignment: Text.AlignHCenter
                        elide: Text.ElideRight
                    }

                    Rectangle {
                        id: approvalMarkItem
                        objectName: "pickerApproval-" + memberCard.memberId
                        anchors.horizontalCenter: parent.horizontalCenter
                        anchors.top: nameLabel.bottom
                        anchors.topMargin: Theme.space.xs
                        visible: memberCard.showsApprovalMark
                        width: approvalLabel.implicitWidth + 2 * Theme.space.sm
                        height: approvalLabel.implicitHeight + Theme.space.xs
                        radius: Theme.radius.md
                        color: Theme.color.warning

                        TypeText {
                            id: approvalLabel
                            anchors.fill: parent
                            text: "Approve again"
                            typeRole: Theme.text.bodySm
                            color: Theme.color.warningForeground
                            horizontalAlignment: Text.AlignHCenter
                            verticalAlignment: Text.AlignVCenter
                        }
                    }

                    Rectangle {
                        id: pinMarkItem
                        objectName: "pickerPinMark-" + memberCard.memberId
                        anchors.horizontalCenter: parent.horizontalCenter
                        anchors.top: approvalMarkItem.visible ? approvalMarkItem.bottom : nameLabel.bottom
                        anchors.topMargin: Theme.space.xs
                        visible: memberCard.showsPinMark && !memberCard.showsApprovalMark
                        width: pinMarkLabel.implicitWidth + 2 * Theme.space.sm
                        height: pinMarkLabel.implicitHeight + Theme.space.xs
                        radius: Theme.radius.md
                        color: Theme.color.secondary

                        TypeText {
                            id: pinMarkLabel
                            anchors.fill: parent
                            text: "PIN"
                            typeRole: Theme.text.bodySm
                            color: Theme.color.mutedForeground
                            horizontalAlignment: Text.AlignHCenter
                            verticalAlignment: Text.AlignVCenter
                        }
                    }

                    Rectangle {
                        id: activeMarkItem
                        anchors.left: parent.left
                        anchors.right: parent.right
                        anchors.bottom: parent.bottom
                        anchors.margins: Theme.space.sm
                        height: Theme.space.xl
                        radius: Theme.radius.md
                        visible: memberCard.isActiveMember && !root.watchTogetherMode
                        color: Theme.color.accentText

                        TypeText {
                            anchors.fill: parent
                            text: "Listening"
                            typeRole: Theme.text.bodySm
                            color: Theme.color.background
                            horizontalAlignment: Text.AlignHCenter
                            verticalAlignment: Text.AlignVCenter
                        }
                    }

                    Rectangle {
                        id: selectionMarkItem
                        objectName: "pickerSelection-" + memberCard.memberId
                        anchors.left: parent.left
                        anchors.right: parent.right
                        anchors.bottom: parent.bottom
                        anchors.margins: Theme.space.sm
                        height: Theme.space.xl
                        radius: Theme.radius.md
                        visible: memberCard.isSelected
                        color: memberCard.isStarter ? Theme.color.accentText : Theme.color.secondary

                        TypeText {
                            id: selectionMarkLabel
                            anchors.fill: parent
                            text: memberCard.isStarter ? "Starter" : "Selected"
                            typeRole: Theme.text.bodySm
                            color: memberCard.isStarter ? Theme.color.background : Theme.color.secondaryForeground
                            horizontalAlignment: Text.AlignHCenter
                            verticalAlignment: Text.AlignVCenter
                        }
                    }
                }
            }
        }

        TypeText {
            id: emptyLabel
            x: Theme.safeArea.horizontal
            y: headingLabel.y + headingLabel.height + Theme.space.md
            width: parent.width - 2 * Theme.safeArea.horizontal
            visible: root.memberCount === 0
            text: "No members yet. Add a member to sign in on this box."
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
            horizontalAlignment: Text.AlignLeft
            wrapMode: Text.WordWrap
        }

        TypeText {
            id: watchTogetherHintLabel
            objectName: "pickerWatchTogetherHint"
            x: Theme.safeArea.horizontal
            y: footerRow.y - implicitHeight - Theme.space.sm
            width: parent.width - 2 * Theme.safeArea.horizontal
            visible: root.watchTogetherMode
            text: {
                if (!root.watchTogetherMode) return "";
                if (root.watchTogetherSelection.length < 2) {
                    return "Select at least two members to watch together";
                }
                const starter = root.memberById(root.watchTogetherStarterId);
                const starterName = starter && starter.displayName
                    ? starter.displayName : root.watchTogetherStarterId;
                return "Starter: " + starterName + " · " + root.watchTogetherSelection.length + " selected";
            }
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            horizontalAlignment: Text.AlignLeft
            elide: Text.ElideRight
        }

        Row {
            id: footerRow
            x: Theme.safeArea.horizontal
            y: parent.height - Theme.safeArea.vertical - height
            width: parent.width - 2 * Theme.safeArea.horizontal
            spacing: Theme.space.sm

            FocusButton {
                id: addMemberControl
                objectName: "pickerAddMember"
                visible: root.showAddMember && !root.watchTogetherMode
                text: "Add member"
                variant: "primary"
                onActivated: root.addMemberRequested()
            }

            FocusButton {
                id: settingsControl
                objectName: "pickerSettings"
                visible: root.showSettings && !root.watchTogetherMode
                text: "Member settings"
                variant: "secondary"
                onActivated: {
                    const id = root.settingsMemberId.length > 0 ? root.settingsMemberId : root.activeMemberId;
                    root.settingsRequested(id);
                }
            }

            FocusButton {
                id: watchTogetherControl
                objectName: "pickerWatchTogether"
                visible: root.showWatchTogether && !root.watchTogetherMode
                text: "Watch together"
                variant: "secondary"
                onActivated: root.enterWatchTogetherMode()
            }

            FocusButton {
                id: cancelWatchTogetherControl
                objectName: "pickerCancelWatchTogether"
                visible: root.watchTogetherMode
                text: "Cancel"
                variant: "ghost"
                onActivated: root.exitWatchTogetherMode()
            }

            FocusButton {
                id: startWatchTogetherControl
                objectName: "pickerStartWatchTogether"
                visible: root.watchTogetherMode
                enabled: root.watchTogetherSelection.length >= 2
                text: "Start"
                variant: "primary"
                onActivated: root.startWatchTogether()
            }

            TypeText {
                id: keyStorageLabel
                objectName: "pickerKeyStorage"
                visible: text.length > 0 && !root.watchTogetherMode
                anchors.verticalCenter: parent.verticalCenter
                width: Math.max(0, footerRow.width - addMemberButton.width - settingsButton.width
                                - watchTogetherButton.width - 3 * Theme.space.sm)
                text: root.keyStorageSummary.length > 0 ? "Key storage: " + root.keyStorageSummary : ""
                typeRole: Theme.text.bodySm
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignRight
                elide: Text.ElideRight
            }
        }
    }

    PinEntryScreen {
        id: pinEntry
        objectName: "pickerPinEntry"
        visible: root.pinPromptOpen
        enabled: root.pinPromptOpen
        x: 0
        y: 0
        width: root.width
        height: root.height
        title: root.pendingPinMemberName.length > 0
            ? "Enter " + root.pendingPinMemberName + "'s PIN" : "Enter PIN"
        memberName: root.pendingPinMemberName
        errorMessage: root.pinErrorMessage
        lockedForSeconds: root.pinLockedForSeconds
        onSubmitted: function(pin) {
            root.pinSubmitted(root.pendingPinMemberId, pin);
        }
        onCancelled: root.cancelPinPrompt()
    }

    SignInScreen {
        id: signInScreen
        objectName: "pickerSignInScreen"
        visible: root.signInOpen
        enabled: root.signInOpen
        x: 0
        y: 0
        width: root.width
        height: root.height
        serverBaseUrl: root.serverBaseUrl
        signInState: root.signInState
        userCode: root.userCode
        verificationUri: root.verificationUri
        verificationUriComplete: root.verificationUriComplete
        qrMatrix: root.qrMatrix
        errorMessage: root.errorMessage
        noticeMessage: root.noticeMessage.length > 0 ? root.noticeMessage : root.reapprovalNotice
        mismatchDisplayName: root.mismatchDisplayName
        onRetryRequested: root.retryRequested()
        onAddMemberRequested: root.addMemberRequested()
    }

    Keys.onPressed: function(event) {
        if (root.signInOpen) {
            if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
                root.closeSignIn();
                event.accepted = true;
            }
            return;
        }
        if (root.pinPromptOpen) return;
        const key = event.key;
        const active = root.Window.activeFocusItem;
        const inGrid = isDescendant(active, memberGridContent);
        const footer = root.footerControls();
        let footerIndex = -1;
        for (let i = 0; i < footer.length; ++i) {
            if (isDescendant(active, footer[i])) footerIndex = i;
        }
        const inFooter = footerIndex >= 0;
        if (key === Qt.Key_Escape || key === Qt.Key_Back) {
            if (root.watchTogetherMode) root.exitWatchTogetherMode();
            else root.backRequested();
            event.accepted = true;
            return;
        }
        if (inGrid && root.memberRepeater.count > 0) {
            const count = root.memberRepeater.count;
            const cols = root.columns;
            let next = root.activeIndex;
            if (key === Qt.Key_Left) next = Math.max(0, root.activeIndex - 1);
            else if (key === Qt.Key_Right) next = Math.min(count - 1, root.activeIndex + 1);
            else if (key === Qt.Key_Up) next = Math.max(0, root.activeIndex - cols);
            else if (key === Qt.Key_Down) {
                if (root.activeIndex + cols < count) next = root.activeIndex + cols;
                else if (footer.length > 0) {
                    root.focusFooterFirst();
                    event.accepted = true;
                    return;
                }
            }
            if (key === Qt.Key_Left || key === Qt.Key_Right || key === Qt.Key_Up || key === Qt.Key_Down) {
                if (next !== root.activeIndex) root.focusMember(next);
                event.accepted = true;
            }
        } else if (inFooter) {
            if (key === Qt.Key_Up) {
                if (root.memberRepeater.count > 0) root.focusMember(root.memberRepeater.count - 1);
                else root.forceActiveFocus();
                event.accepted = true;
            } else if (key === Qt.Key_Left || key === Qt.Key_Right) {
                if (footer.length > 0) {
                    let nextIndex = footerIndex + (key === Qt.Key_Right ? 1 : -1);
                    if (nextIndex < 0) nextIndex = footer.length - 1;
                    if (nextIndex >= footer.length) nextIndex = 0;
                    footer[nextIndex].forceActiveFocus();
                }
                event.accepted = true;
            } else if (key === Qt.Key_Down) {
                root.focusFooterLast();
                event.accepted = true;
            }
        }
    }
}
