import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

FocusScope {
    id: root
    objectName: "desktopAuthRoot"
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string route: ""
    property string resetToken: ""
    property string verifyToken: ""
    property string guestToken: ""
    property string deviceCode: ""
    property string oauthClientId: ""
    property string oauthRequestUri: ""

    readonly property string currentRoute: root.route.length > 0
        ? root.route
        : (!root.auth || !root.auth.serverUrl || root.auth.serverUrl.length === 0 ? "server" : "login")
    readonly property Item currentPage: pageLoader.item

    signal downloadsRequested()
    signal authenticated()
    signal continueRequested()
    signal changeEmailRequested()

    function openRoute(name) { root.route = name; }
    function openLogin() { root.route = "login"; }
    function openRegister() { root.route = "register"; }
    function openForgotPassword() { root.route = "forgotPassword"; }
    function openResetPassword(token) {
        root.resetToken = token || "";
        root.route = "resetPassword";
    }
    function openVerifyEmail(token) {
        root.verifyToken = token || "";
        root.route = "verifyEmail";
    }
    function openGuestSetup(token) {
        root.guestToken = token || "";
        root.route = "guestSetup";
    }
    function openDeviceAuthorization(code) {
        root.deviceCode = code || "";
        root.route = "device";
    }
    function openOAuthConsent(clientId, requestUri) {
        root.oauthClientId = clientId || "";
        root.oauthRequestUri = requestUri || "";
        root.route = "oauthConsent";
    }
    function openServerSetup() { root.route = "server"; }
    function focusInitial() { if (root.currentPage) root.currentPage.focusInitial(); }

    // An error belongs to the page it appeared on.
    onRouteChanged: if (root.auth && typeof root.auth.clearError === "function") root.auth.clearError()

    // The downloads can lie over the sign-in, which stays loaded.
    onVisibleChanged: if (root.visible) root.focusInitial()

    function configure(item) {
        if (!item) return;
        if ("auth" in item) item.auth = root.auth;
        if (root.currentRoute === "resetPassword" && "token" in item) item.token = root.resetToken;
        if (root.currentRoute === "verifyEmail" && "token" in item) item.token = root.verifyToken;
        if (root.currentRoute === "guestSetup" && "token" in item) item.token = root.guestToken;
        if (root.currentRoute === "device" && "initialUserCode" in item) item.initialUserCode = root.deviceCode;
        if (root.currentRoute === "oauthConsent") {
            if ("clientId" in item) item.clientId = root.oauthClientId;
            if ("requestUri" in item) item.requestUri = root.oauthRequestUri;
        }
        if (root.currentRoute === "login" && "serverUrl" in item) {
            item.serverUrl = root.auth && root.auth.serverUrl ? root.auth.serverUrl : "";
        }
        if (root.currentRoute === "server" && "initialUrl" in item) {
            item.initialUrl = root.auth && root.auth.serverUrl ? root.auth.serverUrl : "";
        }
    }

    Connections {
        target: root.auth
        ignoreUnknownSignals: true
        function onAuthenticatedChanged() {
            if (root.auth && root.auth.authenticated) root.authenticated();
        }
        function onServerUrlChanged() {
            if (root.currentRoute === "login" && pageLoader.item && "serverUrl" in pageLoader.item) {
                pageLoader.item.serverUrl = root.auth && root.auth.serverUrl ? root.auth.serverUrl : "";
            }
        }
    }

    Component.onCompleted: {
        if (root.auth && root.auth.initialized === false && typeof root.auth.initialize === "function") {
            root.auth.initialize();
        }
    }

    Loader {
        id: pageLoader
        anchors.fill: parent
        sourceComponent: {
            if (root.auth && root.auth.initializing === true) return loadingComponent;
            if (root.currentRoute === "server") return serverComponent;
            if (root.currentRoute === "verifyEmail") return verifyComponent;
            if (root.currentRoute === "resetPassword") return resetComponent;
            if (root.currentRoute === "guestSetup") return guestComponent;
            if (root.currentRoute === "oauthConsent") return oauthComponent;
            if (root.currentRoute === "device") return deviceComponent;
            if (root.auth && root.auth.authenticated === true) {
                return root.auth.awaitsVerification === true ? gateComponent : signedInComponent;
            }
            if (root.currentRoute === "register") return registerComponent;
            if (root.currentRoute === "forgotPassword") return forgotComponent;
            return loginComponent;
        }
        onLoaded: {
            root.configure(item);
            root.focusInitial();
        }
    }

    Component {
        id: loadingComponent
        AuthPage {
            anchors.fill: parent
            title: "Opening Bånder"
            subtitle: "Restoring your session…"
            contentItem: Column {
                spacing: 12
                AuthAlert {
                    tone: "notice"
                    text: "Loading…"
                }
            }
        }
    }

    Component {
        id: signedInComponent
        AuthPage {
            id: signedInPage
            property var auth: null
            anchors.fill: parent
            title: signedInPage.auth && signedInPage.auth.name
                   ? "Signed in as " + signedInPage.auth.name : "Signed in"
            subtitle: signedInPage.auth && signedInPage.auth.email ? signedInPage.auth.email
                      : "Your Bånder session is active."
            contentItem: Column {
                spacing: 12
                AuthAlert {
                    tone: "success"
                    text: "You are signed in to Bånder."
                }
                DesktopText {
                    width: parent.width
                    visible: signedInPage.auth && signedInPage.auth.guest === true
                    text: "Guest account"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
                DesktopText {
                    width: parent.width
                    visible: signedInPage.auth && signedInPage.auth.isSuperAdmin === true
                    text: "Super admin"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
                AuthButton {
                    objectName: "signedInContinueButton"
                    text: "Continue"
                    onClicked: root.continueRequested()
                }
                AuthButton {
                    objectName: "signedInLogoutButton"
                    text: "Log out"
                    primary: false
                    onClicked: if (signedInPage.auth) signedInPage.auth.logout()
                }
            }
        }
    }

    Component {
        id: serverComponent
        ServerSetupScreen {
            anchors.fill: parent
            onSaved: root.route = ""
        }
    }

    Component {
        id: loginComponent
        LoginScreen {
            anchors.fill: parent
            onRegisterRequested: root.openRegister()
            onForgotPasswordRequested: root.openForgotPassword()
            onChangeServerRequested: root.openServerSetup()
            onDownloadsRequested: root.downloadsRequested()
        }
    }

    Component {
        id: registerComponent
        RegisterScreen {
            anchors.fill: parent
            onLoginRequested: root.openLogin()
        }
    }

    Component {
        id: forgotComponent
        ForgotPasswordScreen {
            anchors.fill: parent
            onLoginRequested: root.openLogin()
        }
    }

    Component {
        id: resetComponent
        ResetPasswordScreen {
            anchors.fill: parent
            onLoginRequested: root.openLogin()
            onForgotPasswordRequested: root.openForgotPassword()
        }
    }

    Component {
        id: verifyComponent
        VerifyEmailScreen {
            anchors.fill: parent
            onLoginRequested: root.openLogin()
            onContinueRequested: root.continueRequested()
        }
    }

    Component {
        id: gateComponent
        VerificationGateScreen {
            anchors.fill: parent
            onChangeEmailRequested: root.changeEmailRequested()
        }
    }

    Component {
        id: guestComponent
        GuestSetupScreen {
            anchors.fill: parent
            onLoginRequested: root.openLogin()
        }
    }

    Component {
        id: oauthComponent
        OAuthConsentScreen {
            anchors.fill: parent
            onDoneRequested: root.route = ""
        }
    }

    Component {
        id: deviceComponent
        DeviceAuthorizationScreen {
            anchors.fill: parent
            onDoneRequested: root.route = ""
        }
    }
}
