import QtQuick
import QtTest
import Baander.Theme
import Baander.Screens

TestCase {
    id: testCase
    name: "SignInScreen"
    when: windowShown
    width: 1920
    height: 1080

    function create(properties) {
        return createTemporaryObject(screenComponent, testCase.Window.window.contentItem, properties);
    }

    Component {
        id: screenComponent

        SignInScreen {
            width: 1920
            height: 1080
        }
    }

    function activeFocusLeaves(item) {
        let count = 0;
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) count += activeFocusLeaves(children[i]);
        if (item.activeFocus === true && count === 0) count = 1;
        return count;
    }

    function visibleFocusRings(item) {
        let count = 0;
        if (item.focusRing !== undefined && item.focusRing !== null && item.focusRing.visible === true) count += 1;
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) count += visibleFocusRings(children[i]);
        return count;
    }

    function pressKey(key) {
        keyClick(key);
        wait(0);
    }

    function test_waiting_shows_server_code_uri_and_qr() {
        const screen = create({
            serverBaseUrl: "https://baander.app",
            signInState: "waiting",
            userCode: "BCDF-GHJK",
            verificationUri: "https://baander.app/device",
            verificationUriComplete: "https://baander.app/device?user_code=BCDF-GHJK",
            qrMatrix: [[true, false], [false, true]],
            noticeMessage: "The sign-in request was denied. Showing a new code."
        });
        verify(screen !== null);
        wait(0);

        compare(screen.serverUrlText.text, "https://baander.app");
        compare(screen.codeText.text, "BCDF-GHJK");
        compare(screen.verificationUriText.text, "https://baander.app/device");
        compare(screen.noticeText.text, "The sign-in request was denied. Showing a new code.");
        verify(screen.qrView.visible);
        compare(screen.qrView.matrix.length, 2);
        verify(screen.retryButton.visible === false);
        verify(screen.addMemberButton.visible === false);
    }

    function test_the_code_page_leads_back_to_the_desktop_mode() {
        const fakes = createTemporaryObject(uiModeComponent, testCase.Window.window.contentItem);
        const screen = create({ serverBaseUrl: "https://baander.app", signInState: "waiting", userCode: "BCDF-GHJK",
            verificationUri: "https://baander.app/device", qrMatrix: [[true, false], [false, true]], uiMode: fakes });
        const button = screen.switchToDesktopButton;
        screen.focusInitial();
        pressKey(Qt.Key_Right);
        verify(!button.visible && !button.activeFocus, "a page of the TV mode itself does not lead out of it");
        screen.offersDesktopMode = true;
        pressKey(Qt.Key_Return);
        compare(fakes.switchDesktopCalls, 0, "OK leaves the TV mode only on the button");

        verify(button.visible);
        const place = button.mapToItem(screen, 0, 0);
        verify(place.y > 0 && place.y + button.height <= screen.height - Theme.safeArea.vertical, "the button is on the page: " + place.y);
        pressKey(Qt.Key_Right);
        verify(button.activeFocus);
        pressKey(Qt.Key_Return);
        compare(fakes.switchDesktopCalls, 1);

        // The page opens again.
        screen.focusInitial();
        pressKey(Qt.Key_Return);
        compare(fakes.switchDesktopCalls, 1);
    }

    function test_unreachable_shows_error_and_retry() {
        const screen = create({
            serverBaseUrl: "https://baander.app",
            signInState: "serverUnreachable",
            errorMessage: "The server cannot be reached: Connection refused"
        });
        verify(screen !== null);
        let retries = 0;
        screen.retryRequested.connect(function() { retries += 1; });
        screen.focusInitial();
        wait(0);

        compare(screen.serverUrlText.text, "https://baander.app");
        compare(screen.headingText.text, "The server cannot be reached");
        compare(screen.instructionText.text, "Check the connection and try again. Retrying automatically.");
        verify(screen.retryButton.visible);
        verify(screen.switchToDesktopButton.visible);
        verify(!screen.addMemberButton.visible);
        verify(screen.retryButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);

        pressKey(Qt.Key_Return);
        compare(retries, 1);

        pressKey(Qt.Key_Right);
        verify(screen.switchToDesktopButton.activeFocus);
        pressKey(Qt.Key_Left);
        verify(screen.retryButton.activeFocus);
    }

    function test_mismatch_offers_to_add_the_approved_account() {
        const screen = create({
            serverBaseUrl: "https://baander.app",
            signInState: "mismatch",
            mismatchDisplayName: "Ben"
        });
        verify(screen !== null);
        let additions = 0;
        screen.addMemberRequested.connect(function() { additions += 1; });
        screen.focusInitial();
        wait(0);

        compare(screen.headingText.text, "A different account approved this sign-in");
        verify(screen.instructionText.text.indexOf("Ben") >= 0);
        verify(screen.addMemberButton.visible);
        compare(screen.addMemberButton.text, "Add Ben as a new member");
        verify(!screen.retryButton.visible);
        verify(screen.addMemberButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);

        pressKey(Qt.Key_Return);
        compare(additions, 1);
    }

    function test_failed_shows_error_and_retry() {
        const screen = create({
            serverBaseUrl: "https://baander.app",
            signInState: "failed",
            errorMessage: "The server refused the sign-in request."
        });
        verify(screen !== null);
        let retries = 0;
        screen.retryRequested.connect(function() { retries += 1; });
        screen.focusInitial();
        wait(0);

        compare(screen.headingText.text, "Sign-in could not start");
        compare(screen.instructionText.text, "The server refused the sign-in request.");
        verify(screen.retryButton.visible);
        verify(screen.switchToDesktopButton.visible);
        verify(screen.retryButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(retries, 1);

        const fakes = createTemporaryObject(uiModeComponent, testCase.Window.window.contentItem);
        screen.uiMode = fakes;
        pressKey(Qt.Key_Right);
        verify(screen.switchToDesktopButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(fakes.switchDesktopCalls, 1);
    }

    Component {
        id: uiModeComponent
        QtObject {
            property int switchDesktopCalls: 0
            function switchToDesktop() { switchDesktopCalls += 1 }
        }
    }
}
