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
                property bool titlePlaying: false
                property var presentationSource: ""
                property bool lostDuringTitle: false
                property var keyLog: []
                property int closeCalls: 0
                property int endedCalls: 0
                property int skipCalls: 0
                property int returnCalls: 0
                property var returnSeconds: []
                property bool returnResult: true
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
                function skipToMenu() {
                    skipCalls += 1;
                }
                function returnToMenu(seconds) {
                    returnCalls += 1;
                    returnSeconds = returnSeconds.concat([seconds]);
                    return returnResult;
                }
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
                property var steps: []
                signal clientMessage(string name, var args)
                signal finished()
                function seekRelative(seconds) {
                    steps = steps.concat([seconds]);
                }
                function playVideo(request) {
                    played = played.concat([request]);
                }
                function raiseSubtitles(share) {}
            }

            PlayerScreen {
                id: player
                anchors.fill: parent
                title: "Fixture movie"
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
        verify(!overlay.failure.visible);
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
        verify(!overlay.image.visible);
        // The title stands above the wait.
        verify(host.player.titleBar.visible);
        compare(host.player.titleText.text, "Fixture movie");
        compare(String(overlay.image.source).length, 0);

        host.fake.state = "failed";
        host.fake.overlayVisible = true;
        host.fake.errorMessage = "The disc menu stopped working. Close it and open it again.";
        wait(0);
        verify(!overlay.loadingText.visible);
        verify(overlay.failure.visible);
        compare(overlay.failure.messageText.text, "The disc menu stopped working. Close it and open it again.");
        verify(overlay.failure.actionButton.activeFocus);
        let features = 0;
        host.player.discFeatureRequested.connect(() => ++features);
        pressKey(Qt.Key_Return);
        compare(features, 1);
        let leaves = 0;
        host.player.backRequested.connect(() => ++leaves);
        pressKey(Qt.Key_Right);
        verify(overlay.failure.backButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(leaves, 1);
        compare(host.fake.closeCalls, 1);

        host.fake.state = "closed";
        host.fake.overlayVisible = false;
        host.fake.errorMessage = "";
        wait(0);
        verify(!overlay.visible);
    }

    function test_presentation_video_hides_loading_and_shows_skip_over_transparent_backdrop() {
        const host = create(hostComponent, {});
        verify(host !== null);
        wait(0);
        const overlay = host.player.discMenuOverlay;
        verify(!overlay.hasPresentation);
        compare(overlay.background.color.a, 1);

        host.fake.presentationSource = "file:///tmp/menu-presentation.mp4";
        host.fake.overlay = null;
        host.fake.overlayImage = "";
        host.fake.canSkip = true;
        wait(0);
        verify(overlay.hasPresentation);
        verify(overlay.hasVideoBehind);
        verify(!overlay.loadingText.visible);
        compare(overlay.background.color.a, 0);
        verify(overlay.skipButton.visible);
        compare(overlay.skipButton.text, "Skip to menu");
        overlay.skipButton.activated();
        compare(host.fake.skipCalls, 1);
        // The disc takes the keys once it has a menu. Until then OK skips.
        pressKey(Qt.Key_Return);
        compare(host.fake.skipCalls, 1);
        compare(host.fake.keyLog, ["enter"]);
        host.fake.accepting = false;
        verify(overlay.skipButton.focusRing.visible);
        pressKey(Qt.Key_Return);
        compare(host.fake.skipCalls, 2);
        host.fake.accepting = true;
        verify(!overlay.skipButton.focusRing.visible);

        // The overlay image still draws above the presentation video and keeps replacing revisions.
        host.fake.overlay = { revision: 3, width: 1920, height: 1080, popup: false };
        host.fake.overlayImage = "file:///tmp/disc-overlay-3.png";
        wait(0);
        verify(overlay.hasImage);
        verify(overlay.image.visible);
        verify(String(overlay.image.source).indexOf("disc-overlay-3.png") >= 0);
        compare(overlay.background.color.a, 0);
    }

    function test_arrows_ok_and_back_route_to_menu_or_player() {
        const host = create(hostComponent, {});
        verify(host !== null);
        wait(0);
        const overlay = host.player.discMenuOverlay;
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
        compare(host.fakeEngine.steps, []);
        verify(!host.player.controlsShown);

        // Once the menu is gone the same keys drive the player again.
        host.fake.state = "content";
        host.fake.overlayVisible = false;
        host.fake.accepting = false;
        wait(0);
        verify(!overlay.visible);
        host.player.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Right);
        compare(host.fakeEngine.steps, [10]);
        compare(host.fake.keyLog.length, 5);
        pressKey(Qt.Key_Return);
        verify(host.player.controlsShown);
        compare(host.fake.keyLog.length, 5);
        compare(leaves, 0);

        // Back while the menu is shown closes its session and leaves the player.
        host.fake.state = "menu";
        host.fake.overlayVisible = true;
        host.fake.accepting = true;
        host.fake.closeCalls = 0;
        host.player.controlsShown = false;
        wait(0);
        host.player.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Escape);
        compare(host.fake.closeCalls, 1);
        compare(leaves, 1);
        compare(host.fake.keyLog.length, 5);

        // A mouse has a control for the same.
        host.fake.closeCalls = 0;
        host.player.handleRemoteKey("pointer");
        verify(!host.player.controlsShown);
        verify(host.player.pointerBackButton.visible);
        host.player.pointerBackButton.activated();
        compare(host.fake.closeCalls, 1);
        compare(leaves, 2);
    }

    function test_title_back_and_disc_menu_action_return_to_menu_at_position() {
        const host = create(hostComponent, {});
        verify(host !== null);
        let leaves = 0;
        host.player.backRequested.connect(function() { leaves += 1; });
        host.fake.state = "content";
        host.fake.overlayVisible = false;
        host.fake.accepting = false;
        host.fake.titlePlaying = true;
        host.player.controlsShown = true;
        wait(0);
        verify(!host.player.discMenuVisible);
        verify(host.player.discTitlePlaying);
        verify(host.player.discMenuButton.visible);

        // Back from a disc title calls the disc's root menu at the current position.
        host.player.controlsShown = false;
        host.player.forceActiveFocus();
        pressKey(Qt.Key_Escape);
        compare(host.fake.returnCalls, 1);
        compare(host.fake.returnSeconds[0], 25);
        compare(leaves, 0);

        // The explicit Disc menu action has the same route.
        host.player.controlsShown = true;
        host.player.returnToDiscMenu();
        compare(host.fake.returnCalls, 2);
        compare(host.fake.returnSeconds[1], 25);

        // A refused menu call leaves the player instead of trapping the remote.
        host.fake.returnResult = false;
        host.player.requestLeave();
        compare(host.fake.closeCalls, 1);
        compare(leaves, 1);
    }

    function test_a_menu_that_is_lost_under_its_title_leaves_the_title_alone() {
        const host = create(hostComponent, {});
        host.fake.state = "failed";
        host.fake.titlePlaying = false;
        host.fake.errorMessage = "The disc menu stopped working. Close it and open it again.";
        host.fake.lostDuringTitle = true;
        wait(0);
        verify(!host.player.discMenuOverlay.visible);
        verify(host.player.noticeCard.visible);
        verify(host.player.noticeText.text.startsWith("The disc menu stopped working."));
        pressKey(Qt.Key_Right);
        compare(host.fakeEngine.steps, [10]);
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
