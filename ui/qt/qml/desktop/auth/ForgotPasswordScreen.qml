import QtQuick
import Baander.Desktop.Components

AuthPage {
    id: root
    objectName: "forgotPasswordScreen"
    property var auth: null
    property string localError: ""
    property bool sent: false
    signal loginRequested()
    property alias emailInput: emailField
    property alias submitButton: submitButton
    property alias backToLoginLink: backLink

    title: "Reset your password"
    subtitle: "Enter the email address you log in with. If it belongs to an account, you'll get an email with a link to choose a new password."
    step: root.sent ? "sent" : "form"
    contentItem: Column {
        spacing: 12

        AuthAlert {
            visible: root.sent
            tone: "success"
            text: root.auth && root.auth.notice ? root.auth.notice
                  : "If that address belongs to an account, a reset link is on its way. Check your inbox and spam folder."
        }

        AuthAlert {
            objectName: "forgotErrorAlert"
            visible: !root.sent && text.length > 0
            text: root.localError.length > 0 ? root.localError
                  : (root.auth && root.auth.errorMessage ? root.auth.errorMessage : "")
        }

        DesktopTextField {
            id: emailField
            objectName: "forgotEmailField"
            width: parent.width
            visible: !root.sent
            label: "Email"
            placeholderText: "you@baander.app"
            inputMethodHints: Qt.ImhEmailCharactersOnly | Qt.ImhNoPredictiveText
            onAccepted: root.submit()
        }

        AuthButton {
            id: submitButton
            objectName: "forgotSubmitButton"
            visible: !root.sent
            text: root.auth && root.auth.loading ? "Sending…" : "Send reset link"
            enabled: !root.auth || root.auth.loading !== true
            onClicked: root.submit()
        }

        AuthLink {
            id: backLink
            objectName: "forgotBackToLogin"
            alignCenter: true
            text: "Back to log in"
            onClicked: root.loginRequested()
        }
    }

    Connections {
        target: root.auth
        ignoreUnknownSignals: true
        function onOperationFinished(operation, ok, message) {
            if (operation === "requestPasswordReset") {
                root.sent = ok;
                if (ok) root.localError = "";
            }
        }
    }

    function submit() {
        if (!root.auth || root.auth.loading) return;
        if (emailField.text.trim().length === 0) {
            root.localError = "Enter your email address.";
            return;
        }
        root.localError = "";
        root.auth.requestPasswordReset(emailField.text.trim());
    }
}
