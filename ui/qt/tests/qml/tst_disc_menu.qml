import QtQuick
import QtTest
import Baander.Screens

TestCase {
    id: testCase
    name: "DiscMenu"
    when: windowShown
    width: 1728
    height: 972

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function pressKey(key) {
        keyClick(key);
        wait(0);
    }

    Component {
        id: hostComponent

        Item {
            id: host
            width: 1600
            height: 900
            property bool useSession: false
            property alias fake: fakeMenu
            property alias fakeSession: fakeSession
            property alias fakeEngine: fakeEngine
            property alias player: player

            QtObject {
                id: fakeMenu
                property string state: "menu"
                property bool overlayVisible: true
                property bool accepting: true
                property bool actionActive: false
                property var overlayImage: "file:///tmp/disc-overlay-1.png"
                property var overlayActionImage: ""
                property var overlay: ({ revision: 1, width: 720, height: 480, popup: false })
                property string errorMessage: ""
                property string notice: ""
                property bool canSkip: false
                property var keyLog: []
                property int closeCalls: 0
                property int endedCalls: 0
                signal titleRequested(var request)

                function key(name) {
                    keyLog = keyLog.concat([name]);
                    return true;
                }
                function close() {
                    closeCalls += 1;
                }
                function titleEnded() {
                    endedCalls += 1;
                }
                function skipToMenu() {}
            }

            QtObject {
                id: fakeSession
                property var opened: []
                function openRequest(request) {
                    opened = opened.concat([request]);
                }
            }

            QtObject {
                id: fakeEngine
                property string title: "Fixture movie"
                property string informationLine: ""
                property real position: 25
                property real duration: 100
                property bool paused: false
                property var played: []
                signal clientMessage(string name, var args)
                signal finished()
                function playVideo(request) {
                    played = played.concat([request]);
                }
            }

            PlayerScreen {
                id: player
                anchors.fill: parent
                title: "Fixture movie"
                position: 25
                duration: 100
                chromeVisible: false
                discMenu: fakeMenu
                session: host.useSession ? fakeSession : null
                engine: host.useSession ? null : fakeEngine
            }
        }
    }

    function test_overlay_updates_replaces_image_and_shows_loading_and_error() {
        const host = create(hostComponent, {});
        verify(host !== null);
        wait(0);
        const overlay = host.player.discMenuOverlay;
        verify(overlay !== null);
        verify(overlay.visible);
        verify(!overlay.loadingText.visible);
        verify(!overlay.errorText.visible);
        verify(String(overlay.image.source).indexOf("disc-overlay-1.png") >= 0);

        host.fake.overlay = { revision: 2, width: 1280, height: 720, popup: false };
        host.fake.overlayImage = "file:///tmp/disc-overlay-2.png";
        wait(0);
        verify(String(overlay.image.source).indexOf("disc-overlay-2.png") >= 0);
        compare(overlay.frameRatio, 1280 / 720);

        host.fake.state = "preparing";
        host.fake.overlayVisible = true;
        host.fake.overlay = null;
        host.fake.overlayImage = "";
        wait(0);
        verify(overlay.visible);
        verify(overlay.loadingText.visible);
        compare(overlay.loadingText.text, "Preparing the disc menu…");
        verify(!overlay.image.parent.visible);
        compare(String(overlay.image.source).length, 0);

        host.fake.state = "failed";
        host.fake.overlayVisible = true;
        host.fake.errorMessage = "The disc menu stopped working. Close it and open it again.";
        wait(0);
        verify(overlay.errorText.visible);
        compare(overlay.errorText.text, "The disc menu stopped working. Close it and open it again.");
        verify(overlay.closeButton.visible);
        verify(!overlay.loadingText.visible);

        host.fake.state = "closed";
        host.fake.overlayVisible = false;
        host.fake.errorMessage = "";
        wait(0);
        verify(!overlay.visible);
    }

    function test_arrows_ok_and_back_route_to_menu_or_player() {
        const host = create(hostComponent, {});
        verify(host !== null);
        wait(0);
        const overlay = host.player.discMenuOverlay;
        const deltas = [];
        host.player.seekRelativeRequested.connect(function(delta) { deltas.push(delta); });
        let leaves = 0;
        host.player.backRequested.connect(function() { leaves += 1; });
        verify(host.player.activeFocus);
        verify(overlay.visible);

        pressKey(Qt.Key_Right);
        pressKey(Qt.Key_Left);
        pressKey(Qt.Key_Up);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Return);
        compare(host.fake.keyLog, ["right", "left", "up", "down", "enter"]);
        compare(deltas.length, 0);
        verify(!host.player.chromeVisible);

        pressKey(Qt.Key_Escape);
        compare(host.fake.closeCalls, 1);
        compare(leaves, 0);
        compare(host.fake.keyLog.length, 5);

        // Once the menu is gone the same keys drive the player again.
        host.fake.state = "content";
        host.fake.overlayVisible = false;
        host.fake.accepting = false;
        wait(0);
        verify(!overlay.visible);
        host.player.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Right);
        compare(deltas.length, 1);
        compare(deltas[0], 10);
        compare(host.fake.keyLog.length, 5);
        pressKey(Qt.Key_Return);
        verify(host.player.chromeVisible);
        compare(host.fake.keyLog.length, 5);
        compare(leaves, 0);

        // Leaving the player releases the disc menu session.
        host.fake.closeCalls = 0;
        host.player.chromeVisible = false;
        host.player.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Escape);
        compare(host.fake.closeCalls, 1);
        compare(leaves, 1);
    }

    function test_choosing_title_starts_presentation_through_engine_seam() {
        const host = create(hostComponent, { useSession: false });
        verify(host !== null);
        wait(0);
        const captured = [];
        host.player.titlePlaybackRequested.connect(function(request) { captured.push(request); });
        host.fake.overlayVisible = false;
        host.fake.accepting = false;
        host.fake.state = "content";
        wait(0);

        host.fake.titleRequested({
            videoId: "0123456789abABCD_-xyz",
            requestId: "0190a4e2-7c1d-7000-8000-00000000d15c",
            discTitle: true,
            startPosition: 12.5,
            titleNumber: 2,
            titleSequence: 1
        });
        wait(0);
        compare(captured.length, 1);
        compare(host.fakeEngine.played.length, 1);
        compare(host.fakeEngine.played[0].videoId, "0123456789abABCD_-xyz");
        compare(host.fakeEngine.played[0].startPosition, 12.5);
        verify(host.fakeEngine.played[0].discTitle);

        host.fakeEngine.finished();
        wait(0);
        compare(host.fake.endedCalls, 1);

        // With a player session the same seam opens it, which resolves the series choices and engine.
        host.useSession = true;
        wait(0);
        host.fake.titleRequested({
            videoId: "0123456789abABCD_-xyz",
            requestId: "0190a4e2-7c1d-7000-8000-00000000d15c",
            discTitle: true,
            startPosition: 20
        });
        wait(0);
        compare(host.fakeSession.opened.length, 1);
        compare(host.fakeSession.opened[0].startPosition, 20);
        compare(host.fakeEngine.played.length, 1);
    }

    function test_controller_owned_disc_titles_emit_once_without_reopening_player_session() {
        const host = create(hostComponent, { useSession: true });
        verify(host !== null);
        wait(0);
        host.player.handlesDiscTitles = false;
        const captured = [];
        host.player.titlePlaybackRequested.connect(function(request) { captured.push(request); });
        wait(0);
        host.fake.titleRequested({
            videoId: "0123456789abABCD_-xyz",
            requestId: "0190a4e2-7c1d-7000-8000-00000000d15c",
            discTitle: true,
            startPosition: 30
        });
        wait(0);
        compare(captured.length, 1);
        compare(host.fakeSession.opened.length, 0);
    }
}
