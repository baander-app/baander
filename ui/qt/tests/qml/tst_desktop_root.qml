import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Shell

TestCase {
    id: testCase
    name: "DesktopRoot"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool authenticated: false
            property bool isAdmin: false
            property var roles: []
            property string mode: "desktop"
            property bool isDesktop: mode === "desktop"
            property int switchDesktopCalls: 0
            property int switchTvCalls: 0
            function switchToTv() { switchTvCalls += 1; mode = "tv"; }
            function switchToDesktop() { switchDesktopCalls += 1; mode = "desktop"; }
        }
    }

    Component {
        id: fakeAuthScreenComponent
        Rectangle {
            objectName: "fakeDesktopAuthScreen"
            color: "black"
            property alias input: input
            TextInput { id: input }
        }
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property QtObject playbackQueue: QtObject {
                property var queue: []
                property int currentIndex: 0
                property var currentTrack: ({})
                property string currentTitle: ""
                property string currentSubtitle: ""
                property string sourceTitle: ""
                property bool playing: false
                property bool hasQueue: false
                function playAt(index) {}
                function previous() {}
                function next() {}
                function togglePlaying() {}
            }
            property QtObject musicEngine: QtObject {
                property var currentTrack: ({})
                property int currentIndex: 0
                property real position: 0
                property real duration: 0
                property bool paused: true
                property real volume: 1
                property string state: "idle"
                property string outputMode: ""
                function togglePause() {}
                function previous() {}
                function next() {}
                function seek(seconds) {}
                function setVolume(level) {}
            }
            property QtObject videoEngine: QtObject {
                property string title: ""
                property string state: "idle"
                property bool paused: true
                property real position: 0
                property real duration: 0
                property real volume: 1
                function togglePause() {}
                function seek(seconds) {}
                function setVolume(level) {}
            }
            property QtObject lyricsModel: QtObject {
                property string songId: ""
                property string state: "ready"
                property string errorMessage: ""
                property var lines: []
                property string plainLyrics: ""
                property bool instrumental: false
                property int currentLine: -1
                property int position: 0
                function load(id) { songId = id; }
                function setPosition(value) { position = value; }
                function lineIndexForPosition(value) { return currentLine; }
                function reload() {}
            }
            property bool playerOpen: false
        }
    }

    Component {
        id: rootComponent
        DesktopRoot { anchors.fill: parent }
    }

    function test_auth_gate_placeholder_shell_and_auth_component() {
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const root = createTemporaryObject(rootComponent, testCase.Window.window.contentItem, {
            auth: auth, controller: controller
        });
        verify(root !== null);
        wait(0);
        verify(!root.authenticated);
        verify(root.authPlaceholder.visible);
        verify(!root.shell.visible);
        compare(root.authPlaceholder.objectName, "desktopAuthPlaceholder");

        auth.authenticated = true;
        wait(0);
        verify(root.authenticated);
        verify(root.shell.visible);
        verify(!root.authPlaceholder.visible);
        verify(!root.isAdmin);
        compare(root.shell.isAdmin, false);
        // The shortcuts work without a click into the shell first.
        keyClick(Qt.Key_L);
        compare(root.shell.activeContextTab, "lyrics");

        auth.roles = ["ROLE_ADMIN"];
        wait(0);
        verify(root.isAdmin);
        compare(root.shell.isAdmin, true);
        verify(root.shell.sidebar.footerRepeater.count >= 5);

        auth.authenticated = false;
        root.authComponent = fakeAuthScreenComponent;
        wait(0);
        verify(root.authLoader.active);
        verify(root.authLoader.item !== null);
        compare(root.authLoader.item.objectName, "fakeDesktopAuthScreen");
        verify(!root.shell.visible);
        verify(!root.authPlaceholder.visible);
        root.authLoader.item.input.forceActiveFocus();

        auth.authenticated = true;
        wait(0);
        verify(root.shell.visible);
        verify(!root.authLoader.active);
        keyClick(Qt.Key_Q);
        compare(root.shell.activeContextTab, "queue");
    }

    function test_mode_hooks_forward_to_the_mode_controller() {
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const uiMode = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        auth.authenticated = true;
        const root = createTemporaryObject(rootComponent, testCase.Window.window.contentItem, {
            auth: auth, controller: controller, uiMode: uiMode
        });
        wait(0);
        root.switchToTv();
        compare(uiMode.switchTvCalls, 1);
        compare(uiMode.mode, "tv");
        root.switchToDesktop();
        compare(uiMode.switchDesktopCalls, 1);
        compare(uiMode.mode, "desktop");
        root.notify("Saved", "success");
        wait(0);
        compare(root.shell.toasts.count, 1);
    }
}
