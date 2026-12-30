import QtQuick
import QtTest
import Baander.Theme
import Baander.Screens

TestCase {
    id: testCase
    name: "ServerSetup"
    when: windowShown
    width: 1920
    height: 1080

    Component {
        id: screenComponent
        ServerSetupScreen {
            width: 1920
            height: 1080
            uiMode: null
            discovery: nearby

            QtObject {
                id: nearby
                property var servers: []
                property bool searching: false
                function start() { searching = true; }
                function stop() { searching = false; }
            }
        }
    }

    Component {
        id: spyComponent
        SignalSpy {}
    }

    function open() {
        const screen = createTemporaryObject(screenComponent, testCase.Window.window.contentItem);
        screen.focusInitial();
        waitForRendering(screen);
        return screen;
    }

    function spy(screen, name) {
        return createTemporaryObject(spyComponent, testCase, { target: screen, signalName: name });
    }

    function test_a_server_of_the_network_takes_one_press() {
        const screen = open(), submitted = spy(screen, "submitted");
        verify(screen.discovery.searching);
        compare(screen.instructionText.text, "Looking for servers in this network…");
        verify(screen.keyboard.activeFocus);
        screen.discovery.servers = [{ name: "Living room server", url: "http://192.168.1.20:8080" }, { name: "Cellar", url: "https://music.baander.app" }];
        tryVerify(() => screen.serverRepeater.itemAt(0)?.activeFocus);
        tryVerify(() => screen.serverRepeater.itemAt(1).y > 0);
        compare(screen.instructionText.text, "Found in this network");
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Return);
        compare(submitted.signalArguments[0][0], "https://music.baander.app");
        compare(screen.typedText.label.text, "https://music.baander.app");
    }

    function test_a_server_that_is_found_late_leaves_the_focus_alone() {
        const screen = open();
        keyClick(Qt.Key_Right);
        const index = screen.keyboard.activeKeyIndex;
        screen.discovery.servers = [{ name: "Living room server", url: "http://192.168.1.20:8080" }];
        wait(50);
        verify(screen.keyboard.keyRepeater.itemAt(index).activeFocus);
        for (let i = 0; i < 9 && screen.keyboard.activeFocus; ++i) keyClick(Qt.Key_Left);
        verify(screen.serverRepeater.itemAt(0).activeFocus);
        screen.discovery.servers = [];
        tryVerify(() => screen.keyboard.activeFocus);
    }

    function test_an_address_from_a_real_keyboard() {
        const screen = open(), submitted = spy(screen, "submitted");
        for (const sign of "music.baander.app") keyClick(sign);
        keyClick(Qt.Key_Return);
        compare(submitted.signalArguments[0][0], "music.baander.app");
        screen.errorMessage = "That is no server address.";
        verify(screen.errorText.visible);
        keyClick(Qt.Key_Up);
        verify(screen.keyboard.activeFocus);
    }

    function test_an_address_from_the_keys_on_the_screen() {
        const screen = open(), submitted = spy(screen, "submitted");
        screen.connectButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(submitted.count, 0, "there is nothing to connect to");
        for (const sign of ["n", "a", "s", ":", "8", "0"]) {
            screen.keyboard.focusKey(screen.keyboard.keys.indexOf(sign));
            keyClick(Qt.Key_Return);
        }
        screen.keyboard.focusKey(screen.keyboard.keys.indexOf("."));
        keyClick(Qt.Key_Down);
        verify(screen.connectButton.activeFocus);
        keyClick(Qt.Key_Return);
        compare(submitted.signalArguments[0][0], "nas:80");
    }

    function test_back_only_where_there_is_a_server_to_go_back_to() {
        const screen = open(), back = spy(screen, "backRequested");
        keyClick(Qt.Key_Escape);
        compare(back.count, 0);
        screen.serverBaseUrl = "https://music.baander.app";
        keyClick(Qt.Key_Escape);
        compare(back.count, 1);
    }

    function test_it_looks_for_servers_only_while_it_is_seen() {
        const screen = open();
        screen.keyboard.text = "nas";
        screen.visible = false;
        verify(!screen.discovery.searching);
        compare(screen.keyboard.text, "", "the next visit begins anew");
        screen.visible = true;
        verify(screen.discovery.searching);
        // The desktop mode uses the same search and ends it when its window goes.
        screen.discovery.stop();
        tryVerify(() => screen.discovery.searching);
    }

    function test_long_names_and_many_servers_stay_on_the_page() {
        const screen = open();
        screen.discovery.servers = Array.from({ length: 12 }, (_, i) => ({ name: "The music server in the cellar of the summer house by the sea " + i, url: "http://a-very-long-name-of-a-machine-in-the-network.baander.app:" + (8080 + i) }));
        waitForRendering(screen);
        for (let i = 0; i < screen.serverRepeater.count; ++i) {
            const row = screen.serverRepeater.itemAt(i);
            const box = row.mapToItem(screen, 0, 0, row.width, row.height);
            verify(box.y >= Theme.safeArea.vertical && box.bottom <= 1080 - Theme.safeArea.vertical, i);
            verify(box.right < screen.keyboard.mapToItem(screen, 0, 0).x, i);
        }
    }
}
