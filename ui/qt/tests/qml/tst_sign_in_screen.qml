import QtQuick
import QtTest
import Baander.Theme
import Baander.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "SignInScreen"
    when: windowShown
    width: 1920
    height: 1080

    ScreenReader { id: reader }

    Component {
        id: screenComponent
        SignInScreen {
            width: 1920
            height: 1080
            uiMode: null
        }
    }

    Component {
        id: spyComponent
        SignalSpy {}
    }

    Component {
        id: uiModeComponent
        QtObject {
            property int switchDesktopCalls: 0
            function switchToDesktop() { switchDesktopCalls += 1; }
        }
    }

    function open(properties) {
        const screen = createTemporaryObject(screenComponent, testCase.Window.window.contentItem, properties);
        screen.focusInitial();
        waitForRendering(screen);
        return screen;
    }

    function waiting(extra) {
        return Object.assign({ signInState: "waiting", userCode: "HRBR-4821", verificationUri: "https://music.baander.app/device",
            qrMatrix: [[false, false, false], [false, true, false], [false, false, false]] }, extra || {});
    }

    function spy(screen, name) {
        return createTemporaryObject(spyComponent, testCase, { target: screen, signalName: name });
    }

    function test_the_code_stands_beside_its_qr_code() {
        const screen = open(waiting({ noticeMessage: "The sign-in request was denied. Showing a new code." }));
        compare(screen.headingText.text, "Sign in on your phone");
        compare(screen.instructionText.text, "Scan the code, or open music.baander.app/device in a browser where you are signed in, and type:");
        compare(screen.codeText.text, "HRBR-4821");
        compare(screen.noticeText.text, "The sign-in request was denied. Showing a new code.");
        verify(screen.qrView.visible);
        compare(reader.read(screen.qrView).role, "Graphic");
        verify(screen.codeText.mapToItem(screen, screen.codeText.width, 0).x < screen.qrView.mapToItem(screen, 0, 0).x);
        // The one dark module is in the middle.
        const place = screen.qrView.mapToItem(screen, 0, 0);
        const picture = grabImage(screen);
        compare(picture.pixel(place.x + 246, place.y + 246), "#000000");
        compare(picture.pixel(place.x + 100, place.y + 246), "#ffffff");
        verify(!screen.retryButton.visible && !screen.addMemberButton.visible);
    }

    function test_cancel_has_the_focus_and_back_does_the_same() {
        const screen = open(waiting()), cancelled = spy(screen, "cancelled");
        verify(screen.cancelButton.activeFocus);
        keyClick(Qt.Key_Return);
        keyClick(Qt.Key_Escape);
        compare(cancelled.count, 2);
    }

    function test_a_member_who_approves_again_is_named() {
        const screen = open(waiting({ memberName: "Grethe" }));
        compare(screen.instructionText.text,
            "Grethe has to approve this TV again. Scan the code, or open music.baander.app/device in a browser where Grethe is signed in, and type:");
    }

    function test_while_the_server_makes_a_code_none_is_shown() {
        const screen = open({ signInState: "requesting" });
        compare(screen.instructionText.text, "Your server is making a code…");
        verify(!screen.codeText.visible && !screen.qrView.visible);
        verify(screen.cancelButton.activeFocus);
    }

    function test_the_way_out_gets_the_focus_when_it_is_stuck_data() {
        return [
            { tag: "unreachable", state: "serverUnreachable", heading: "Your server cannot be reached", signal: "retryRequested", text: "Try again" },
            { tag: "failed", state: "failed", heading: "The sign-in did not work", signal: "retryRequested", text: "Try again" },
            { tag: "mismatch", state: "mismatch", heading: "Another account has approved", signal: "addMemberRequested", text: "Add Ben as a new member" }
        ];
    }

    function test_the_way_out_gets_the_focus_when_it_is_stuck(data) {
        const screen = open(waiting({ memberName: "Grethe", mismatchDisplayName: "Ben", errorMessage: "The server refused the sign-in request." }));
        const asked = spy(screen, data.signal);
        screen.signInState = data.state;
        compare(screen.headingText.text, data.heading);
        const button = data.state === "mismatch" ? screen.addMemberButton : screen.retryButton;
        tryVerify(() => button.activeFocus);
        tryVerify(() => screen.cancelButton.x >= button.width, 1000, "the buttons have their places");
        compare(button.text, data.text);
        if (data.state === "failed") compare(screen.instructionText.text, "The server refused the sign-in request.");
        if (data.state === "mismatch") compare(screen.instructionText.text, "Ben has approved this TV instead of Grethe.");
        keyClick(Qt.Key_Return);
        compare(asked.count, 1);
        keyClick(Qt.Key_Right);
        verify(screen.cancelButton.activeFocus);

        screen.signInState = "waiting";
        tryVerify(() => screen.cancelButton.activeFocus);
        button.forceActiveFocus();
        screen.signInState = data.state;
        tryVerify(() => button.activeFocus);
        screen.signInState = "waiting";
        tryVerify(() => screen.cancelButton.activeFocus, 1000, "the button that had the focus has gone");
    }

    function test_the_way_to_the_desktop_mode() {
        const uiMode = createTemporaryObject(uiModeComponent, testCase);
        const screen = open(waiting({ uiMode: uiMode }));
        verify(!screen.switchToDesktopButton.visible, "a TV has no keyboard to come back with");
        screen.offersDesktopMode = true;
        keyClick(Qt.Key_Return);
        compare(uiMode.switchDesktopCalls, 0);
        const button = screen.switchToDesktopButton;
        const place = button.mapToItem(screen, 0, 0);
        verify(place.y > 0 && place.y + button.height <= screen.height - Theme.safeArea.vertical);
        keyClick(Qt.Key_Right);
        verify(button.activeFocus);
        keyClick(Qt.Key_Return);
        compare(uiMode.switchDesktopCalls, 1);
    }

    function test_long_names_and_messages_stay_on_the_page() {
        const name = "Alexandrine Charlotte Tordenskjoldsgaardsen-Frederiksdatter";
        const screen = open({ signInState: "mismatch", memberName: name, mismatchDisplayName: name, offersDesktopMode: true,
            noticeMessage: "The sign-in request was denied. ".repeat(12) });
        for (const item of [screen.headingText, screen.instructionText, screen.noticeText, screen.addMemberButton, screen.switchToDesktopButton]) {
            const box = item.mapToItem(screen, 0, 0, item.width, item.height);
            verify(box.x >= Theme.safeArea.horizontal && box.right <= 1920 - Theme.safeArea.horizontal, item);
            verify(box.y >= Theme.safeArea.vertical && box.bottom <= 1080 - Theme.safeArea.vertical, item);
        }
    }
}
