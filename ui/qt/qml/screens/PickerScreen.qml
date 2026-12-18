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
    property string keyStorageSummary: ""
    property int columns: 4
    property int activeIndex: 0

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

    signal memberChosen(var member)
    signal reapprovalRequested(string memberId)
    signal pinPromptRequested(string memberId)
    signal pinSubmitted(string memberId, string pin)
    signal pinCancelled(string memberId)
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
        root.memberChosen(member);
    }

    function activateMemberIndex(index) {
        const member = root.members && root.members[index] ? root.members[index] : null;
        root.chooseMember(member);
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
        if (member) root.memberChosen(member);
        else if (memberId.length > 0) root.pinCancelled(memberId);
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
            text: "Who's listening"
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

                delegate: Focusable {
                    id: memberCard
                    readonly property var memberData: modelData
                    readonly property string memberId: modelData && modelData.id ? String(modelData.id) : ""
                    readonly property string avatarSource: modelData && modelData.avatar ? String(modelData.avatar) : ""
                    readonly property bool hasImageAvatar: avatarSource.indexOf("http") === 0
                    readonly property bool showsApprovalMark: modelData && modelData.needsApproval === true
                    readonly property bool showsPinMark: modelData && modelData.hasPin === true
                    readonly property bool isActiveMember: modelData && modelData.isActive === true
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

                    onActivated: root.chooseMember(memberData)
                    onActiveFocusChanged: {
                        if (activeFocus) root.activeIndex = index;
                    }

                    Rectangle {
                        anchors.fill: parent
                        radius: Theme.radius.xl
                        color: memberCard.isActiveMember ? Theme.color.highlight : Theme.color.card
                        border.color: memberCard.isActiveMember ? Theme.color.accentText : Theme.color.border
                        border.width: 2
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
                            elide: Text.ElideNone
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
                            elide: Text.ElideNone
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
                        visible: memberCard.isActiveMember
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

        Row {
            id: footerRow
            x: Theme.safeArea.horizontal
            y: parent.height - Theme.safeArea.vertical - height
            width: parent.width - 2 * Theme.safeArea.horizontal
            spacing: Theme.space.sm

            FocusButton {
                id: addMemberControl
                objectName: "pickerAddMember"
                visible: root.showAddMember
                text: "Add member"
                variant: "primary"
                onActivated: root.addMemberRequested()
            }

            FocusButton {
                id: settingsControl
                objectName: "pickerSettings"
                visible: root.showSettings
                text: "Member settings"
                variant: "secondary"
                onActivated: {
                    const id = root.settingsMemberId.length > 0 ? root.settingsMemberId : root.activeMemberId;
                    root.settingsRequested(id);
                }
            }

            TypeText {
                id: keyStorageLabel
                objectName: "pickerKeyStorage"
                visible: text.length > 0
                anchors.verticalCenter: parent.verticalCenter
                width: Math.max(0, footerRow.width - addMemberButton.width - settingsButton.width - 2 * Theme.space.sm)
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
        if (root.signInOpen || root.pinPromptOpen) return;
        const key = event.key;
        const active = root.Window.activeFocusItem;
        const inGrid = isDescendant(active, memberGridContent);
        const inFooter = isDescendant(active, addMemberControl) || isDescendant(active, settingsControl);
        if (key === Qt.Key_Escape || key === Qt.Key_Back) {
            root.backRequested();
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
                else if (root.showAddMember) root.focusAddMember();
                else if (root.showSettings) root.focusSettings();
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
                if (addMemberControl.activeFocus && settingsControl.visible) settingsControl.forceActiveFocus();
                else if (settingsControl.activeFocus && addMemberControl.visible) addMemberControl.forceActiveFocus();
                event.accepted = true;
            }
        }
    }
}
