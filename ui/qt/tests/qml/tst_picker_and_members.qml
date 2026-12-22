import QtQuick
import QtTest
import Baander.Theme
import Baander.Components
import Baander.Screens

TestCase {
    id: testCase
    name: "PickerAndMembers"
    when: windowShown
    width: 1920
    height: 1080

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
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

    function memberData(id, displayName, avatar, extra) {
        const data = {
            id: id,
            displayName: displayName,
            avatar: avatar || "",
            needsApproval: false,
            hasPin: false,
            isActive: false,
            lockedForSeconds: 0
        };
        if (extra) {
            for (const key in extra) data[key] = extra[key];
        }
        return data;
    }

    function typePin(pinEntry, digits) {
        pinEntry.clear();
        for (let i = 0; i < digits.length; ++i) pinEntry.appendDigit(digits.charAt(i));
    }

    Component {
        id: pickerComponent

        PickerScreen {
            width: 1920
            height: 1080
        }
    }

    Component {
        id: settingsComponent

        MemberSettingsScreen {
            width: 1920
            height: 1080
        }
    }

    function test_picker_shows_avatars_add_member_and_approval_marks() {
        const picker = create(pickerComponent, {
            members: [
                memberData("member-a", "Alice", "gradient-violet", { isActive: true }),
                memberData("member-d", "Dana", "https://baander.app/avatar.png", { needsApproval: true })
            ],
            activeMemberId: "member-a",
            keyStorageSummary: "Files (no TPM found)"
        });
        verify(picker !== null);
        wait(0);

        compare(picker.memberRepeater.count, 2);
        const first = picker.memberRepeater.itemAt(0);
        const second = picker.memberRepeater.itemAt(1);
        verify(first.avatar.visible);
        compare(first.avatarSource, "gradient-violet");
        verify(!first.hasImageAvatar);
        compare(first.nameText.text, "Alice");
        verify(!first.approvalMark.visible);
        verify(first.activeMark.visible);
        verify(second.avatar.visible);
        compare(second.avatarSource, "https://baander.app/avatar.png");
        verify(second.hasImageAvatar);
        verify(second.approvalMark.visible);
        compare(second.approvalMarkText.text, "Approve again");
        verify(picker.addMemberButton.visible);
        compare(picker.addMemberButton.text, "Add member");
        verify(picker.keyStorageText.visible);
        compare(picker.keyStorageText.text, "Key storage: Files (no TPM found)");

        picker.focusInitial();
        wait(0);
        verify(first.activeFocus);
        compare(activeFocusLeaves(picker), 1);
        compare(visibleFocusRings(picker), 1);

        let addRequests = 0;
        picker.addMemberRequested.connect(function() { addRequests += 1; });
        picker.focusAddMember();
        wait(0);
        verify(picker.addMemberButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(addRequests, 1);

        let settingsRequests = [];
        picker.settingsRequested.connect(function(id) { settingsRequests.push(id); });
        picker.focusSettings();
        wait(0);
        pressKey(Qt.Key_Return);
        compare(settingsRequests.length, 1);
        compare(settingsRequests[0], "member-a");
    }

    function test_the_focused_member_keeps_the_focus_when_the_members_change() {
        const members = [memberData("member-a", "Alice", "gradient-violet"), memberData("member-b", "Bea", "gradient-violet")];
        const picker = create(pickerComponent, { members: members });
        picker.focusMember(1);
        verify(picker.memberRepeater.itemAt(1).activeFocus);

        picker.members = [members[0], memberData("member-b", "Beatrice", "gradient-violet")];
        tryVerify(() => picker.memberRepeater.itemAt(1).activeFocus);
        picker.members = [members[0]];
        tryVerify(() => picker.memberRepeater.itemAt(0).activeFocus);

        picker.focusAddMember();
        picker.members = members;
        wait(50);
        verify(picker.addMemberButton.activeFocus);
    }

    function test_picking_pin_member_asks_pin_and_no_pin_member_takes_one_press() {
        const picker = create(pickerComponent, {
            members: [
                memberData("member-b", "Ben", "", { hasPin: true }),
                memberData("member-c", "Casey", "")
            ]
        });
        verify(picker !== null);
        wait(0);

        const chosen = [];
        const pinRequests = [];
        const pinSubmissions = [];
        picker.memberChosen.connect(function(member) { chosen.push(member.id); });
        picker.pinPromptRequested.connect(function(id) { pinRequests.push(id); });
        picker.pinSubmitted.connect(function(id, pin) { pinSubmissions.push(id + ":" + pin); });

        picker.focusInitial();
        wait(0);
        verify(picker.memberRepeater.itemAt(0).activeFocus);
        pressKey(Qt.Key_Return);
        wait(0);
        verify(picker.pinPromptOpen);
        verify(picker.pinEntry.visible);
        compare(chosen.length, 0);
        compare(pinRequests.length, 1);
        compare(pinRequests[0], "member-b");
        compare(picker.pinEntry.memberText.text, "Ben");
        verify(picker.pinEntry.titleText.text.indexOf("Ben") >= 0);
        compare(picker.pinEntry.enteredPin, "");
        compare(activeFocusLeaves(picker), 1);
        compare(visibleFocusRings(picker), 1);

        picker.pinEntry.cancel();
        wait(0);
        verify(!picker.pinPromptOpen);
        compare(chosen.length, 0);
        verify(picker.memberRepeater.itemAt(0).activeFocus);

        picker.focusMember(1);
        wait(0);
        verify(picker.memberRepeater.itemAt(1).activeFocus);
        pressKey(Qt.Key_Return);
        wait(0);
        compare(chosen.length, 1);
        compare(chosen[0], "member-c");
        verify(!picker.pinPromptOpen);

        picker.focusMember(0);
        wait(0);
        pressKey(Qt.Key_Return);
        wait(0);
        verify(picker.pinPromptOpen);
        typePin(picker.pinEntry, "2468");
        compare(picker.pinEntry.pinDisplay, "●●●●");
        picker.pinEntry.submit();
        wait(0);
        compare(pinSubmissions.length, 1);
        compare(pinSubmissions[0], "member-b:2468");
        compare(chosen.length, 1);

        picker.pinAccepted();
        wait(0);
        verify(!picker.pinPromptOpen);
        compare(chosen.length, 2);
        compare(chosen[1], "member-b");
        verify(picker.memberRepeater.itemAt(0).activeFocus);
        compare(activeFocusLeaves(picker), 1);
        compare(visibleFocusRings(picker), 1);
    }

    function test_pin_entry_shows_wrong_pin_and_lockout() {
        const picker = create(pickerComponent, {
            members: [memberData("member-b", "Ben", "", { hasPin: true })]
        });
        verify(picker !== null);
        wait(0);
        let submissions = 0;
        picker.pinSubmitted.connect(function() { submissions += 1; });
        picker.focusInitial();
        wait(0);
        pressKey(Qt.Key_Return);
        wait(0);
        verify(picker.pinPromptOpen);
        typePin(picker.pinEntry, "0000");
        picker.pinEntry.submit();
        wait(0);
        compare(submissions, 1);

        picker.pinRejected("Incorrect PIN. 4 attempts left.", 4, 0);
        wait(0);
        verify(picker.pinEntry.visible);
        compare(picker.pinEntry.enteredPin, "");
        compare(picker.pinEntry.errorText.text, "Incorrect PIN. 4 attempts left.");
        verify(picker.pinEntry.errorText.visible);
        verify(!picker.pinEntry.locked);

        picker.pinRejected("Locked for 60 seconds.", 0, 60);
        wait(0);
        verify(picker.pinEntry.locked);
        verify(picker.pinEntry.lockedText.visible);
        compare(picker.pinEntry.lockedText.text, "Locked for 60 seconds");

        picker.pinEntry.appendDigit("2");
        compare(picker.pinEntry.enteredPin, "");
        picker.pinEntry.submit();
        wait(0);
        compare(submissions, 1);

        picker.pinEntry.cancel();
        wait(0);
        verify(!picker.pinPromptOpen);
    }

    function test_approval_again_member_opens_sign_in_screen() {
        const picker = create(pickerComponent, {
            members: [memberData("member-d", "Dana", "", { needsApproval: true })],
            serverBaseUrl: "https://baander.app",
            signInState: "waiting",
            userCode: "BCDF-GHJK",
            verificationUri: "https://baander.app/device",
            qrMatrix: [[true, false], [false, true]]
        });
        verify(picker !== null);
        wait(0);

        const reapprovals = [];
        const chosen = [];
        picker.reapprovalRequested.connect(function(id) { reapprovals.push(id); });
        picker.memberChosen.connect(function(member) { chosen.push(member.id); });

        picker.focusInitial();
        wait(0);
        pressKey(Qt.Key_Return);
        wait(0);

        verify(picker.signInOpen);
        verify(picker.signInScreen.visible);
        compare(reapprovals.length, 1);
        compare(reapprovals[0], "member-d");
        compare(chosen.length, 0);
        compare(picker.pendingSignInMemberId, "member-d");
        verify(picker.signInScreen.noticeText.text.indexOf("Dana") >= 0);
        verify(picker.signInScreen.noticeText.text.indexOf("Approve") >= 0);
        compare(picker.signInScreen.codeText.text, "BCDF-GHJK");
        verify(picker.signInScreen.qrView.visible);
        compare(activeFocusLeaves(picker), 1);

        picker.closeSignIn();
        wait(0);
        verify(!picker.signInOpen);
        verify(!picker.signInScreen.visible);
        verify(picker.memberRepeater.itemAt(0).activeFocus);
        compare(activeFocusLeaves(picker), 1);
        compare(visibleFocusRings(picker), 1);
    }

    function test_member_settings_shows_key_storage_and_pin_actions() {
        const settings = create(settingsComponent, {
            member: { id: "member-a", displayName: "Alice" },
            keyStorageSummary: "Files (no TPM found)",
            keyStorageBackend: "file",
            hasPin: false
        });
        verify(settings !== null);
        wait(0);

        compare(settings.memberText.text, "Alice");
        compare(settings.keyStorageSummaryText.text, "Files (no TPM found)");
        compare(settings.keyStorageBackendText.text, "Files");
        compare(settings.pinStatusText.text, "PIN is off");
        verify(settings.setPinButton.visible);
        verify(!settings.changePinButton.visible);
        verify(!settings.clearPinButton.visible);

        settings.focusInitial();
        wait(0);
        verify(settings.setPinButton.activeFocus);
        compare(activeFocusLeaves(settings), 1);
        compare(visibleFocusRings(settings), 1);

        settings.keyStorageBackend = "tpm";
        settings.keyStorageSummary = "TPM (40 proofs in 120.0 ms)";
        wait(0);
        compare(settings.keyStorageBackendText.text, "TPM");
        compare(settings.keyStorageSummaryText.text, "TPM (40 proofs in 120.0 ms)");

        settings.hasPin = true;
        wait(0);
        compare(settings.pinStatusText.text, "PIN is on");
        verify(!settings.setPinButton.visible);
        verify(settings.changePinButton.visible);
        verify(settings.clearPinButton.visible);
        settings.focusInitial();
        wait(0);
        verify(settings.changePinButton.activeFocus);
        compare(activeFocusLeaves(settings), 1);
        compare(visibleFocusRings(settings), 1);
    }

    function test_member_settings_sets_and_changes_pin() {
        const settings = create(settingsComponent, {
            member: { id: "member-a", displayName: "Alice" },
            keyStorageSummary: "Files (no TPM found)",
            keyStorageBackend: "file",
            hasPin: false
        });
        verify(settings !== null);
        wait(0);

        const setPins = [];
        const changePins = [];
        settings.setPinRequested.connect(function(pin) { setPins.push(pin); });
        settings.changePinRequested.connect(function(current, next) {
            changePins.push(current + ">" + next);
        });

        settings.focusInitial();
        wait(0);
        pressKey(Qt.Key_Return);
        wait(0);
        verify(settings.pinFlowOpen);
        verify(settings.pinEntry.visible);
        compare(settings.pinEntry.titleText.text, "Set PIN");
        typePin(settings.pinEntry, "2468");
        settings.pinEntry.submit();
        wait(0);
        compare(setPins.length, 1);
        compare(setPins[0], "2468");
        settings.pinAccepted();
        wait(0);
        verify(!settings.pinFlowOpen);
        verify(!settings.pinEntry.visible);

        settings.hasPin = true;
        wait(0);
        settings.changePinButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        wait(0);
        verify(settings.pinFlowOpen);
        compare(settings.pinEntry.titleText.text, "Enter current PIN");
        typePin(settings.pinEntry, "2468");
        settings.pinEntry.submit();
        wait(0);
        compare(changePins.length, 0);
        compare(settings.pinEntry.titleText.text, "Enter new PIN");
        typePin(settings.pinEntry, "1357");
        settings.pinEntry.submit();
        wait(0);
        compare(changePins.length, 1);
        compare(changePins[0], "2468>1357");

        settings.pinRejected("The current PIN is incorrect.", 4, 0);
        wait(0);
        verify(settings.pinEntry.visible);
        compare(settings.pinEntry.titleText.text, "Enter current PIN");
        verify(settings.pinEntry.errorText.visible);
        compare(settings.pinEntry.errorText.text, "The current PIN is incorrect.");
        compare(settings.pinEntry.enteredPin, "");

        settings.pinEntry.cancel();
        wait(0);
        verify(!settings.pinFlowOpen);
        verify(!settings.pinEntry.visible);
    }

    function test_member_settings_clears_pin_after_phone_reapproval() {
        const settings = create(settingsComponent, {
            member: { id: "member-a", displayName: "Alice" },
            keyStorageSummary: "Files (no TPM found)",
            keyStorageBackend: "file",
            hasPin: true,
            serverBaseUrl: "https://baander.app",
            signInState: "waiting",
            userCode: "REAP-PROV",
            verificationUri: "https://baander.app/device",
            qrMatrix: [[true, false], [false, true]]
        });
        verify(settings !== null);
        wait(0);

        let clearRequests = 0;
        settings.clearPinRequested.connect(function() { clearRequests += 1; });
        settings.focusInitial();
        wait(0);
        verify(settings.changePinButton.activeFocus);
        settings.clearPinButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        compare(clearRequests, 1);

        settings.clearingPin = true;
        settings.reapprovalActive = true;
        wait(0);
        verify(settings.signInScreen.visible);
        compare(settings.signInScreen.codeText.text, "REAP-PROV");
        verify(settings.signInScreen.noticeText.text.indexOf("Approve from your phone again") >= 0);
        compare(activeFocusLeaves(settings), 1);

        settings.clearingPin = false;
        settings.hasPin = false;
        settings.statusMessage = "PIN cleared.";
        settings.reapprovalActive = false;
        wait(0);
        verify(!settings.signInScreen.visible);
        compare(settings.pinStatusText.text, "PIN is off");
        verify(settings.setPinButton.visible);
        verify(!settings.changePinButton.visible);
        verify(!settings.clearPinButton.visible);
        compare(settings.statusTextLabel.text, "PIN cleared.");
        compare(activeFocusLeaves(settings), 1);
        compare(visibleFocusRings(settings), 1);
    }
}
