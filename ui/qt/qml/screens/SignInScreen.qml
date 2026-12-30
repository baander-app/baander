import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The code with which somebody approves this TV on a phone where they are signed in: a new member, or the one named by
 * `memberName`, who approves it again. What stands in the way is said here too.
 */
FocusScope {
    id: root
    objectName: "signInScreen"
    /** `idle`, `requesting`, `waiting`, `serverUnreachable`, `mismatch`, `failed` or `completed`. */
    property string signInState: "waiting"
    property string memberName: ""
    property string userCode: ""
    property string verificationUri: ""
    property string verificationUriComplete: ""
    property var qrMatrix: []
    property string errorMessage: ""
    property string noticeMessage: ""
    property string mismatchDisplayName: ""
    property var uiMode: typeof uiModeController !== "undefined" ? uiModeController : null
    /** Also while it waits for a phone; otherwise only once the sign-in is stuck. */
    property bool offersDesktopMode: false

    readonly property bool canGoBack: true
    readonly property bool unreachable: root.signInState === "serverUnreachable"
    readonly property bool mismatch: root.signInState === "mismatch"
    readonly property bool failed: root.signInState === "failed"
    readonly property bool stuck: root.unreachable || root.mismatch || root.failed
    readonly property bool showsCode: root.signInState === "waiting" && root.userCode.length > 0
    readonly property string heading: {
        if (root.unreachable) return "Your server cannot be reached";
        if (root.mismatch) return "Another account has approved";
        return root.failed ? "The sign-in did not work" : "Sign in on your phone";
    }
    readonly property string instruction: {
        const other = root.mismatchDisplayName || "Another account", member = root.memberName;
        const address = root.verificationUri.replace(/^[a-z]+:\/\//, "");
        if (root.unreachable) return "The TV keeps trying. You can check the connection meanwhile.";
        if (root.mismatch) return other + " has approved this TV instead of " + (member || "the member") + ".";
        if (root.failed) return root.errorMessage;
        if (!root.showsCode) return "Your server is making a code…";
        if (member.length === 0) return "Scan the code, or open " + address + " in a browser where you are signed in, and type:";
        return member + " has to approve this TV again. Scan the code, or open " + address + " in a browser where " + member + " is signed in, and type:";
    }

    readonly property alias codeText: codeLabel
    readonly property alias headingText: headingLabel
    readonly property alias instructionText: instructionLabel
    readonly property alias noticeText: noticeLabel
    readonly property alias qrView: qrView
    readonly property alias retryButton: retryButton
    readonly property alias switchToDesktopButton: switchToDesktopButton
    readonly property alias addMemberButton: addMemberButton
    readonly property alias cancelButton: cancelButton
    readonly property var buttons: [retryButton, addMemberButton, cancelButton, switchToDesktopButton]

    signal retryRequested()
    signal addMemberRequested()
    signal cancelled()
    signal switchToDesktopRequested()

    function switchToDesktop() {
        if (root.uiMode && typeof root.uiMode.switchToDesktop === "function") root.uiMode.switchToDesktop();
        else root.switchToDesktopRequested();
    }

    function goBack() {
        root.cancelled();
    }

    function focusInitial() {
        (root.buttons.find(button => button.visible) ?? cancelButton).forceActiveFocus();
    }

    /** What helps a stuck sign-in gets the focus, and any button does when the one with the focus has gone. */
    function keepFocus() {
        if (root.activeFocus && (root.stuck || Arrows.focused(root.buttons) === null)) root.focusInitial();
    }

    onSignInStateChanged: Qt.callLater(root.keepFocus)

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Row {
        anchors.centerIn: parent
        spacing: 120

        Column {
            id: textColumn
            width: 760
            anchors.verticalCenter: parent.verticalCenter
            spacing: 20

            TypeText {
                id: headingLabel
                objectName: "signInHeading"
                width: parent.width
                text: root.heading
                typeRole: Theme.text.hero
                wrapMode: Text.Wrap
                Accessible.role: Accessible.Heading
                Accessible.name: text
            }

            TypeText {
                id: instructionLabel
                objectName: "signInInstruction"
                width: parent.width
                text: root.instruction
                typeRole: Theme.text.body
                color: root.failed ? Theme.color.destructive : Theme.color.foreground
                wrapMode: Text.Wrap
                maximumLineCount: 6
            }

            TypeText {
                id: noticeLabel
                objectName: "signInNotice"
                width: parent.width
                visible: text.length > 0
                text: root.noticeMessage
                typeRole: Theme.text.bodySm
                color: Theme.color.mutedForeground
                wrapMode: Text.Wrap
                maximumLineCount: 4
            }

            TypeText {
                id: codeLabel
                objectName: "signInCode"
                visible: root.showsCode
                text: root.userCode
                typeRole: Theme.text.hero
                mono: true
            }

            Flow {
                topPadding: Theme.space.sm
                width: parent.width
                spacing: 24

                FocusButton {
                    id: retryButton
                    objectName: "signInRetryButton"
                    visible: root.unreachable || root.failed
                    text: "Try again"
                    variant: "primary"
                    onActivated: root.retryRequested()
                }

                FocusButton {
                    id: addMemberButton
                    objectName: "signInAddMemberButton"
                    width: Math.min(implicitWidth, textColumn.width)
                    visible: root.mismatch
                    text: root.mismatchDisplayName.length > 0 ? "Add " + root.mismatchDisplayName + " as a new member" : "Add as a new member"
                    variant: "primary"
                    onActivated: root.addMemberRequested()
                }

                FocusButton {
                    id: cancelButton
                    objectName: "signInCancelButton"
                    text: "Cancel"
                    onActivated: root.cancelled()
                }

                FocusButton {
                    id: switchToDesktopButton
                    objectName: "signInSwitchToDesktopButton"
                    visible: root.offersDesktopMode || root.stuck
                    text: "Switch to desktop mode"
                    onActivated: root.switchToDesktop()
                }
            }
        }

        QrCodeView {
            id: qrView
            objectName: "signInQrCode"
            anchors.verticalCenter: parent.verticalCenter
            width: 492
            height: 492
            visible: root.showsCode && hasMatrix
            matrix: root.qrMatrix
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.goBack();
            event.accepted = true;
            return;
        }
        const next = Arrows.next(Arrows.focused(root.buttons), root.buttons, event.key);
        if (!next) return;
        next.forceActiveFocus();
        event.accepted = true;
    }
}
