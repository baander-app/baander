import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

AuthPage {
    id: root
    objectName: "verifyEmailScreen"
    property var auth: null
    property string token: ""
    property string localError: ""
    property bool autoTried: false
    property bool verified: false
    property bool emailChanged: false
    property bool otherAccount: false
    signal loginRequested()
    signal continueRequested()
    property alias tokenInput: tokenField
    property alias verifyButton: verifyButton
    property alias resendButton: resendButton
    property alias loginLink: loginLink
    property alias signOutButton: signOutButton

    readonly property bool authenticated: root.auth !== null && root.auth.authenticated === true
    readonly property string errorText: root.localError.length > 0 ? root.localError
                                        : (root.auth && root.auth.errorMessage ? root.auth.errorMessage : "")
    title: "Verify your email"
    step: !root.authenticated ? "signedOut" : root.verified ? "verified" : root.otherAccount ? "otherAccount" : "form"
    contentItem: Column {
        spacing: 12

        // Signed out: the link waits for the account it was sent for.
        Column {
            visible: !root.authenticated
            width: parent.width
            spacing: 12

            AuthAlert {
                tone: "notice"
                text: "Sign in to the account this link was sent for to verify the address."
            }

            AuthLink {
                id: loginLink
                objectName: "verifyLoginLink"
                alignCenter: true
                text: "Log in"
                onClicked: root.loginRequested()
            }
        }

        // Signed in: redeem the token and show the result.
        Column {
            visible: root.authenticated && !root.verified
            width: parent.width
            spacing: 12

            AuthAlert {
                objectName: "verifyErrorAlert"
                visible: !root.otherAccount && root.errorText.length > 0
                text: root.errorText
            }

            AuthAlert {
                objectName: "verifyOtherAccountAlert"
                visible: root.otherAccount
                text: "You are signed in as " + (root.auth && root.auth.email ? root.auth.email : "another account")
                      + ", but this link was sent for another account."
            }

            AuthButton {
                id: signOutButton
                objectName: "verifySignOutButton"
                visible: root.otherAccount
                text: "Sign out and continue"
                onClicked: if (root.auth) root.auth.logout()
            }

            DesktopTextField {
                id: tokenField
                objectName: "verifyTokenField"
                width: parent.width
                label: "Verification token"
                placeholderText: "Paste the token from your verification email"
                visible: !root.otherAccount
                onAccepted: root.submit()
            }

            AuthButton {
                id: verifyButton
                objectName: "verifySubmitButton"
                visible: !root.otherAccount
                text: root.auth && root.auth.loading ? "Verifying…" : "Verify email"
                enabled: !root.auth || root.auth.loading !== true
                onClicked: root.submit()
            }

            DesktopText {
                width: parent.width
                visible: !root.otherAccount
                text: "Not verified yet? Open the link in the email, or send a new one."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            AuthButton {
                id: resendButton
                objectName: "verifyResendButton"
                text: root.auth && root.auth.loading ? "Sending…" : "Resend verification email"
                primary: false
                enabled: !root.auth || root.auth.loading !== true
                onClicked: if (root.auth) root.auth.resendVerificationEmail()
            }

            AuthAlert {
                tone: "notice"
                text: root.auth && root.auth.notice ? root.auth.notice : ""
            }
        }

        Column {
            visible: root.authenticated && root.verified
            width: parent.width
            spacing: 12

            AuthAlert {
                tone: "success"
                text: root.emailChanged
                      ? "Your account now uses this email address, and your other sessions were signed out."
                      : "Your email address is verified."
            }

            AuthLink {
                alignCenter: true
                text: "Continue to Bånder"
                onClicked: root.continueRequested()
            }
        }
    }

    Connections {
        target: root.auth
        ignoreUnknownSignals: true
        function onAuthenticatedChanged() {
            root.maybeVerifyAuto();
            if (root.auth && !root.auth.authenticated) {
                root.verified = false;
                root.otherAccount = false;
                root.autoTried = false;
            }
        }
        function onOperationFinished(operation, ok, message) {
            if (operation !== "verifyEmail") return;
            if (ok) {
                root.verified = true;
                root.emailChanged = root.auth ? root.auth.emailChanged === true : false;
                root.otherAccount = false;
                root.localError = "";
            } else {
                root.verified = false;
                root.otherAccount = root.auth !== null
                                    && root.auth.errorReason === "verification_link_other_account";
            }
        }
    }

    readonly property string tokenForAuto: root.token.length > 0 ? root.token : tokenField.text.trim()

    onTokenChanged: {
        if (root.token.length > 0) tokenField.text = root.token;
        maybeVerifyAuto();
    }
    onAuthChanged: maybeVerifyAuto()
    Component.onCompleted: {
        if (root.token.length > 0) tokenField.text = root.token;
        maybeVerifyAuto();
    }

    function maybeVerifyAuto() {
        if (!root.auth || !root.auth.authenticated) return;
        const token = root.tokenForAuto;
        if (token.length === 0 || root.autoTried) return;
        root.autoTried = true;
        root.auth.verifyEmail(token);
    }

    function submit() {
        if (!root.auth || root.auth.loading) return;
        const token = tokenField.text.trim();
        if (token.length === 0) {
            root.localError = "Enter the verification token from your email.";
            return;
        }
        root.localError = "";
        root.otherAccount = false;
        root.auth.verifyEmail(token);
    }
}
