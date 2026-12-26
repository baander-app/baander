import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

/**
 * Stands in for the app while the account has yet to verify its email address. The profile is read
 * again on request and whenever the window becomes active, so an address verified in a browser opens
 * the app here.
 */
AuthPage {
    id: root
    objectName: "verificationGateScreen"
    property var auth: null
    property bool windowActive: Window.active
    property bool checking: false
    property string noticeText: ""
    property string errorText: ""
    property int waitSeconds: 0
    /** The wait that the server asked for, of which `waitSeconds` is left. */
    property int fullWait: 0

    readonly property bool busy: root.auth !== null && root.auth.loading === true
    readonly property string address: root.auth ? String(root.auth.pendingEmail || root.auth.email || "") : ""

    readonly property alias noticeAlert: noticeAlert
    readonly property alias errorAlert: errorAlert
    readonly property alias resendButton: resendButton
    readonly property alias checkButton: checkButton
    readonly property alias changeEmailButton: changeEmailButton
    readonly property alias signOutButton: signOutButton

    signal changeEmailRequested()

    title: "Verify your email address"
    subtitle: "To start using Bånder, open the link we sent to " + root.address
              + " in a browser where you are signed in to this account."

    onWindowActiveChanged: if (root.windowActive && root.auth) root.auth.refreshProfileSilently()

    function waitText(seconds) {
        return "Too many attempts. Try again in " + seconds + (seconds === 1 ? " second." : " seconds.");
    }

    function checkAgain() {
        root.checking = true;
        root.auth.refreshProfile();
    }

    contentItem: Column {
        spacing: 12

        AuthAlert {
            id: noticeAlert
            objectName: "verificationGateNotice"
            tone: "notice"
            text: root.noticeText
        }

        AuthAlert {
            id: errorAlert
            objectName: "verificationGateError"
            text: root.waitSeconds > 0 ? root.waitText(root.waitSeconds) : root.errorText
            spokenText: root.waitSeconds > 0 ? root.waitText(root.fullWait) : root.errorText
        }

        AuthButton {
            id: resendButton
            objectName: "verificationGateResend"
            text: "Resend verification email"
            enabled: !root.busy && root.waitSeconds === 0
            onClicked: root.auth.resendVerificationEmail()
        }

        AuthButton {
            id: checkButton
            objectName: "verificationGateCheck"
            text: "Check again"
            primary: false
            enabled: !root.busy
            onClicked: root.checkAgain()
        }

        AuthButton {
            id: changeEmailButton
            objectName: "verificationGateChangeEmail"
            text: "Change email address"
            primary: false
            onClicked: root.changeEmailRequested()
        }

        AuthButton {
            id: signOutButton
            objectName: "verificationGateSignOut"
            text: "Sign out"
            primary: false
            onClicked: root.auth.logout()
        }
    }

    Timer {
        running: root.waitSeconds > 0
        interval: 1000
        repeat: true
        onTriggered: root.waitSeconds -= 1
    }

    Connections {
        target: root.auth
        function onOperationFinished(operation, ok, message) {
            const checked = operation === "refreshProfile" && root.checking;
            if (!checked && operation !== "resendVerificationEmail") return;
            root.checking = false;
            root.noticeText = !ok ? "" : checked
                ? "Your address is not verified yet. Open the link in the email, then check again." : message;
            root.errorText = "";
            if (ok) return;
            if (root.auth.retryAfterSeconds > 0) root.waitSeconds = root.fullWait = root.auth.retryAfterSeconds;
            else root.errorText = message;
        }
    }
}
