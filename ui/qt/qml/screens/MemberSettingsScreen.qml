import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    objectName: "memberSettingsScreen"
    property var member: null
    readonly property string memberName: member && member.displayName
        ? String(member.displayName) : ""
    readonly property string avatarSource: member && member.avatar ? String(member.avatar) : ""
    property bool hasPin: false
    property string keyStorageSummary: ""
    property string keyStorageBackend: "file"
    property string errorMessage: ""
    property string statusMessage: ""
    property bool clearingPin: false
    property bool reapprovalActive: false

    property string serverBaseUrl: ""
    property string signInState: "idle"
    property string userCode: ""
    property string verificationUri: ""
    property string verificationUriComplete: ""
    property var qrMatrix: []
    property string signInErrorMessage: ""
    property string noticeMessage: ""
    property string mismatchDisplayName: ""

    property bool pinFlowOpen: false
    property string pinFlowMode: "set"
    property string pinStage: "new"
    property string currentPin: ""
    property string pinErrorMessage: ""
    property int pinLockedForSeconds: 0
    property var savedFocusItem: null

    readonly property string backendLabel: {
        const backend = String(keyStorageBackend);
        if (backend === "tpm" || backend === "tpm2") return "TPM";
        if (backend === "macos-keychain") return "macOS Keychain";
        if (backend === "windows-credential-manager") return "Windows Credential Manager";
        return "Files";
    }
    readonly property string pinStatus: hasPin ? "PIN is on" : "PIN is off"
    readonly property string statusText: statusMessage.length > 0 ? statusMessage
        : (clearingPin || reapprovalActive ? "Approve from your phone again to clear the PIN." : "")
    readonly property string reapprovalNotice: noticeMessage.length > 0 ? noticeMessage
        : "Approve from your phone again to clear the PIN."

    property alias headingText: headingLabel
    property alias memberText: memberLabel
    property alias keyStorageSummaryText: keyStorageSummaryLabel
    property alias keyStorageBackendText: keyStorageBackendLabel
    property alias pinStatusText: pinStatusLabel
    property alias errorText: errorLabel
    property alias statusTextLabel: statusLabel
    property alias setPinButton: setPinButton
    property alias changePinButton: changePinButton
    property alias clearPinButton: clearPinButton
    property alias backButton: backButton
    property alias pinEntry: pinEntry
    property alias signInScreen: signInScreen

    signal setPinRequested(string pin)
    signal changePinRequested(string currentPin, string newPin)
    signal clearPinRequested()
    signal retryRequested()
    signal addMemberRequested()
    signal backRequested()
    signal reapprovalCancelled()
    signal pinCancelled()

    function saveFocus() {
        root.savedFocusItem = root.Window.activeFocusItem;
    }

    function restoreFocus() {
        const target = root.savedFocusItem;
        root.savedFocusItem = null;
        if (target && target.visible) target.forceActiveFocus();
        else root.focusInitial();
    }

    function focusInitial() {
        if (root.reapprovalActive) {
            root.signInScreen.focusInitial();
            return;
        }
        if (root.pinFlowOpen) {
            root.pinEntry.focusInitial();
            return;
        }
        if (root.hasPin && root.changePinButton.visible) root.changePinButton.forceActiveFocus();
        else if (!root.hasPin && root.setPinButton.visible) root.setPinButton.forceActiveFocus();
        else root.backButton.forceActiveFocus();
    }

    function preparePinEntry(mode, stage) {
        root.pinFlowMode = mode;
        root.pinStage = stage;
        root.currentPin = "";
        root.pinErrorMessage = "";
        root.pinLockedForSeconds = 0;
        root.pinEntry.reset();
        root.pinEntry.memberName = root.memberName;
        root.pinEntry.title = stage === "current" ? "Enter current PIN" : (mode === "change" ? "Enter new PIN" : "Set PIN");
        root.pinFlowOpen = true;
        root.pinEntry.focusInitial();
    }

    function beginSetPin() {
        root.saveFocus();
        root.preparePinEntry("set", "new");
    }

    function beginChangePin() {
        root.saveFocus();
        root.preparePinEntry("change", "current");
    }

    function closePinFlow() {
        if (!root.pinFlowOpen) return;
        root.pinFlowOpen = false;
        root.currentPin = "";
        root.pinErrorMessage = "";
        root.pinLockedForSeconds = 0;
        root.restoreFocus();
    }

    function submitPin(pin) {
        if (!root.pinFlowOpen) return;
        if (root.pinStage === "current") {
            root.currentPin = pin;
            root.pinStage = "new";
            root.pinEntry.enteredPin = "";
            root.pinEntry.title = "Enter new PIN";
            root.pinEntry.errorMessage = "";
            root.pinEntry.focusInitial();
            return;
        }
        if (root.pinFlowMode === "change") root.changePinRequested(root.currentPin, pin);
        else root.setPinRequested(pin);
    }

    function pinAccepted() {
        if (!root.pinFlowOpen) return;
        root.closePinFlow();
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
        if (root.pinFlowMode === "change") {
            root.pinStage = "current";
            root.currentPin = "";
            root.pinEntry.title = "Enter current PIN";
        }
        root.pinEntry.enteredPin = "";
        root.pinEntry.errorMessage = root.pinErrorMessage;
        root.pinEntry.lockedForSeconds = root.pinLockedForSeconds;
        root.pinEntry.focusInitial();
    }

    function requestBack() {
        if (root.reapprovalActive) {
            root.reapprovalCancelled();
            return;
        }
        root.backRequested();
    }

    onReapprovalActiveChanged: {
        if (root.reapprovalActive) root.signInScreen.focusInitial();
        else if (root.visible && !root.pinFlowOpen) root.focusInitial();
    }

    onSignInStateChanged: {
        if (root.reapprovalActive) root.signInScreen.focusInitial();
    }

    onPinFlowOpenChanged: {
        if (root.pinFlowOpen) root.pinEntry.focusInitial();
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Item {
        id: mainContent
        anchors.fill: parent
        visible: !root.reapprovalActive && !root.pinFlowOpen

        Column {
            x: Theme.safeArea.horizontal
            y: Theme.safeArea.vertical
            width: parent.width - 2 * Theme.safeArea.horizontal
            spacing: Theme.space.md

            TypeText {
                id: headingLabel
                width: parent.width
                text: "Member settings"
                typeRole: Theme.text.title
                color: Theme.color.foreground
                horizontalAlignment: Text.AlignLeft
            }

            TypeText {
                id: memberLabel
                width: parent.width
                visible: text.length > 0
                text: root.memberName
                typeRole: Theme.text.subtitle
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                elide: Text.ElideRight
            }

            Rectangle {
                width: parent.width
                height: keyStorageColumn.implicitHeight + 2 * Theme.space.md
                radius: Theme.radius.xl
                color: Theme.color.card
                border.color: Theme.color.border
                border.width: 2

                Column {
                    id: keyStorageColumn
                    x: Theme.space.md
                    y: Theme.space.md
                    width: parent.width - 2 * Theme.space.md
                    spacing: Theme.space.xs

                    TypeText {
                        width: parent.width
                        text: "Key storage"
                        typeRole: Theme.text.label
                        color: Theme.color.accentText
                        horizontalAlignment: Text.AlignLeft
                    }

                    TypeText {
                        id: keyStorageSummaryLabel
                        objectName: "keyStorageSummary"
                        width: parent.width
                        text: root.keyStorageSummary
                        typeRole: Theme.text.body
                        color: Theme.color.foreground
                        horizontalAlignment: Text.AlignLeft
                        wrapMode: Text.WordWrap
                    }

                    Row {
                        spacing: Theme.space.xs

                        TypeText {
                            text: "Backend in use:"
                            typeRole: Theme.text.bodySm
                            color: Theme.color.mutedForeground
                        }

                        TypeText {
                            id: keyStorageBackendLabel
                            objectName: "keyStorageBackend"
                            text: root.backendLabel
                            typeRole: Theme.text.bodySm
                            color: Theme.color.foreground
                        }
                    }
                }
            }

            Rectangle {
                width: parent.width
                height: pinColumn.implicitHeight + 2 * Theme.space.md
                radius: Theme.radius.xl
                color: Theme.color.card
                border.color: Theme.color.border
                border.width: 2

                Column {
                    id: pinColumn
                    x: Theme.space.md
                    y: Theme.space.md
                    width: parent.width - 2 * Theme.space.md
                    spacing: Theme.space.sm

                    TypeText {
                        width: parent.width
                        text: "Entry PIN"
                        typeRole: Theme.text.label
                        color: Theme.color.accentText
                        horizontalAlignment: Text.AlignLeft
                    }

                    TypeText {
                        id: pinStatusLabel
                        objectName: "pinStatus"
                        width: parent.width
                        text: root.pinStatus
                        typeRole: Theme.text.subtitle
                        color: Theme.color.foreground
                        horizontalAlignment: Text.AlignLeft
                    }

                    TypeText {
                        id: errorLabel
                        objectName: "pinError"
                        width: parent.width
                        visible: text.length > 0
                        text: root.errorMessage
                        typeRole: Theme.text.body
                        color: Theme.color.destructive
                        horizontalAlignment: Text.AlignLeft
                        wrapMode: Text.WordWrap
                    }

                    TypeText {
                        id: statusLabel
                        objectName: "pinStatusMessage"
                        width: parent.width
                        visible: text.length > 0
                        text: root.statusText
                        typeRole: Theme.text.body
                        color: Theme.color.warning
                        horizontalAlignment: Text.AlignLeft
                        wrapMode: Text.WordWrap
                    }

                    Row {
                        spacing: Theme.space.sm

                        FocusButton {
                            id: setPinButton
                            objectName: "setPinButton"
                            visible: !root.hasPin
                            text: "Set PIN"
                            variant: "primary"
                            onActivated: root.beginSetPin()
                        }

                        FocusButton {
                            id: changePinButton
                            objectName: "changePinButton"
                            visible: root.hasPin
                            text: "Change PIN"
                            variant: "secondary"
                            onActivated: root.beginChangePin()
                        }

                        FocusButton {
                            id: clearPinButton
                            objectName: "clearPinButton"
                            visible: root.hasPin
                            text: "Clear PIN"
                            variant: "destructive"
                            onActivated: root.clearPinRequested()
                        }
                    }
                }
            }

            FocusButton {
                id: backButton
                objectName: "memberSettingsBack"
                text: "Back"
                variant: "ghost"
                onActivated: root.requestBack()
            }
        }
    }

    PinEntryScreen {
        id: pinEntry
        objectName: "memberSettingsPinEntry"
        visible: root.pinFlowOpen
        enabled: root.pinFlowOpen
        x: 0
        y: 0
        width: root.width
        height: root.height
        memberName: root.memberName
        errorMessage: root.pinErrorMessage
        lockedForSeconds: root.pinLockedForSeconds
        onSubmitted: function(pin) {
            root.submitPin(pin);
        }
        onCancelled: {
            root.closePinFlow();
            root.pinCancelled();
        }
    }

    SignInScreen {
        id: signInScreen
        objectName: "memberSettingsSignInScreen"
        visible: root.reapprovalActive
        enabled: root.reapprovalActive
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
        errorMessage: root.signInErrorMessage
        noticeMessage: root.reapprovalNotice
        mismatchDisplayName: root.mismatchDisplayName
        onRetryRequested: root.retryRequested()
        onAddMemberRequested: root.addMemberRequested()
    }

    Keys.onPressed: function(event) {
        if (root.pinFlowOpen) return;
        if (root.reapprovalActive) {
            if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
                root.requestBack();
                event.accepted = true;
            }
            return;
        }
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.requestBack();
            event.accepted = true;
            return;
        }
        const active = root.Window.activeFocusItem;
        if (event.key === Qt.Key_Left || event.key === Qt.Key_Right) {
            const order = [];
            if (setPinButton.visible) order.push(setPinButton);
            if (changePinButton.visible) order.push(changePinButton);
            if (clearPinButton.visible) order.push(clearPinButton);
            order.push(backButton);
            let index = -1;
            for (let i = 0; i < order.length; ++i) if (order[i] === active) index = i;
            if (index >= 0) {
                const next = event.key === Qt.Key_Left
                    ? Math.max(0, index - 1) : Math.min(order.length - 1, index + 1);
                order[next].forceActiveFocus();
                event.accepted = true;
            }
        } else if (event.key === Qt.Key_Up || event.key === Qt.Key_Down) {
            if (active === backButton && event.key === Qt.Key_Up) {
                const first = setPinButton.visible ? setPinButton
                    : (changePinButton.visible ? changePinButton : backButton);
                first.forceActiveFocus();
                event.accepted = true;
            } else if (active !== backButton && event.key === Qt.Key_Down) {
                backButton.forceActiveFocus();
                event.accepted = true;
            }
        }
    }
}
