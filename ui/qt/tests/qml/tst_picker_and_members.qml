import QtQuick
import QtTest
import Baander.Theme
import Baander.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "PickerAndMembers"
    when: windowShown
    width: 1920
    height: 1080

    ScreenReader { id: reader }

    Component {
        id: pickerComponent
        PickerScreen {
            width: 1920
            height: 1080
        }
    }

    Component {
        id: spyComponent
        SignalSpy {}
    }

    function open(properties) {
        const picker = createTemporaryObject(pickerComponent, testCase.Window.window.contentItem, properties);
        picker.open();
        waitForRendering(picker);
        return picker;
    }

    function spy(picker, name) {
        return createTemporaryObject(spyComponent, testCase, { target: picker, signalName: name });
    }

    function member(id, name, extra) {
        return Object.assign({ id: id, displayName: name, avatar: "", needsApproval: false, hasPin: false, isActive: false, lockedForSeconds: 0 }, extra || {});
    }

    function family() {
        return [member("a", "Grethe"), member("b", "Signe", { hasPin: true }), member("c", "Jonas", { needsApproval: true })];
    }

    function tile(picker, index) {
        return picker.memberRepeater.itemAt(index);
    }

    function rings(item) {
        let count = item.focusRing && item.focusRing.visible ? 1 : 0;
        for (const child of item.children || []) count += rings(child);
        return count;
    }

    function typePin(digits) {
        for (const digit of digits) keyClick(digit);
        keyClick(Qt.Key_Return);
    }

    function test_the_members_fill_the_screen_and_the_one_who_listens_has_the_focus() {
        const picker = open({ members: family(), activeMemberId: "b" });
        compare(picker.headingText.text, "Who’s listening?");
        verify(tile(picker, 1).activeFocus);
        compare(rings(picker), 1);
        compare([0, 1, 2].map(i => tile(picker, i).note), ["", "Listening", "Approve again"]);
        picker.activeMemberId = String(picker.members[0].id);
        compare([0, 1, 2].map(i => tile(picker, i).note), ["Listening", "PIN", "Approve again"]);
        picker.activeMemberId = String(picker.members[1].id);
        compare(reader.read(tile(picker, 1)).name, "Signe, Listening");
        compare(reader.read(tile(picker, 1)).role, "Button");
        // They stand in the middle.
        const left = tile(picker, 0).mapToItem(picker, 0, 0).x;
        const right = tile(picker, 2).mapToItem(picker, tile(picker, 2).width, 0).x;
        fuzzyCompare(left, picker.width - right, 1);
    }

    function test_the_arrows_go_where_they_point() {
        const picker = open({ members: family(), activeMemberId: "a" });
        keyClick(Qt.Key_Right);
        verify(tile(picker, 1).activeFocus);
        keyClick(Qt.Key_Right);
        keyClick(Qt.Key_Right);
        verify(tile(picker, 2).activeFocus, "the row ends there");
        keyClick(Qt.Key_Down);
        verify(picker.addMemberButton.activeFocus, "the button below it");
        keyClick(Qt.Key_Left);
        verify(picker.watchTogetherButton.activeFocus);
        keyClick(Qt.Key_Up);
        verify(tile(picker, 0).activeFocus || tile(picker, 1).activeFocus);
        compare(rings(picker), 1);
    }

    function test_a_member_without_a_pin_takes_one_press() {
        const picker = open({ members: family(), activeMemberId: "a" });
        const chosen = spy(picker, "memberChosen");
        keyClick(Qt.Key_Return);
        compare(chosen.count, 1);
        compare(chosen.signalArguments[0][0].id, "a");
        verify(!picker.waitText.visible);
        keyClick(Qt.Key_Return);
        compare(chosen.count, 1, "the change is under way");
        tryVerify(() => picker.waitText.visible, 2000);
        picker.finished(false, "The server cannot be reached.");
        verify(!picker.waitText.visible);
        compare(picker.problemText.text, "The server cannot be reached.");
        keyClick(Qt.Key_Return);
        compare(chosen.count, 2);
        verify(!picker.problemText.visible);
    }

    function test_a_pin_is_asked_for_and_comes_back_to_the_member() {
        const picker = open({ members: family(), activeMemberId: "b" });
        const chosen = spy(picker, "memberChosen"), submitted = spy(picker, "pinSubmitted");
        keyClick(Qt.Key_Return);
        verify(picker.pinEntry.visible);
        compare(picker.pinEntry.titleText.text, "PIN of Signe");
        verify(picker.pinEntry.keyboard.activeFocus);
        keyClick(Qt.Key_Escape);
        verify(!picker.pinEntry.visible);
        verify(tile(picker, 1).activeFocus);

        keyClick(Qt.Key_Return);
        typePin("0000");
        compare(submitted.signalArguments[0][0] + ":" + submitted.signalArguments[0][1], "b:0000");
        picker.pinRejected("That PIN is incorrect. 4 attempts left.", 4, 0);
        compare(picker.pinEntry.enteredPin, "", "what was typed goes with the refusal");
        compare(picker.pinEntry.errorText.text, "That PIN is incorrect. 4 attempts left.");
        verify(picker.pinEntry.keyboard.activeFocus);
        typePin("2468");
        compare(submitted.signalArguments[1][1], "2468");
        compare(chosen.count, 0);
        picker.pinAccepted();
        verify(!picker.pinEntry.visible);
        compare(chosen.signalArguments[0][0].id, "b");
    }

    function test_a_forgotten_pin_goes_with_an_approval_on_the_phone() {
        const picker = open({ members: family(), activeMemberId: "b" });
        const forgotten = spy(picker, "pinForgotten"), chosen = spy(picker, "memberChosen");
        keyClick(Qt.Key_Return);
        compare(picker.pinEntry.linkButton.text, "Forgot the PIN?");
        picker.pinEntry.linkButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(forgotten.signalArguments[0][0], "b");
        verify(picker.pinEntry.visible, "nothing is gone before the member has approved");
        picker.pinForgottenResult(false, "A different account approved the sign-in.");
        compare(picker.pinEntry.errorText.text, "A different account approved the sign-in.");
        picker.pinForgottenResult(true, "");
        verify(!picker.pinEntry.visible);
        verify(tile(picker, 1).activeFocus);
        compare(chosen.count, 0);
    }

    function test_a_member_who_has_to_approve_again_gets_a_code() {
        const picker = open({ members: family(), activeMemberId: "a", signInState: "waiting", userCode: "HRBR-4821",
            verificationUri: "https://music.baander.app/device", qrMatrix: [[true, false], [false, true]] });
        const asked = spy(picker, "reapprovalRequested"), cancelled = spy(picker, "signInCancelled");
        picker.focusMember(2);
        keyClick(Qt.Key_Return);
        compare(asked.signalArguments[0][0], "c");
        verify(picker.signInScreen.visible);
        verify(picker.signInScreen.instructionText.text.startsWith("Jonas has to approve this TV again."));
        verify(picker.signInScreen.cancelButton.activeFocus);
        keyClick(Qt.Key_Escape);
        compare(cancelled.count, 1, "the code is worth nothing from then on");
        verify(!picker.signInScreen.visible);
        verify(tile(picker, 2).activeFocus);

        keyClick(Qt.Key_Return);
        picker.members = [member("a", "Grethe"), member("b", "Signe", { hasPin: true }), member("c", "Jonas")];
        picker.welcome("c");
        verify(!picker.signInScreen.visible);
        tryVerify(() => tile(picker, 2).activeFocus);
    }

    function test_a_new_member_has_the_focus_after_the_sign_in() {
        const picker = open({ members: [member("a", "Grethe")], activeMemberId: "a" });
        picker.members = [member("a", "Grethe"), member("d", "Ola")];
        picker.welcome("d");
        picker.open();
        verify(tile(picker, 1).activeFocus);
        picker.open();
        verify(tile(picker, 0).activeFocus, "once");
    }

    function test_without_members_the_way_in_has_the_focus() {
        const picker = open({ offersDesktopMode: true });
        const added = spy(picker, "addMemberRequested"), server = spy(picker, "serverRequested"), desktop = spy(picker, "switchToDesktopRequested");
        verify(picker.emptyText.visible);
        verify(picker.addMemberButton.activeFocus);
        verify(!picker.watchTogetherButton.visible);
        keyClick(Qt.Key_Return);
        keyClick(Qt.Key_Right);
        keyClick(Qt.Key_Return);
        keyClick(Qt.Key_Right);
        keyClick(Qt.Key_Return);
        compare([added.count, server.count, desktop.count], [1, 1, 1]);
        verify(!picker.canGoBack);

        picker.members = [member("a", "Grethe")];
        tryVerify(() => picker.anotherServerButton.visible === false);
        tryVerify(() => rings(picker) === 1);
        picker.activeMemberId = "a";
        tryVerify(() => !picker.switchToDesktopButton.visible, 1000, "the settings have it then");
        tryVerify(() => rings(picker) === 1);
    }

    function test_back_leads_to_whoever_listens() {
        const picker = open({ members: family() });
        const back = spy(picker, "backRequested");
        keyClick(Qt.Key_Escape);
        compare(back.count, 0, "somebody has to be chosen first");
        picker.activeMemberId = "a";
        verify(picker.canGoBack);
        keyClick(Qt.Key_Escape);
        compare(back.count, 1);
    }

    function test_the_menu_key_asks_to_sign_a_member_out() {
        const picker = open({ members: family(), activeMemberId: "a" });
        const leaving = spy(picker, "signOutRequested");
        picker.focusMember(2);
        keyClick(Qt.Key_Menu);
        keyClick(Qt.Key_F10, Qt.ShiftModifier);
        mouseClick(tile(picker, 0), 50, 50, Qt.RightButton);
        compare(leaving.signalArguments.map(call => call[0].id), ["c", "c", "a"]);
    }

    function test_the_focus_stays_with_a_member_who_changes_or_goes() {
        const picker = open({ members: family(), activeMemberId: "a" });
        picker.focusMember(1);
        picker.members = [member("a", "Grethe"), member("b", "Signe")];
        tryVerify(() => tile(picker, 1).activeFocus);
        picker.members = [member("a", "Grethe")];
        tryVerify(() => tile(picker, 0).activeFocus);
        picker.addMemberButton.forceActiveFocus();
        picker.members = family();
        wait(50);
        verify(picker.addMemberButton.activeFocus);
    }

    function test_many_members_and_long_names_scroll_with_the_focus() {
        const names = Array.from({ length: 12 }, (_, i) => member("m" + i, i % 2 ? "Alexandrine Tordenskjoldsgaardsen" : "美咲と健太の家族"));
        const picker = open({ members: names, activeMemberId: "m0" });
        for (let i = 0; i < 12; ++i) {
            verify(tile(picker, i).activeFocus);
            const ring = tile(picker, i).focusRing;
            tryVerify(() => {
                const box = ring.mapToItem(picker, 0, 0, ring.width, ring.height);
                return box.x >= 0 && box.right <= picker.width;
            }, 1000, "member " + i);
            verify(tile(picker, i).nameText.width <= tile(picker, i).width);
            keyClick(Qt.Key_Right);
        }
    }

    // The PIN itself

    Component {
        id: pinComponent
        PinEntryScreen {
            width: 1920
            height: 1080
            memberName: "Signe"
        }
    }

    function openPin(properties) {
        const pin = createTemporaryObject(pinComponent, testCase.Window.window.contentItem, properties);
        pin.focusInitial();
        return pin;
    }

    function test_a_pin_from_the_arrows_and_ok() {
        const pin = openPin();
        const submitted = spy(pin, "submitted");
        compare(pin.pinText.text, "4 to 12 digits");
        for (let i = 0; i < 3; ++i) keyClick(Qt.Key_Return);
        compare(pin.pinDisplay, "●●●");
        compare(reader.read(pin.pinText).name, "3 digits typed");
        pin.enterButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(submitted.count, 0, "too short to be one, so it costs no attempt");
        compare(pin.errorText.text, "A PIN is 4 to 12 digits.");
        keyClick(Qt.Key_Up);
        verify(pin.keyboard.activeFocus);
        keyClick(Qt.Key_Down);
        verify(pin.enterButton.activeFocus);
        pin.keyboard.focusInitial();
        pin.keyboard.focusKey(3);
        keyClick(Qt.Key_Return);
        verify(!pin.errorText.visible);
        pin.enterButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(submitted.signalArguments[0][0], "1114");
    }

    function test_enter_sends_the_digits_of_a_real_keyboard() {
        const pin = openPin();
        const submitted = spy(pin, "submitted"), cancelled = spy(pin, "cancelled");
        typePin("13579");
        compare(submitted.signalArguments[0][0], "13579");
        keyClick(Qt.Key_Escape);
        compare(cancelled.count, 1);
    }

    function test_a_lock_counts_down_and_takes_nothing() {
        const pin = openPin({ errorMessage: "Locked for 2 seconds.", lockedForSeconds: 2 });
        const submitted = spy(pin, "submitted");
        compare(pin.errorText.text, "Locked for 2 seconds.");
        typePin("2468");
        compare(pin.enteredPin, "");
        compare(submitted.count, 0);
        tryCompare(pin.errorText, "text", "Locked for 1 second.", 2000);
        tryVerify(() => !pin.locked, 2000);
        verify(!pin.errorText.visible, "the word about the lock goes with it");
        typePin("2468");
        compare(submitted.count, 1);
    }
}
