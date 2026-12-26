import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Typography

AuthPage {
    id: root
    objectName: "loginScreen"
    property var auth: null
    property string serverUrl: ""
    property string localError: ""
    signal registerRequested()
    signal forgotPasswordRequested()
    signal changeServerRequested()
    signal downloadsRequested()
    property alias emailInput: emailField
    property alias passwordInput: passwordField
    property alias totpInput: totpField
    property alias loginButton: loginButton
    property alias honeypotInput: honeypotField

    title: "Log in"
    subtitle: "Sign in to your Bånder account on this desktop."
    contentItem: Column {
        spacing: 12

        AuthAlert {
            objectName: "loginErrorAlert"
            text: root.localError.length > 0 ? root.localError
                  : (root.auth && root.auth.errorMessage ? root.auth.errorMessage : "")
        }

        AuthAlert {
            objectName: "loginNoticeAlert"
            tone: "success"
            text: root.auth && root.auth.notice ? root.auth.notice : ""
        }

        DesktopTextField {
            id: emailField
            objectName: "loginEmailField"
            width: parent.width
            label: "Email"
            placeholderText: "you@baander.app"
            inputMethodHints: Qt.ImhEmailCharactersOnly | Qt.ImhNoPredictiveText
            onAccepted: root.submit()
        }

        DesktopTextField {
            id: passwordField
            objectName: "loginPasswordField"
            width: parent.width
            label: "Password"
            echoMode: TextInput.Password
            inputMethodHints: Qt.ImhHiddenText | Qt.ImhNoPredictiveText
            onAccepted: root.submit()
        }

        DesktopTextField {
            id: totpField
            objectName: "loginTotpField"
            width: parent.width
            visible: root.auth !== null && root.auth.totpRequired === true
            label: "Authentication code"
            placeholderText: "123456"
            inputMethodHints: Qt.ImhDigitsOnly
            onAccepted: root.submit()
        }

        Item {
            width: parent.width
            height: forgotLink.implicitHeight

            AuthLink {
                id: forgotLink
                anchors.left: parent.left
                text: "Forgot password?"
                onClicked: root.forgotPasswordRequested()
            }
        }

        AuthButton {
            id: loginButton
            objectName: "loginButton"
            text: root.auth && root.auth.loading ? "Signing in…" : "Log in"
            enabled: !root.auth || root.auth.loading !== true
            onClicked: root.submit()
        }

        AuthLink {
            alignCenter: true
            text: "Create an account"
            onClicked: root.registerRequested()
        }

        AuthLink {
            objectName: "loginDownloadsLink"
            alignCenter: true
            text: "Open downloads"
            onClicked: root.downloadsRequested()
        }

        Rectangle {
            width: parent.width
            height: 1
            color: DesktopTheme.color.border
        }

        AuthButton {
            objectName: "passkeyLoginButton"
            text: "Sign in with a passkey"
            primary: false
            enabled: false
        }

        DesktopText {
            width: parent.width
            text: "Passkeys are not available in the Qt desktop app yet. Use your password here, or sign in with a passkey in the web app in a browser."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        RowLayout {
            id: serverRow
            width: parent.width
            spacing: 8

            DesktopText {
                Layout.fillWidth: true
                Layout.minimumWidth: 0
                Layout.alignment: Qt.AlignVCenter
                text: "Server: " + (root.serverUrl.length > 0 ? root.serverUrl
                                 : (root.auth && root.auth.serverUrl ? root.auth.serverUrl : "not set"))
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }

            AuthLink {
                Layout.alignment: Qt.AlignVCenter
                text: "Change"
                onClicked: root.changeServerRequested()
            }
        }

        // Hidden from people, like the web form's honeypot field.
        TextInput {
            id: honeypotField
            objectName: "loginUsernameHoneypot"
            visible: false
            width: 0
            height: 0
            opacity: 0
            font: Typography.inputFont(DesktopTheme.text.body, DesktopTheme.font)
        }
    }

    Connections {
        target: root.auth
        ignoreUnknownSignals: true
        function onOperationFinished(operation, ok, message) {
            if (operation === "login" && ok) {
                passwordField.text = "";
                totpField.text = "";
                root.localError = "";
            } else if (operation === "login" && !ok && root.auth && root.auth.totpRequired) {
                totpField.focusInput();
            }
        }
        function onServerUrlChanged() {
            root.localError = "";
        }
    }

    function submit() {
        if (!root.auth || root.auth.loading) return;
        const email = emailField.text.trim();
        if (email.length === 0) {
            root.localError = "Enter your email address.";
            emailField.focusInput();
            return;
        }
        if (passwordField.text.length === 0) {
            root.localError = "Enter your password.";
            passwordField.focusInput();
            return;
        }
        root.localError = "";
        const code = root.auth.totpRequired === true ? totpField.text.trim() : "";
        root.auth.login(email, passwordField.text, code, honeypotField.text);
    }
}
