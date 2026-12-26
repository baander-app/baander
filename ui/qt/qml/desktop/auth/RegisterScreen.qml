import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

AuthPage {
    id: root
    objectName: "registerScreen"
    property var auth: null
    property string localError: ""
    property bool submitted: false
    signal loginRequested()
    property alias nameInput: nameField
    property alias emailInput: emailField
    property alias passwordInput: passwordField
    property alias confirmInput: confirmField
    property alias submitButton: submitButton
    property alias backToLoginLink: backLink

    readonly property bool closed: root.auth !== null && root.auth.registrationChecked === true
                                   && root.auth.registrationOpen === false
    readonly property string errorText: root.localError.length > 0 ? root.localError
                                        : (root.auth && root.auth.errorMessage ? root.auth.errorMessage : "")
    title: "Create account"
    subtitle: "Register with the email address you will use to sign in."
    step: root.submitted ? "submitted" : root.closed ? "closed" : "form"
    contentItem: Column {
        spacing: 12

        AuthAlert {
            id: closedAlert
            visible: root.closed && !root.submitted
            text: "This server is not open for sign-ups. Ask its administrator to create an account for you."
        }

        AuthAlert {
            id: successAlert
            tone: "success"
            visible: root.submitted
            text: root.auth && root.auth.notice ? root.auth.notice
                  : "Registration received. Check your email for the next step."
        }

        AuthAlert {
            id: errorAlert
            visible: !root.submitted && !root.closed && root.errorText.length > 0
            text: root.errorText
        }

        Column {
            visible: !root.submitted && !root.closed
            width: parent.width
            spacing: 12

            DesktopTextField {
                id: nameField
                objectName: "registerNameField"
                width: parent.width
                label: "Name"
                placeholderText: "Your name"
                onAccepted: root.submit()
            }

            DesktopTextField {
                id: emailField
                objectName: "registerEmailField"
                width: parent.width
                label: "Email"
                placeholderText: "you@baander.app"
                inputMethodHints: Qt.ImhEmailCharactersOnly | Qt.ImhNoPredictiveText
                onAccepted: root.submit()
            }

            DesktopTextField {
                id: passwordField
                objectName: "registerPasswordField"
                width: parent.width
                label: "Password"
                echoMode: TextInput.Password
                inputMethodHints: Qt.ImhHiddenText | Qt.ImhNoPredictiveText
                onAccepted: root.submit()
            }

            DesktopTextField {
                id: confirmField
                objectName: "registerConfirmPasswordField"
                width: parent.width
                label: "Confirm password"
                echoMode: TextInput.Password
                inputMethodHints: Qt.ImhHiddenText | Qt.ImhNoPredictiveText
                onAccepted: root.submit()
            }

            DesktopText {
                width: parent.width
                text: "Use 8 to 255 characters."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            AuthButton {
                id: submitButton
                objectName: "registerButton"
                text: root.auth && root.auth.loading ? "Registering…" : "Register"
                enabled: !root.auth || root.auth.loading !== true
                onClicked: root.submit()
            }
        }

        AuthLink {
            id: backLink
            objectName: "registerBackToLogin"
            alignCenter: true
            text: "Already have an account? Log in"
            onClicked: root.loginRequested()
        }
    }

    property bool registrationCheckRequested: false
    onAuthChanged: ensureRegistrationChecked()
    Component.onCompleted: ensureRegistrationChecked()

    function ensureRegistrationChecked() {
        if (root.registrationCheckRequested || !root.auth
                || typeof root.auth.checkRegistrationOpen !== "function") return;
        root.registrationCheckRequested = true;
        root.auth.checkRegistrationOpen();
    }

    Connections {
        target: root.auth
        ignoreUnknownSignals: true
        function onOperationFinished(operation, ok, message) {
            if (operation === "register") {
                root.submitted = ok;
                if (ok) root.localError = "";
            }
        }
    }

    function submit() {
        if (!root.auth || root.auth.loading) return;
        if (passwordField.text !== confirmField.text) {
            root.localError = "The passwords do not match. Enter the same password in both fields.";
            return;
        }
        if (passwordField.text.length < 8 || passwordField.text.length > 255) {
            root.localError = "Use 8 to 255 characters.";
            return;
        }
        if (emailField.text.trim().length === 0) {
            root.localError = "Enter your email address.";
            return;
        }
        root.localError = "";
        root.auth.registerUser(nameField.text.trim(), emailField.text.trim(), passwordField.text);
    }
}
