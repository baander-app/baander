import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

AuthPage {
    id: root
    objectName: "guestSetupScreen"
    property var auth: null
    property string token: ""
    property string activeToken: token
    property string inspectedToken: ""
    property string localError: ""
    property bool passwordMode: false
    property string refusalMessage: ""
    signal loginRequested()
    property alias tokenInput: tokenField
    property alias checkButton: checkButton
    property alias emailInput: emailField
    property alias passwordInput: passwordField
    property alias confirmInput: confirmField
    property alias submitButton: submitButton
    property alias signOutButton: signOutButton
    property alias tryAgainButton: tryAgainButton

    readonly property string status: root.auth ? root.auth.guestSetupStatus : "idle"
    readonly property string errorText: root.localError.length > 0 ? root.localError
                                        : (root.auth && root.auth.errorMessage ? root.auth.errorMessage : "")
    readonly property bool asksForToken: root.status === "idle" || (root.activeToken.length === 0 && root.status !== "checking")
    title: "Set up your account"
    step: root.status === "checking" ? "" : root.asksForToken ? "token" : root.status !== "ready" ? root.status
        : root.auth.authenticated === true ? "signedIn" : root.passwordMode ? "password" : "choice"
    contentItem: Column {
        spacing: 12

        // Token entry, shown before a setup link was opened or when none was carried in.
        Column {
            visible: root.asksForToken
            width: parent.width
            spacing: 12

            AuthAlert {
                tone: "notice"
                text: "This guest account was created for you. Open your setup link or enter its token to continue."
            }

            AuthAlert {
                objectName: "guestTokenErrorAlert"
                text: root.localError
            }

            DesktopTextField {
                id: tokenField
                objectName: "guestTokenField"
                width: parent.width
                label: "Setup token"
                placeholderText: "Paste the token from your setup link"
                onAccepted: root.check()
            }

            AuthButton {
                id: checkButton
                objectName: "guestCheckButton"
                text: root.status === "checking" ? "Checking…" : "Check setup link"
                enabled: root.status !== "checking"
                onClicked: root.check()
            }
        }

        Column {
            visible: root.status === "checking"
            width: parent.width
            spacing: 12

            AuthAlert {
                tone: "notice"
                text: "Checking your setup link…"
            }
        }

        Column {
            visible: root.status === "refused"
            width: parent.width
            spacing: 12

            AuthAlert {
                objectName: "guestRefusedAlert"
                text: root.refusalMessageFor(root.auth ? root.auth.guestSetupRefusal : "")
            }
        }

        Column {
            visible: root.status === "unreadable"
            width: parent.width
            spacing: 12

            AuthAlert {
                objectName: "guestUnreadableAlert"
                text: root.errorText.length > 0 ? root.errorText
                      : "The setup link could not be checked. Check your connection and try again."
            }

            AuthButton {
                id: tryAgainButton
                objectName: "guestTryAgainButton"
                text: "Try again"
                primary: false
                onClicked: {
                    root.localError = "";
                    if (root.auth && root.activeToken.length > 0) root.auth.guestSetupInspect(root.activeToken);
                }
            }
        }

        Column {
            visible: root.status === "ready"
            width: parent.width
            spacing: 12

            DesktopText {
                visible: root.auth && root.auth.guestSetupName
                width: parent.width
                text: root.auth && root.auth.guestSetupName ? root.auth.guestSetupName : ""
                typeRole: DesktopTheme.text.subtitle
                fontWeight: DesktopTheme.font.weightSemiBold
                color: DesktopTheme.color.foreground
                horizontalAlignment: Text.AlignHCenter
            }

            // Another account is signed in: ask to sign out first, as the web page does.
            Column {
                visible: root.status === "ready" && root.auth && root.auth.authenticated === true
                width: parent.width
                spacing: 12

                AuthAlert {
                    tone: "notice"
                    text: "You are signed in. Sign out to set up this guest account."
                }

                AuthButton {
                    id: signOutButton
                    objectName: "guestSignOutButton"
                    text: "Sign out and continue"
                    onClicked: if (root.auth) root.auth.logout()
                }
            }

            // Passkey first on the web; the Qt app has no WebAuthn stack yet.
            Column {
                visible: root.status === "ready" && (!root.auth || root.auth.authenticated !== true)
                         && !root.passwordMode
                width: parent.width
                spacing: 12

                DesktopText {
                    width: parent.width
                    text: "This guest account was created for you. Choose how you will sign in."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                AuthButton {
                    objectName: "guestPasskeyButton"
                    text: "Set up a passkey"
                    enabled: false
                }

                DesktopText {
                    width: parent.width
                    text: "Passkeys are not available in the Qt desktop app yet. Continue with a password and email address here, or open the setup link in a browser to use a passkey."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                AuthButton {
                    objectName: "guestUsePasswordButton"
                    text: "Use a password"
                    primary: false
                    onClicked: root.passwordMode = true
                }
            }

            Column {
                visible: root.status === "ready" && (!root.auth || root.auth.authenticated !== true)
                         && root.passwordMode
                width: parent.width
                spacing: 12

                AuthAlert {
                    objectName: "guestErrorAlert"
                    text: root.errorText
                }

                DesktopText {
                    width: parent.width
                    text: "Choose a password and the email address you will sign in with. We will send a link to this address. Once you open it, you can sign in with this address and your password."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopTextField {
                    id: emailField
                    objectName: "guestEmailField"
                    width: parent.width
                    label: "Email"
                    placeholderText: "you@baander.app"
                    inputMethodHints: Qt.ImhEmailCharactersOnly | Qt.ImhNoPredictiveText
                    onAccepted: root.submitPassword()
                }

                DesktopTextField {
                    id: passwordField
                    objectName: "guestPasswordField"
                    width: parent.width
                    label: "Password"
                    echoMode: TextInput.Password
                    inputMethodHints: Qt.ImhHiddenText | Qt.ImhNoPredictiveText
                    onAccepted: root.submitPassword()
                }

                DesktopTextField {
                    id: confirmField
                    objectName: "guestConfirmPasswordField"
                    width: parent.width
                    label: "Confirm password"
                    echoMode: TextInput.Password
                    inputMethodHints: Qt.ImhHiddenText | Qt.ImhNoPredictiveText
                    onAccepted: root.submitPassword()
                }

                DesktopText {
                    width: parent.width
                    text: "Use 8 to 255 characters."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                AuthButton {
                    id: submitButton
                    objectName: "guestSetupSubmitButton"
                    text: root.auth && root.auth.loading ? "Setting up your account…" : "Set up with a password"
                    enabled: !root.auth || root.auth.loading !== true
                    onClicked: root.submitPassword()
                }

                AuthButton {
                    text: "Use a passkey instead"
                    primary: false
                    onClicked: root.passwordMode = false
                }
            }
        }

        AuthLink {
            alignCenter: true
            text: "Log in"
            onClicked: root.loginRequested()
        }
    }

    Connections {
        target: root.auth
        ignoreUnknownSignals: true
        function onGuestSetupChanged() {
            if (root.auth && root.auth.guestSetupStatus === "refused") {
                root.refusalMessage = root.refusalMessageFor(root.auth.guestSetupRefusal);
                root.localError = "";
            } else if (root.auth && root.auth.guestSetupStatus === "ready") {
                root.passwordMode = false;
                root.localError = "";
            }
        }
        function onOperationFinished(operation, ok, message) {
            if (operation === "guestSetupPassword" && !ok) {
                root.localError = "";
            }
        }
    }

    onTokenChanged: adoptToken(root.token)
    onAuthChanged: adoptToken(root.token)
    Component.onCompleted: adoptToken(root.token)

    function adoptToken(value) {
        if (!value || value.length === 0) return;
        tokenField.text = value;
        if (root.inspectedToken === value) return;
        root.inspectedToken = value;
        root.activeToken = value;
        if (root.auth) root.auth.guestSetupInspect(value);
    }

    function check() {
        if (!root.auth || root.status === "checking") return;
        const token = tokenField.text.trim();
        if (token.length === 0) {
            root.localError = "Enter the token from your setup link.";
            return;
        }
        root.localError = "";
        root.activeToken = token;
        root.inspectedToken = token;
        root.passwordMode = false;
        root.auth.guestSetupInspect(token);
    }

    function submitPassword() {
        if (!root.auth || root.auth.loading) return;
        if (emailField.text.trim().length === 0) {
            root.localError = "Enter your email address.";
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
        root.auth.guestSetupPassword(root.activeToken, emailField.text.trim(), passwordField.text);
    }

    function refusalMessageFor(refusal) {
        if (refusal === "used") {
            return "This setup link has already been used. If you cannot sign in, ask the person who sent it for a new link.";
        }
        if (refusal === "expired") {
            return "This setup link has expired. Ask the person who sent it for a new link.";
        }
        return "This setup link is not valid. A newer link may have replaced it. Ask the person who sent it for a new link.";
    }
}
