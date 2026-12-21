import QtQuick
import QtTest
import Baander.Screens

TestCase {
    id: testCase
    name: "BoxSettings"
    when: windowShown
    width: 1920
    height: 1080

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function pressKey(key) {
        keyClick(key);
        wait(0);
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

    Component {
        id: boxSettingsComponent

        BoxSettingsScreen {
            width: 1920
            height: 1080
            refreshRateMatching: true
            keyStorageSummary: "Files (no TPM found)"
            keyStorageBackend: "file"
            serverBaseUrl: "https://baander.app"
            configPath: "/home/baander/.config/baander/box.conf"
        }
    }

    function test_shows_server_key_storage_and_refresh_setting() {
        const screen = create(boxSettingsComponent);
        verify(screen !== null);
        wait(0);

        compare(screen.headingText.text, "Box settings");
        compare(screen.serverUrlText.text, "https://baander.app");
        compare(screen.configPathText.text, "/home/baander/.config/baander/box.conf");
        compare(screen.keyStorageSummaryText.text, "Files (no TPM found)");
        compare(screen.keyStorageBackendText.text, "Files");
        compare(screen.refreshRateButton.text, "Refresh rate matching: On");
        verify(screen.refreshRateButton.visible);
        verify(screen.backButton.visible);
        verify(!screen.statusTextLabel.visible);
    }

    function test_toggles_refresh_rate_and_navigates_with_remote() {
        const screen = create(boxSettingsComponent);
        verify(screen !== null);
        wait(0);
        const toggles = [];
        let backs = 0;
        screen.refreshRateMatchingToggled.connect(function(enabled) { toggles.push(enabled); });
        screen.backRequested.connect(function() { backs += 1; });

        verify(screen.refreshRateButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);

        pressKey(Qt.Key_Return);
        compare(toggles.length, 1);
        compare(toggles[0], false);

        screen.refreshRateMatching = false;
        wait(0);
        compare(screen.refreshRateButton.text, "Refresh rate matching: Off");
        pressKey(Qt.Key_Return);
        compare(toggles.length, 2);
        compare(toggles[1], true);

        screen.statusMessage = "Refresh-rate matching is on.";
        wait(0);
        verify(screen.statusTextLabel.visible);
        compare(screen.statusTextLabel.text, "Refresh-rate matching is on.");

        pressKey(Qt.Key_Down);
        verify(screen.backButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);
        pressKey(Qt.Key_Up);
        verify(screen.refreshRateButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.backButton.activeFocus);
        pressKey(Qt.Key_Left);
        verify(screen.refreshRateButton.activeFocus);

        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Return);
        compare(backs, 1);
        pressKey(Qt.Key_Escape);
        compare(backs, 2);
    }

    function test_shows_tpm_backend_when_selected() {
        const screen = create(boxSettingsComponent, {
            keyStorageBackend: "tpm",
            keyStorageSummary: "TPM (23 proofs in 12.4 ms)"
        });
        verify(screen !== null);
        wait(0);
        compare(screen.keyStorageBackendText.text, "TPM");
        compare(screen.keyStorageSummaryText.text, "TPM (23 proofs in 12.4 ms)");

        screen.keyStorageBackend = "macos-keychain";
        compare(screen.keyStorageBackendText.text, "macOS Keychain");
        screen.keyStorageBackend = "windows-credential-manager";
        compare(screen.keyStorageBackendText.text, "Windows Credential Manager");
    }
}
