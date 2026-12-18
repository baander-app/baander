import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    property string serverBaseUrl: ""
    property string signInState: "waiting"
    property string userCode: ""
    property string verificationUri: ""
    property string verificationUriComplete: ""
    property var qrMatrix: []
    property string errorMessage: ""
    property string noticeMessage: ""
    property string mismatchDisplayName: ""

    readonly property bool requesting: signInState === "requesting" || signInState === "idle"
    readonly property bool waiting: signInState === "waiting"
    readonly property bool unreachable: signInState === "serverUnreachable"
    readonly property bool mismatch: signInState === "mismatch"
    readonly property bool failed: signInState === "failed"
    readonly property string heading: {
        if (unreachable) return "The server cannot be reached";
        if (mismatch) return "A different account approved this sign-in";
        if (failed) return "Sign-in could not start";
        if (waiting) return "Sign in on your phone";
        return "Sign in to Bånder";
    }
    readonly property string instruction: {
        if (unreachable) return "Check the connection and try again. Retrying automatically.";
        if (mismatch) {
            const name = mismatchDisplayName.length > 0 ? mismatchDisplayName : "That account";
            return name + " approved instead of the member being re-approved. You can add that account as a new member.";
        }
        if (failed) return errorMessage;
        if (waiting) return "Scan the QR code or open the address on a phone or the web app and enter the code.";
        return "Requesting a sign-in code from the server…";
    }

    property alias serverUrlText: serverLabel
    property alias codeText: codeLabel
    property alias verificationUriText: uriLabel
    property alias headingText: headingLabel
    property alias instructionText: instructionLabel
    property alias noticeText: noticeLabel
    property alias qrView: qrView
    property alias retryButton: retryButton
    property alias addMemberButton: addMemberButton

    signal retryRequested()
    signal addMemberRequested()

    function focusInitial() {
        if (mismatch) addMemberButton.forceActiveFocus();
        else if (unreachable || failed) retryButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Column {
        id: content
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.verticalCenter: parent.verticalCenter
        anchors.leftMargin: Theme.safeArea.horizontal
        anchors.rightMargin: Theme.safeArea.horizontal
        spacing: Theme.space.md

        TypeText {
            width: parent.width
            text: "Bånder"
            typeRole: Theme.text.label
            color: Theme.color.accentText
            horizontalAlignment: Text.AlignHCenter
        }

        TypeText {
            id: headingLabel
            width: parent.width
            text: root.heading
            typeRole: Theme.text.title
            color: Theme.color.foreground
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
        }

        Rectangle {
            anchors.horizontalCenter: parent.horizontalCenter
            width: Math.min(parent.width, 1280)
            height: cardColumn.implicitHeight + 2 * Theme.space.md
            radius: Theme.radius.xl
            color: Theme.color.card
            border.color: Theme.color.border
            border.width: 2

            Column {
                id: cardColumn
                anchors.fill: parent
                anchors.margins: Theme.space.md
                spacing: Theme.space.sm

                Row {
                    anchors.horizontalCenter: parent.horizontalCenter
                    spacing: Theme.space.xs

                    TypeText {
                        text: "Server"
                        typeRole: Theme.text.bodySm
                        color: Theme.color.mutedForeground
                    }

                    TypeText {
                        id: serverLabel
                        objectName: "signInServerUrl"
                        text: root.serverBaseUrl
                        typeRole: Theme.text.bodySm
                        color: Theme.color.secondaryForeground
                    }
                }

                TypeText {
                    id: instructionLabel
                    width: parent.width
                    visible: text.length > 0
                    text: root.instruction
                    typeRole: Theme.text.body
                    color: Theme.color.mutedForeground
                    horizontalAlignment: Text.AlignHCenter
                    wrapMode: Text.WordWrap
                }

                TypeText {
                    id: noticeLabel
                    width: parent.width
                    visible: text.length > 0
                    text: root.noticeMessage
                    typeRole: Theme.text.body
                    color: Theme.color.warning
                    horizontalAlignment: Text.AlignHCenter
                    wrapMode: Text.WordWrap
                }

                Item {
                    visible: root.waiting
                    width: parent.width
                    height: waitingColumn.implicitHeight

                    Column {
                        id: waitingColumn
                        anchors.horizontalCenter: parent.horizontalCenter
                        spacing: Theme.space.sm

                        QrCodeView {
                            id: qrView
                            anchors.horizontalCenter: parent.horizontalCenter
                            width: 400
                            height: 400
                            visible: hasMatrix
                            matrix: root.qrMatrix
                        }

                        Text {
                            id: codeLabel
                            anchors.horizontalCenter: parent.horizontalCenter
                            text: root.userCode
                            color: Theme.color.foreground
                            font.family: Theme.font.mono
                            font.pixelSize: Theme.text.hero.size
                            font.weight: Theme.text.hero.weight
                            font.letterSpacing: Theme.text.hero.letterSpacing
                            horizontalAlignment: Text.AlignHCenter
                        }

                        TypeText {
                            id: uriLabel
                            anchors.horizontalCenter: parent.horizontalCenter
                            text: root.verificationUri.length > 0 ? root.verificationUri : root.verificationUriComplete
                            typeRole: Theme.text.bodySm
                            color: Theme.color.mutedForeground
                            horizontalAlignment: Text.AlignHCenter
                        }
                    }
                }

                Row {
                    anchors.horizontalCenter: parent.horizontalCenter
                    spacing: Theme.space.sm
                    visible: root.unreachable || root.failed || root.mismatch

                    FocusButton {
                        id: retryButton
                        visible: root.unreachable || root.failed
                        text: "Retry"
                        variant: "primary"
                        onActivated: root.retryRequested()
                    }

                    FocusButton {
                        id: addMemberButton
                        visible: root.mismatch
                        text: root.mismatchDisplayName.length > 0
                            ? "Add " + root.mismatchDisplayName + " as a new member"
                            : "Add as a new member"
                        variant: "primary"
                        onActivated: root.addMemberRequested()
                    }
                }
            }
        }
    }
}
