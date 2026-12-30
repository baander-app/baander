import QtQuick
import QtTest
import Baander.Theme
import Baander.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "TvSettings"
    when: windowShown
    width: 1920
    height: 1080

    ScreenReader { id: reader }

    Component {
        id: controllerComponent
        QtObject {
            property string activeMemberId: "a"
            property var settingsMember: ({ id: "a", displayName: "Grethe" })
            property bool settingsHasPin: false
            property string boxServerUrl: "https://music.baander.app"
            property string boxConfigPath: "/home/baander/.config/baander/box.conf"
            property string boxKeyStorageSummary: "Files (no TPM found)"
            property bool boxRefreshRateMatching: true
            property string boxSettingsStatusMessage: ""
            property QtObject videoEngine: QtObject { property string lastInformationLine: "" }
            property QtObject musicEngine: QtObject {
                property string state: "idle"
                property bool bitPerfect: false
            }
            property var calls: []

            signal memberSettingsPinResult(bool ok, string message, int attemptsRemaining, int lockedForSeconds)
            signal pinForgotten(bool ok, string error)

            function setBoxRefreshRateMatching(enabled) { calls = calls.concat(["rate " + enabled]); boxRefreshRateMatching = enabled; }
            function setMemberPin(pin) { calls = calls.concat(["set " + pin]); }
            function changeMemberPin(current, next) { calls = calls.concat(["change " + current + " " + next]); }
            function forgetPin(id) { calls = calls.concat(["forget " + id]); }
        }
    }

    Component {
        id: uiModeComponent
        QtObject {
            property int calls: 0
            property string tvSize: "normal"
            function switchToDesktop() { calls += 1; }
            function changeTvSize() { tvSize = ({ small: "normal", normal: "large", large: "small" })[tvSize]; }
        }
    }

    Component {
        id: rootComponent
        SettingsRoot {
            width: 1412
            height: 972
        }
    }

    Component {
        id: spyComponent
        SignalSpy {}
    }

    function open(properties, member) {
        const controller = createTemporaryObject(controllerComponent, testCase, member || {});
        const uiMode = createTemporaryObject(uiModeComponent, testCase);
        const settings = createTemporaryObject(rootComponent, testCase.Window.window.contentItem, Object.assign({ controller: controller, uiMode: uiMode }, properties || {}));
        settings.open();
        waitForRendering(settings);
        return settings;
    }

    function spy(item, name) {
        return createTemporaryObject(spyComponent, testCase, { target: item, signalName: name });
    }

    function typePin(digits) {
        for (const digit of digits) keyClick(digit);
        keyClick(Qt.Key_Return);
    }

    function test_the_rows_and_where_they_lead() {
        const settings = open(), page = settings.navigationStack.currentScreen;
        const leaving = spy(settings, "signOutRequested"), server = spy(settings, "serverRequested"), back = spy(settings, "backAtRoot");
        compare(page.headingText.text, "Settings");
        verify(page.pinRow.activeFocus);
        compare(page.pinRow.valueText.text, "Off");
        keyClick(Qt.Key_Down);
        compare(page.signOutRow.titleText.text, "Sign Grethe out of this TV");
        keyClick(Qt.Key_Return);
        compare(leaving.signalArguments[0][0].id, "a");
        keyClick(Qt.Key_Down);
        compare(page.serverRow.valueText.text, "https://music.baander.app");
        keyClick(Qt.Key_Return);
        compare(server.count, 1);
        keyClick(Qt.Key_Down);
        compare(page.sizeRow.valueText.text, "Normal");
        for (const size of ["Large", "Small", "Normal"]) {
            keyClick(Qt.Key_Return);
            compare(page.sizeRow.valueText.text, size);
            verify(page.sizeRow.activeFocus);
        }
        keyClick(Qt.Key_Down);
        verify(page.refreshRateRow.activeFocus);
        keyClick(Qt.Key_Return);
        compare(settings.controller.calls, ["rate false"]);
        compare(page.refreshRateRow.valueText.text, "Off");
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Return);
        compare(settings.uiMode.calls, 1);
        settings.focusInitial();
        verify(page.desktopRow.activeFocus, "the row that had it last");
        keyClick(Qt.Key_Escape);
        compare(back.count, 1);
    }

    function test_what_a_screen_reader_hears() {
        const page = open().navigationStack.currentScreen;
        compare(reader.read(page.pinRow).name, "Your PIN, Off");
        const rate = reader.read(page.refreshRateRow);
        compare(rate.role, "CheckBox");
        verify(rate.states.includes("checked"));
        page.refreshRateMatching = false;
        verify(!reader.read(page.refreshRateRow).states.includes("checked"));
    }

    function test_nothing_technical_stands_on_the_first_page() {
        const settings = open();
        const texts = [];
        const collect = item => {
            if (item.text !== undefined && item.visible) texts.push(String(item.text));
            for (const child of item.children || []) collect(child);
        };
        collect(settings);
        verify(!texts.some(text => /TPM|Files|box\.conf|Bit-perfect|Processed/.test(text)), texts.join(" | "));
    }

    function test_the_technical_details_and_the_way_back() {
        const settings = open(), stack = settings.navigationStack, page = stack.currentScreen;
        page.detailsRow.forceActiveFocus();
        keyClick(Qt.Key_Return);
        const details = stack.currentScreen;
        compare(details.objectName, "technicalDetailsScreen");
        verify(details.factRepeater.itemAt(0).activeFocus);
        compare(details.valueOf("Server"), "https://music.baander.app");
        compare(details.valueOf("Settings file"), "/home/baander/.config/baander/box.conf");
        compare(details.valueOf("Key storage"), "Files (no TPM found)");
        compare(details.valueOf("Last film"), "No film has played since the app was started.");
        compare(details.valueOf("Music output"), "No music is playing.");

        keyClick(Qt.Key_Down);
        settings.controller.videoEngine.lastInformationLine = "HDR · decoder vaapi · 23.976 Hz · 3 dropped frames";
        settings.controller.musicEngine.state = "playing";
        compare(details.valueOf("Last film"), "HDR · decoder vaapi · 23.976 Hz · 3 dropped frames");
        compare(details.valueOf("Music output"), "Processed");
        settings.controller.musicEngine.bitPerfect = true;
        compare(details.valueOf("Music output"), "Bit-perfect");
        verify(details.factRepeater.itemAt(1).activeFocus, "a value that changes leaves the focus where it is");
        compare(reader.read(details.factRepeater.itemAt(4)).name, "Music output: Bit-perfect");
        keyClick(Qt.Key_Escape);
        compare(stack.currentScreen, page);
        verify(page.detailsRow.activeFocus);
    }

    function test_long_details_scroll_with_the_focus() {
        const settings = open({}, { boxConfigPath: "/home/baander/" + "a-very-long-directory-name/".repeat(20) + "box.conf", boxKeyStorageSummary: "Files (TPM present but could not be opened: " + "permission denied ".repeat(40) + ")" });
        settings.navigationStack.currentScreen.detailsRow.forceActiveFocus();
        keyClick(Qt.Key_Return);
        const details = settings.navigationStack.currentScreen;
        for (let i = 0; i < 5; ++i) keyClick(Qt.Key_Down);
        const last = details.factRepeater.itemAt(4);
        verify(last.activeFocus);
        tryVerify(() => last.mapToItem(details, 0, last.height).y <= details.height);
        for (let i = 0; i < 5; ++i) keyClick(Qt.Key_Up);
        tryVerify(() => details.factRepeater.itemAt(0).mapToItem(details, 0, 0).y >= Theme.row.listHeight - 1);
    }

    function test_a_first_pin() {
        const settings = open(), stack = settings.navigationStack, page = stack.currentScreen;
        keyClick(Qt.Key_Return);
        const entry = stack.currentScreen.pinEntry;
        compare(entry.titleText.text, "Choose a PIN");
        verify(!entry.linkButton.visible);
        typePin("2468");
        compare(settings.controller.calls, ["set 2468"]);
        settings.controller.settingsHasPin = true;
        settings.controller.memberSettingsPinResult(true, "", 5, 0);
        compare(stack.currentScreen, page);
        verify(page.pinRow.activeFocus);
        compare(page.pinRow.valueText.text, "On");
    }

    function test_another_pin_after_the_present_one() {
        const settings = open({}, { settingsHasPin: true }), stack = settings.navigationStack;
        keyClick(Qt.Key_Return);
        const entry = stack.currentScreen.pinEntry;
        compare(entry.titleText.text, "Your present PIN");
        typePin("2468");
        compare(settings.controller.calls, []);
        compare(entry.titleText.text, "Your new PIN");
        compare(entry.enteredPin, "");
        typePin("1357");
        compare(settings.controller.calls, ["change 2468 1357"]);
        settings.controller.memberSettingsPinResult(false, "The current PIN is incorrect. 4 attempts left.", 4, 0);
        compare(entry.titleText.text, "Your present PIN");
        compare(entry.errorText.text, "The current PIN is incorrect. 4 attempts left.");
        keyClick(Qt.Key_Escape);
        compare(stack.depth, 1);
    }

    function test_a_pin_is_removed_only_with_the_phone() {
        const settings = open({}, { settingsHasPin: true }), stack = settings.navigationStack, page = stack.currentScreen;
        keyClick(Qt.Key_Return);
        const link = stack.currentScreen.pinEntry.linkButton;
        compare(link.text, "Remove the PIN with your phone");
        link.forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(settings.controller.calls, ["forget a"]);
        compare(stack.currentScreen, page);
        compare(page.pinRow.valueText.text, "On", "the PIN stays until the member has approved");
        settings.controller.pinForgotten(false, "A different account approved the sign-in.");
        compare(page.problemText.text, "A different account approved the sign-in.");
        verify(page.pinRow.activeFocus);
    }

    function test_a_setting_that_could_not_be_saved_says_why() {
        const settings = open(), page = settings.navigationStack.currentScreen;
        verify(!page.problemText.visible);
        settings.controller.boxSettingsStatusMessage = "The settings could not be saved.";
        verify(page.problemText.visible);
    }

    function test_a_long_name_stays_on_the_page() {
        const settings = open({}, { settingsMember: { id: "a", displayName: "Alexandrine Charlotte Tordenskjoldsgaardsen-Frederiksdatter ved Musiksamlingen i den dybe Kælder" } });
        const row = settings.navigationStack.currentScreen.signOutRow;
        verify(row.titleText.mapToItem(settings, row.titleText.width, 0).x <= settings.width);
    }
}
