import QtQuick
import QtTest
import Baander.Screens

TestCase {
    id: testCase
    name: "DesktopModeUi"
    when: windowShown
    width: 1920
    height: 1080

    Component {
        id: fakeUiModeComponent
        QtObject {
            property string mode: "tv"
            property bool isDesktop: mode === "desktop"
            property int switchDesktopCalls: 0
            property int switchTvCalls: 0
            function switchToDesktop() { switchDesktopCalls += 1; mode = "desktop"; }
            function switchToTv() { switchTvCalls += 1; mode = "tv"; }
        }
    }

    Component {
        id: boxSettingsComponent
        BoxSettingsScreen {
            width: 1920
            height: 1080
            refreshRateMatching: true
            keyStorageSummary: "Files"
            keyStorageBackend: "file"
            serverBaseUrl: "https://baander.app"
            configPath: "/home/baander/.config/baander/box.conf"
        }
    }

    function pressKey(key) {
        keyClick(key);
        wait(0);
    }

    function test_box_settings_mode_action_reaches_the_ui_mode_controller() {
        const uiMode = createTemporaryObject(fakeUiModeComponent, testCase.Window.window.contentItem);
        const screen = createTemporaryObject(boxSettingsComponent, testCase.Window.window.contentItem, {
            uiMode: uiMode
        });
        verify(screen !== null);
        wait(0);
        verify(screen.modeSwitchButton.visible);
        compare(screen.modeSwitchButton.text, "Switch to desktop mode");
        screen.refreshRateButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Down);
        verify(screen.backButton.activeFocus);
        pressKey(Qt.Key_Down);
        verify(screen.modeSwitchButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(uiMode.switchDesktopCalls, 1);
        compare(uiMode.mode, "desktop");
        pressKey(Qt.Key_Up);
        verify(screen.backButton.activeFocus);
        screen.switchToDesktop();
        compare(uiMode.switchDesktopCalls, 2);
    }

    function test_box_settings_mode_action_emits_signal_without_a_controller() {
        const screen = createTemporaryObject(boxSettingsComponent, testCase.Window.window.contentItem);
        let requested = 0;
        screen.switchToDesktopRequested.connect(function() { requested += 1; });
        screen.switchToDesktop();
        compare(requested, 1);
    }
}
