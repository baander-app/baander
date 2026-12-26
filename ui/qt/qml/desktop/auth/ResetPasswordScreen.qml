import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

AuthPage {
    id: root
    objectName: "resetPasswordScreen"
    property var auth: null
    property string token: ""
    property string localError: ""
    property bool invalidLink: false
    property bool submitted: false
    signal loginRequested()
    signal forgotPasswordRequested()
    property alias tokenInput: tokenField
    property alias passwordInput: passwordField
    property alias confirmInput: confirmField
    property alias submitButton: submitButton
    property alias requestNewLink: requestNewLink

    title: "Choose a new password"
    subtitle: "Reset links are single use. Choose a password of 8 to 255 characters."
    step: root.submitted ? "submitted" : root.invalidLink ? "invalidLink" : "form"
    contentItem: Column {
        spacing: 12

        AuthAlert {
            objectName: "resetInvalidAlert"
            visible: root.invalidLink
            text: "This password reset link is invalid or has expired."
        }

        AuthAlert {
            visible: root.submitted
            tone: "success"
            text: root.auth && root.auth.notice ? root.auth.notice
                  : "Your password has been reset. Log in with your new password."
        }

        AuthAlert {
            objectName: "resetErrorAlert"
            visible: !root.invalidLink && !root.submitted && text.length > 0
            text: root.localError.length > 0 ? root.localError
                  : (root.auth && root.auth.errorMessage ? root.auth.errorMessage : "")
        }

        DesktopTextField {
            id: tokenField
            objectName: "resetTokenField"
            width: parent.width
            visible: !root.invalidLink && !root.submitted
            label: "Reset token"
            placeholderText: "Paste the token from your reset link"
            onAccepted: root.submit()
        }

        DesktopTextField {
            id: passwordField
            objectName: "resetPasswordField"
            width: parent.width
            visible: !root.submitted
            label: "New password"
            echoMode: TextInput.Password
            inputMethodHints: Qt.ImhHiddenText | Qt.ImhNoPredictiveText
            onAccepted: root.submit()
        }

        DesktopTextField {
            id: confirmField
            objectName: "resetConfirmPasswordField"
            width: parent.width
            visible: !root.submitted
            label: "Confirm new password"
            echoMode: TextInput.Password
            inputMethodHints: Qt.ImhHiddenText | Qt.ImhNoPredictiveText
            onAccepted: root.submit()
        }

        DesktopText {
            visible: !root.submitted
            width: parent.width
            text: "Use 8 to 255 characters."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        AuthButton {
            id: submitButton
            objectName: "resetSubmitButton"
            visible: !root.submitted
            text: root.auth && root.auth.loading ? "Saving…" : "Set new password"
            enabled: !root.auth || root.auth.loading !== true
            onClicked: root.submit()
        }

        AuthLink {
            id: requestNewLink
            objectName: "resetRequestNewLink"
            visible: root.invalidLink
            alignCenter: true
            text: "Request a new link"
            onClicked: root.forgotPasswordRequested()
        }

        AuthLink {
            alignCenter: true
            text: "Back to log in"
            onClicked: root.loginRequested()
        }
    }

    onTokenChanged: if (root.token.length > 0) tokenField.text = root.token;
    Component.onCompleted: {
        if (root.token.length > 0) tokenField.text = root.token;
    }

    Connections {
        target: root.auth
        ignoreUnknownSignals: true
        function onOperationFinished(operation, ok, message) {
            if (operation !== "resetPassword") return;
            if (ok) {
                root.submitted = true;
                root.invalidLink = false;
                root.localError = "";
            } else {
                root.submitted = false;
                const msg = root.auth && root.auth.errorMessage ? root.auth.errorMessage : "";
                root.invalidLink = msg.indexOf("invalid or has expired") >= 0
                                  || (root.auth && root.auth.errorCode === "400");
            }
        }
    }

    function submit() {
        if (!root.auth || root.auth.loading) return;
        const token = tokenField.text.trim();
        if (token.length === 0) {
            root.localError = "Enter the reset token from your link.";
            return;
        }
        if (passwordField.text.length < 8 || passwordField.text.length > 255) {
            root.localError = "Use 8 to 255 characters.";
            return;
        }
        if (passwordField.text !== confirmField.text) {
            root.localError = "The passwords do not match. Enter the same password in both fields.";
            return;
        }
        root.localError = "";
        root.invalidLink = false;
        root.auth.resetPassword(token, passwordField.text);
    }
}
