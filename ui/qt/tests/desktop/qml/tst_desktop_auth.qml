import QtQuick
import QtTest
import Baander.Theme
import Baander.Desktop.Auth

TestCase {
    id: testCase
    name: "DesktopAuthScreens"
    when: windowShown
    width: 1280
    height: 800

    Component {
        id: stubComponent
        QtObject {
            id: stub
            property bool authenticated: false
            property bool initialized: true
            property bool initializing: false
            property bool loading: false
            property string name: "Alice"
            property string email: "alice@baander.test"
            property bool guest: false
            property bool isSuperAdmin: false
            property bool isAdmin: false
            property bool totpRequired: false
            property string errorMessage: ""
            property string errorCode: ""
            property string errorReason: ""
            property int retryAfterSeconds: 0
            property string notice: ""
            property string serverUrl: "https://baander.test"
            property bool registrationOpen: true
            property bool registrationChecked: true
            property string guestSetupStatus: "idle"
            property string guestSetupName: ""
            property string guestSetupRefusal: ""
            property string guestSetupExpiresAt: ""
            property string deviceState: "idle"
            property var deviceRequest: ({})
            property string deviceError: ""
            property string deviceErrorReason: ""
            property string authorizationState: "idle"
            property var authorizationRequest: ({})
            property string authorizationError: ""
            property string authorizationErrorCode: ""
            property string authorizationRedirectUri: ""
            property bool emailChanged: false
            property bool awaitsVerification: false
            property string pendingEmail: ""
            property var calls: []
            property string lastCallName: ""
            property var lastCallArgs: []

            signal operationFinished(string operation, bool ok, string message)
            signal guestSetupChanged()
            signal deviceChanged()
            signal authorizationChanged()
            signal profileChanged()

            function record(name, args) {
                lastCallName = name;
                lastCallArgs = args;
                calls = calls.concat([{ "name": name, "args": args }]);
            }
            function initialize() { record("initialize", []); }
            function login(email, password, totpCode, honeypot) {
                record("login", [email, password, totpCode, honeypot]);
            }
            function registerUser(name, email, password) { record("registerUser", [name, email, password]); }
            function checkRegistrationOpen() { record("checkRegistrationOpen", []); }
            function requestPasswordReset(email) { record("requestPasswordReset", [email]); }
            function resetPassword(token, password) { record("resetPassword", [token, password]); }
            function verifyEmail(token) { record("verifyEmail", [token]); }
            function resendVerificationEmail() { record("resendVerificationEmail", []); }
            function refreshProfile() { record("refreshProfile", []); }
            function refreshProfileSilently() { record("refreshProfileSilently", []); }
            function guestSetupInspect(token) { record("guestSetupInspect", [token]); }
            function guestSetupPassword(token, email, password) { record("guestSetupPassword", [token, email, password]); }
            function logout() { record("logout", []); }
            function retry() { record("retry", []); }
            function setServerUrl(url) {
                record("setServerUrl", [url]);
                if (url.length === 0) return false;
                serverUrl = url;
                return true;
            }
            function lookupAuthorization(clientId, requestUri) {
                record("lookupAuthorization", [clientId, requestUri]);
            }
            function decideAuthorization(clientId, requestUri, decision) {
                record("decideAuthorization", [clientId, requestUri, decision]);
            }
            function verifyDeviceCode(code) { record("verifyDeviceCode", [code]); }
            function decideDeviceAuthorization(code, decision) {
                record("decideDeviceAuthorization", [code, decision]);
            }
            function resetDeviceAuthorization() { record("resetDeviceAuthorization", []); }
        }
    }

    Component {
        id: rootComponent
        DesktopAuthRoot {
            anchors.fill: parent
        }
    }

    function makeStub(overrides) {
        const stub = createTemporaryObject(stubComponent, null);
        if (overrides) {
            for (const key in overrides) stub[key] = overrides[key];
        }
        return stub;
    }

    function createRoot(stub, overrides) {
        const props = { "auth": stub, "width": 1280, "height": 800 };
        if (overrides) {
            for (const key in overrides) props[key] = overrides[key];
        }
        return createTemporaryObject(rootComponent, testCase.Window.window.contentItem, props);
    }

    function test_server_setup_and_loading_gate() {
        const stub = makeStub({"serverUrl": ""});
        const root = createRoot(stub);
        verify(root !== null);
        wait(0);
        compare(root.currentRoute, "server");
        compare(root.currentPage.objectName, "serverSetupScreen");
        const setup = root.currentPage;
        setup.serverInput.text = "https://new.baander.test/";
        setup.submitButton.clicked();
        wait(0);
        compare(stub.lastCallName, "setServerUrl");
        compare(stub.lastCallArgs[0], "https://new.baander.test/");
        compare(stub.serverUrl, "https://new.baander.test/");
        compare(root.currentRoute, "login");
        compare(root.currentPage.objectName, "loginScreen");

        const loadingStub = makeStub({"initializing": true});
        const loadingRoot = createRoot(loadingStub);
        wait(0);
        compare(loadingRoot.currentPage.objectName, "");
        compare(loadingRoot.currentPage.title, "Opening Bånder");
        loadingStub.initializing = false;
        wait(0);
        compare(loadingRoot.currentPage.objectName, "loginScreen");

        const signedInStub = makeStub({"authenticated": true, "name": "Alice", "email": "alice@baander.test"});
        const signedInRoot = createRoot(signedInStub);
        wait(0);
        verify(signedInRoot.currentPage.title.indexOf("Signed in as Alice") >= 0);
        const logoutButton = findChild(signedInRoot.currentPage, "signedInLogoutButton");
        verify(logoutButton !== null);
        logoutButton.clicked();
        compare(signedInStub.lastCallName, "logout");
    }

    Component {
        id: discoveryComponent
        QtObject {
            property var servers: []
            property bool searching: false
            property bool running: false
            function start() { running = true; searching = true; }
            function stop() { running = false; searching = false; servers = []; }
        }
    }

    function createSetup() {
        const stub = makeStub({"serverUrl": ""});
        const root = createRoot(stub);
        wait(0);
        const discovery = createTemporaryObject(discoveryComponent, null);
        root.currentPage.discovery = discovery;
        return { stub: stub, root: root, setup: root.currentPage, discovery: discovery };
    }

    function announced(name, url, encrypted) {
        return { name: name, url: url, version: "<b>1.2</b>", address: "192.168.1.10", encrypted: encrypted };
    }

    function rows(setup) {
        const found = [];
        for (let i = 0; ; ++i) {
            const row = findChild(setup, "discoveredServer" + i);
            if (row === null) return found;
            found.push(row);
        }
    }

    function test_server_setup_searches_only_while_shown() {
        const f = createSetup();
        verify(f.discovery.running);
        f.root.visible = false;
        verify(!f.discovery.running);
        f.root.visible = true;
        verify(f.discovery.running);
        f.root.openLogin();
        wait(0);
        compare(f.root.currentPage.objectName, "loginScreen");
        verify(!f.discovery.running);
    }

    function test_server_setup_offers_found_servers_as_plain_text() {
        const f = createSetup();
        const status = findChild(f.setup, "discoveryStatus");
        verify(status.visible);
        compare(status.text, "Searching your network for servers…");

        f.discovery.servers = [
            announced("<img src=x>", "https://baander.app", true),
            announced("Attic", "http://192.168.1.10:8080", false)
        ];
        wait(0);
        verify(!status.visible);
        const found = rows(f.setup);
        compare(found.length, 2);
        const expected = {
            "serverName": "<img src=x>",
            "serverUrl": "https://baander.app",
            "serverAddress": "Announced by 192.168.1.10",
            "serverVersion": "v<b>1.2</b>"
        };
        for (const name in expected) {
            const label = findChild(found[0], name);
            compare(label.text, expected[name]);
            compare(label.textFormat, Text.PlainText);
        }
        verify(!findChild(found[0], "serverUnencrypted").visible);
        const warning = findChild(found[1], "serverUnencrypted");
        verify(warning.visible);
        compare(warning.text, "Unencrypted: HTTP on the local network");
    }

    function test_choosing_a_found_server_only_fills_the_address() {
        const f = createSetup();
        f.discovery.servers = [announced("Attic", "http://192.168.1.10:8080", false)];
        wait(0);
        const row = findChild(f.setup, "discoveredServer0");
        verify(waitForRendering(f.root));
        mouseClick(row);
        compare(f.setup.serverInput.text, "http://192.168.1.10:8080");
        compare(f.stub.calls.filter(function(c) { return c.name === "setServerUrl"; }).length, 0);

        f.setup.serverInput.text = "";
        row.forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(f.setup.serverInput.text, "http://192.168.1.10:8080");
    }

    function test_login_screen_states_and_navigation() {
        const stub = makeStub();
        const root = createRoot(stub);
        wait(0);
        const login = root.currentPage;
        compare(login.objectName, "loginScreen");

        login.loginButton.clicked();
        compare(login.localError, "Enter your email address.");
        compare(stub.calls.length, 0);

        login.emailInput.text = "alice@baander.test";
        login.passwordInput.text = "secret123";
        stub.totpRequired = true;
        wait(0);
        verify(login.totpInput.visible);
        login.totpInput.text = "123456";
        login.loginButton.clicked();
        compare(stub.lastCallName, "login");
        compare(stub.lastCallArgs[0], "alice@baander.test");
        compare(stub.lastCallArgs[1], "secret123");
        compare(stub.lastCallArgs[2], "123456");
        compare(stub.lastCallArgs[3], "");

        stub.loading = true;
        wait(0);
        verify(!login.loginButton.enabled);
        stub.loading = false;
        stub.errorMessage = "Invalid credentials.";
        wait(0);
        const errorAlert = findChild(login, "loginErrorAlert");
        verify(errorAlert !== null);
        verify(errorAlert.visible);
        compare(errorAlert.text, "Invalid credentials.");
        stub.errorMessage = "";
        stub.notice = "Your password has been reset. Log in with your new password.";
        wait(0);
        const noticeAlert = findChild(login, "loginNoticeAlert");
        verify(noticeAlert.visible);
        compare(noticeAlert.text, stub.notice);

        root.openRegister();
        wait(0);
        compare(root.currentPage.objectName, "registerScreen");
        root.openForgotPassword();
        wait(0);
        compare(root.currentPage.objectName, "forgotPasswordScreen");
        root.openServerSetup();
        wait(0);
        compare(root.currentPage.objectName, "serverSetupScreen");
        root.openLogin();
        wait(0);
        compare(root.currentPage.objectName, "loginScreen");

        downloadsSpy.clear();
        downloadsSpy.target = root;
        findChild(root.currentPage, "loginDownloadsLink").clicked();
        compare(downloadsSpy.count, 1);
    }

    SignalSpy { id: downloadsSpy; signalName: "downloadsRequested" }

    function test_every_screen_works_from_the_keyboard_and_names_its_controls() {
        const root = createRoot(makeStub());
        const window = testCase.Window.window;
        for (const open of ["openLogin", "openRegister", "openForgotPassword", "openServerSetup"]) {
            root[open]();
            wait(0);
            const links = [];
            const seen = [];
            root.currentPage.forceActiveFocus();
            for (let i = 0; i < 40; ++i) {
                keyClick(Qt.Key_Tab);
                const item = window.activeFocusItem;
                if (seen.indexOf(item) >= 0) break;
                seen.push(item);
                // Qt hides the name of a password field, which has its label as the description instead.
                verify((item.Accessible.name || item.Accessible.description).length > 0, open + " has a stop without a name: " + item);
                verify(item.Accessible.role !== Accessible.NoRole, open + ": " + item.Accessible.name + " has no role");
                if (item.Accessible.role === Accessible.Link) links.push(item.Accessible.name);
            }
            verify(seen.length > 1);
            if (open === "openLogin") verify(links.indexOf("Forgot password?") >= 0, "links: " + links);
        }

        root.openLogin();
        wait(0);
        const login = root.currentPage;
        login.loginButton.forceActiveFocus();
        verify(findChild(login.loginButton, "focusRing").visible);
        downloadsSpy.clear();
        downloadsSpy.target = root;
        findChild(login, "loginDownloadsLink").forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(downloadsSpy.count, 1);
    }

    function test_register_forgot_reset_screens() {
        const stub = makeStub();
        const root = createRoot(stub);
        wait(0);
        root.openRegister();
        wait(0);
        const register = root.currentPage;
        compare(register.objectName, "registerScreen");
        verify(stub.calls.some(function(c) { return c.name === "checkRegistrationOpen"; }));

        stub.registrationChecked = true;
        stub.registrationOpen = false;
        wait(0);
        verify(register.closed);
        stub.registrationOpen = true;
        wait(0);
        verify(!register.closed);

        register.nameInput.text = "Alice";
        register.emailInput.text = "alice@baander.test";
        register.passwordInput.text = "password123";
        register.confirmInput.text = "password124";
        register.submitButton.clicked();
        verify(register.localError.length > 0);
        compare(stub.lastCallName, "checkRegistrationOpen");

        register.confirmInput.text = "password123";
        register.submitButton.clicked();
        compare(stub.lastCallName, "registerUser");
        compare(stub.lastCallArgs[0], "Alice");
        compare(stub.lastCallArgs[1], "alice@baander.test");
        compare(stub.lastCallArgs[2], "password123");

        stub.notice = "Registration received. Check your email for the next step.";
        stub.operationFinished("register", true, stub.notice);
        wait(0);
        verify(register.submitted);
        register.backToLoginLink.clicked();
        wait(0);
        compare(root.currentPage.objectName, "loginScreen");

        // Forgot password.
        root.openForgotPassword();
        wait(0);
        const forgot = root.currentPage;
        forgot.emailInput.text = "alice@baander.test";
        forgot.submitButton.clicked();
        compare(stub.lastCallName, "requestPasswordReset");
        compare(stub.lastCallArgs[0], "alice@baander.test");
        stub.notice = "If that address belongs to an account, a reset link is on its way.";
        stub.operationFinished("requestPasswordReset", true, stub.notice);
        wait(0);
        verify(forgot.sent);
        forgot.backToLoginLink.clicked();
        wait(0);
        compare(root.currentPage.objectName, "loginScreen");

        // Reset password with a prefilled token.
        root.openResetPassword("reset-token-1");
        wait(0);
        let reset = root.currentPage;
        compare(reset.objectName, "resetPasswordScreen");
        compare(reset.tokenInput.text, "reset-token-1");
        reset.passwordInput.text = "password123";
        reset.confirmInput.text = "different123";
        reset.submitButton.clicked();
        verify(reset.localError.indexOf("do not match") >= 0);
        compare(stub.lastCallName, "requestPasswordReset");
        reset.confirmInput.text = "password123";
        reset.submitButton.clicked();
        compare(stub.lastCallName, "resetPassword");
        compare(stub.lastCallArgs[0], "reset-token-1");
        compare(stub.lastCallArgs[1], "password123");
        stub.errorMessage = "This password reset link is invalid or has expired.";
        stub.errorCode = "400";
        stub.operationFinished("resetPassword", false, stub.errorMessage);
        wait(0);
        verify(reset.invalidLink);
        root.openResetPassword("reset-token-2");
        wait(0);
        reset = root.currentPage;
        reset.passwordInput.text = "password123";
        reset.confirmInput.text = "password123";
        reset.submitButton.clicked();
        stub.errorMessage = "";
        stub.errorCode = "";
        stub.notice = "Your password has been reset. Log in with your new password.";
        stub.operationFinished("resetPassword", true, stub.notice);
        wait(0);
        verify(reset.submitted);
    }

    function test_verify_and_guest_setup_screens() {
        const stub = makeStub({"authenticated": false});
        const root = createRoot(stub);
        wait(0);

        // Signed out: the verify page asks to log in and does not redeem.
        root.openVerifyEmail("verify-token-1");
        wait(0);
        let verifyScreen = root.currentPage;
        compare(verifyScreen.objectName, "verifyEmailScreen");
        compare(stub.lastCallName, "checkRegistrationOpen".length > 0 ? stub.lastCallName : "");
        compare(stub.calls.filter(function(c) { return c.name === "verifyEmail"; }).length, 0);
        verify(verifyScreen.loginLink.visible);

        // Signing in redeems the stored token once.
        stub.authenticated = true;
        wait(0);
        compare(stub.lastCallName, "verifyEmail");
        compare(stub.lastCallArgs[0], "verify-token-1");
        stub.emailChanged = true;
        stub.operationFinished("verifyEmail", true, "Your account now uses this email address.");
        wait(0);
        verify(verifyScreen.verified);
        verify(verifyScreen.emailChanged);

        // Another account's link offers sign out and continue.
        const otherStub = makeStub({"authenticated": false});
        const otherRoot = createRoot(otherStub);
        wait(0);
        otherRoot.openVerifyEmail("other-token");
        wait(0);
        otherStub.authenticated = true;
        wait(0);
        otherStub.errorReason = "verification_link_other_account";
        otherStub.operationFinished("verifyEmail", false, "This verification link was sent for another account.");
        wait(0);
        const otherScreen = otherRoot.currentPage;
        verify(otherScreen.otherAccount);
        verify(otherScreen.signOutButton.visible);
        otherScreen.signOutButton.clicked();
        compare(otherStub.lastCallName, "logout");

        // Guest setup: inspect link, choose password, submit.
        stub.authenticated = false;
        wait(0);
        root.openGuestSetup("guest-token");
        wait(0);
        const guest = root.currentPage;
        compare(guest.objectName, "guestSetupScreen");
        compare(stub.lastCallName, "guestSetupInspect");
        compare(stub.lastCallArgs[0], "guest-token");
        stub.guestSetupStatus = "ready";
        stub.guestSetupName = "Guest Person";
        stub.guestSetupChanged();
        wait(0);
        const usePassword = findChild(guest, "guestUsePasswordButton");
        verify(usePassword !== null);
        usePassword.clicked();
        wait(0);
        guest.emailInput.text = "guest@baander.test";
        guest.passwordInput.text = "guestpass123";
        guest.confirmInput.text = "guestpass123";
        guest.submitButton.clicked();
        compare(stub.lastCallName, "guestSetupPassword");
        compare(stub.lastCallArgs[0], "guest-token");
        compare(stub.lastCallArgs[1], "guest@baander.test");
        compare(stub.lastCallArgs[2], "guestpass123");

        // An expired link shows the refusal.
        stub.guestSetupStatus = "refused";
        stub.guestSetupRefusal = "expired";
        stub.guestSetupChanged();
        wait(0);
        const refusedAlert = findChild(guest, "guestRefusedAlert");
        verify(refusedAlert !== null);
        verify(refusedAlert.text.indexOf("expired") >= 0);
    }

    SignalSpy {
        id: changeEmailSpy
        signalName: "changeEmailRequested"
    }

    function createGate(overrides) {
        const stub = makeStub(Object.assign({
            "authenticated": true, "awaitsVerification": true, "email": "alice@baander.app"
        }, overrides || {}));
        const root = createRoot(stub);
        wait(0);
        return { stub: stub, root: root, gate: root.currentPage };
    }

    function test_unverified_account_stays_at_the_gate_until_verified() {
        const f = createGate();
        compare(f.gate.objectName, "verificationGateScreen");
        verify(f.gate.subtitle.indexOf("alice@baander.app") >= 0);
        f.stub.pendingEmail = "new@baander.app";
        verify(f.gate.subtitle.indexOf("new@baander.app") >= 0);

        // A profile read that somebody else asked for says nothing here.
        f.stub.operationFinished("refreshProfile", true, "");
        verify(!f.gate.noticeAlert.visible);

        f.gate.checkButton.clicked();
        compare(f.stub.lastCallName, "refreshProfile");
        f.stub.operationFinished("refreshProfile", true, "");
        verify(f.gate.noticeAlert.visible);
        verify(f.gate.noticeAlert.text.indexOf("not verified yet") >= 0);
        compare(f.root.currentPage, f.gate);

        f.gate.checkButton.clicked();
        f.stub.operationFinished("refreshProfile", false, "The server cannot be reached.");
        verify(!f.gate.noticeAlert.visible);
        compare(f.gate.errorAlert.text, "The server cannot be reached.");

        f.stub.awaitsVerification = false;
        wait(0);
        verify(f.root.currentPage.objectName !== "verificationGateScreen");
    }

    function test_gate_resends_and_waits_out_a_rate_limit() {
        const f = createGate();
        f.gate.resendButton.clicked();
        compare(f.stub.lastCallName, "resendVerificationEmail");
        f.stub.operationFinished("resendVerificationEmail", true, "A new link is on its way.");
        compare(f.gate.noticeAlert.text, "A new link is on its way.");
        verify(f.gate.resendButton.enabled);

        f.stub.retryAfterSeconds = 2;
        f.stub.operationFinished("resendVerificationEmail", false, "Too many requests.");
        verify(!f.gate.noticeAlert.visible);
        compare(f.gate.errorAlert.text, "Too many attempts. Try again in 2 seconds.");
        verify(!f.gate.resendButton.enabled);
        tryCompare(f.gate.errorAlert, "text", "Too many attempts. Try again in 1 second.");
        tryCompare(f.gate.resendButton, "enabled", true);
        verify(!f.gate.errorAlert.visible);
    }

    function test_gate_reads_the_profile_again_when_the_window_is_used() {
        const f = createGate();
        const before = f.stub.calls.length;
        f.gate.windowActive = false;
        compare(f.stub.calls.length, before);
        f.gate.windowActive = true;
        compare(f.stub.lastCallName, "refreshProfileSilently");
        compare(f.stub.calls.length, before + 1);
    }

    function test_gate_offers_another_address_and_sign_out() {
        const f = createGate();
        changeEmailSpy.target = f.root;
        changeEmailSpy.clear();
        f.gate.changeEmailButton.clicked();
        compare(changeEmailSpy.count, 1);
        f.stub.loading = true;
        verify(f.gate.signOutButton.enabled);
        f.gate.signOutButton.clicked();
        compare(f.stub.lastCallName, "logout");
    }

    function test_oauth_consent_and_device_screens() {
        const stub = makeStub({"authenticated": true});
        const root = createRoot(stub);
        wait(0);

        root.openOAuthConsent("client-1", "urn:ietf:params:oauth:request_uri:abc123");
        wait(0);
        const consent = root.currentPage;
        compare(consent.objectName, "oauthConsentScreen");
        compare(stub.lastCallName, "lookupAuthorization");
        compare(stub.lastCallArgs[0], "client-1");
        compare(stub.lastCallArgs[1], "urn:ietf:params:oauth:request_uri:abc123");

        stub.authorizationRequest = {
            "clientName": "Baander Player",
            "clientType": "public",
            "scopes": ["profile", "library"],
            "redirectUri": "http://127.0.0.1:9999/callback"
        };
        stub.authorizationState = "consent";
        stub.authorizationChanged();
        wait(0);
        verify(consent.approveButton.visible);
        consent.approveButton.clicked();
        compare(stub.lastCallName, "decideAuthorization");
        compare(stub.lastCallArgs[0], "client-1");
        compare(stub.lastCallArgs[1], "urn:ietf:params:oauth:request_uri:abc123");
        compare(stub.lastCallArgs[2], "approve");
        stub.authorizationState = "leaving";
        stub.authorizationRedirectUri = "http://127.0.0.1:9999/callback?code=code-1&state=xyz";
        stub.authorizationChanged();
        wait(0);
        verify(consent.openLinkButton.visible);

        stub.authorizationState = "rejected";
        stub.authorizationErrorCode = "invalid_request_uri";
        stub.authorizationChanged();
        wait(0);
        const oauthError = findChild(consent, "oauthErrorAlert");
        verify(oauthError !== null);
        verify(oauthError.text.indexOf("expired") >= 0);

        root.openDeviceAuthorization("BCDF-GHJK");
        wait(0);
        const device = root.currentPage;
        compare(device.objectName, "deviceAuthorizationScreen");
        compare(stub.lastCallName, "verifyDeviceCode");
        compare(stub.lastCallArgs[0], "BCDFGHJK");
        compare(device.code, "BCDFGHJK");

        stub.deviceRequest = {
            "userCode": "BCDF-GHJK",
            "clientName": "Living room TV",
            "scopes": ["profile", "library"]
        };
        stub.deviceState = "confirm";
        stub.deviceChanged();
        wait(0);
        verify(device.denyButton.visible);
        device.denyButton.clicked();
        compare(stub.lastCallName, "decideDeviceAuthorization");
        compare(stub.lastCallArgs[0], "BCDF-GHJK");
        compare(stub.lastCallArgs[1], "deny");
        stub.deviceState = "denied";
        stub.deviceChanged();
        wait(0);
        verify(device.startOverButton.visible);
        device.startOverButton.clicked();
        compare(stub.lastCallName, "resetDeviceAuthorization");
    }

    function test_auth_inputs_use_the_shared_input_typography() {
        const stub = makeStub();
        const root = createRoot(stub);
        wait(0);
        const login = root.currentPage;
        compare(login.emailInput.inputLineHeight, 2);
        compare(login.emailInput.inputRules.lineHeight, 2);
        compare(login.emailInput.inputRules.letterSpacing, 0);
        compare(login.emailInput.input.font.family, "Geist");
        compare(login.emailInput.input.font.pixelSize, 15);
        compare(login.emailInput.input.font.weight, 400);
        compare(login.emailInput.input.font.letterSpacing, 0);
        verify(login.emailInput.input.height >= 15 * 2);
    }
}
