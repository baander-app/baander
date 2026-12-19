import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell

TestCase {
    id: testCase
    name: "DesktopPlayerOverlay"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: overlayControllerComponent
        QtObject {
            id: controllerRoot
            property bool playerOpen: true
            property string playerTitle: "Arrival"
            property string videoError: ""
            property string playbackCreditWarning: "Alice cannot see this title in her library and will get no credit."
            property int leaveCalls: 0
            property int retryCalls: 0
            property int fullscreenCalls: 0
            function requestLeavePlayer() { leaveCalls += 1; }
            function retryVideoPlayback() { retryCalls += 1; }

            property QtObject videoEngine: QtObject {
                id: engineObj
                property string title: "Arrival"
                property string state: "playing"
                property bool paused: false
                property real position: 30
                property real duration: 120
                property real volume: 0.8
                property string informationLine: "1920×1080 · HEVC"
                property string errorMessage: ""
                property var tracks: [
                    { type: "audio", id: 1, streamIndex: 1, title: "English", selected: true },
                    { type: "sub", id: 2, streamIndex: 2, title: "English", selected: false }
                ]
                property int toggleCalls: 0
                property int seekCalls: 0
                property real lastSeek: -1
                property int volumeCalls: 0
                property real lastVolume: -1
                signal clientMessage(string name, var args)
                signal finished()
                function togglePause() { toggleCalls += 1; paused = !paused; }
                function seek(seconds) { seekCalls += 1; lastSeek = Number(seconds); position = Number(seconds); }
                function seekRelative(delta) { position += Number(delta); }
                function setVolume(level) { volumeCalls += 1; lastVolume = Number(level); volume = Number(level); }
                function selectAudioTrack(index) {}
                function selectSubtitleTrack(index, key) {}
            }

            property QtObject videoSession: QtObject {
                id: sessionObj
                property string title: "Arrival"
                property string state: "ready"
                property string errorMessage: ""
                property var audioTracks: [
                    { key: "a1", label: "English" },
                    { key: "a2", label: "French" }
                ]
                property var subtitleTracks: [
                    { key: "s1", label: "English" }
                ]
                property string selectedAudioKey: "a1"
                property string selectedSubtitleKey: "off"
                property bool skipIntroVisible: true
                property bool countdownVisible: true
                property int countdownSeconds: 8
                property string nextEpisodeTitle: "Episode 2"
                property int skipIntroCalls: 0
                property int cancelCalls: 0
                property int seekRelativeCalls: 0
                property var audioKeyCalls: []
                property var subtitleKeyCalls: []
                function skipIntro() { skipIntroCalls += 1; skipIntroVisible = false; }
                function cancelCountdown() { cancelCalls += 1; countdownVisible = false; }
                function seekRelative(delta) { seekRelativeCalls += 1; }
                function selectAudioTrack(key) { audioKeyCalls = audioKeyCalls.concat([String(key)]); selectedAudioKey = String(key); }
                function selectSubtitleTrack(key) {
                    subtitleKeyCalls = subtitleKeyCalls.concat([String(key)]);
                    selectedSubtitleKey = String(key);
                }
            }

            property QtObject discMenu: QtObject {
                id: menuObj
                property string state: "menu"
                property bool overlayVisible: false
                property bool accepting: true
                property bool actionActive: false
                property string overlayImage: ""
                property string overlayActionImage: ""
                property var overlay: ({ revision: 1, width: 1280, height: 720, popup: false })
                property string errorMessage: ""
                property string notice: ""
                property string presentationSource: ""
                property bool titlePlaying: false
                property bool canSkip: false
                property int closeCalls: 0
                property int skipCalls: 0
                property int returnCalls: 0
                property var returnSeconds: []
                property var keyCalls: []
                property bool returnResult: true
                function key(name) { keyCalls = keyCalls.concat([String(name)]); return true; }
                function close() { closeCalls += 1; overlayVisible = false; }
                function skipToMenu() { skipCalls += 1; }
                function returnToMenu(seconds) {
                    returnCalls += 1;
                    returnSeconds = returnSeconds.concat([Number(seconds)]);
                    return returnResult;
                }
                function titleEnded() {}
            }
        }
    }

    Component {
        id: overlayComponent
        DesktopVideoPlayerOverlay { anchors.fill: parent }
    }

    function makeController(parent) {
        return createTemporaryObject(overlayControllerComponent, parent);
    }

    function makeOverlay(controller) {
        return createTemporaryObject(overlayComponent, testCase.Window.window.contentItem, {
            controller: controller
        });
    }

    function test_player_controls_transport_seek_volume_tracks_intro_countdown_and_close() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        verify(overlay !== null);
        wait(0);
        verify(overlay.visible);
        compare(overlay.titleText.text, "Arrival");
        compare(overlay.positionTextLabel.text, "0:30");
        compare(overlay.durationTextLabel.text, "2:00");
        compare(overlay.progressFraction, 0.25);
        compare(overlay.creditWarningText.text, "Alice cannot see this title in her library and will get no credit.");
        compare(overlay.infoText.text, "1920×1080 · HEVC");
        compare(overlay.audioOptions.length, 2);
        compare(overlay.subtitleOptions.length, 2);
        compare(overlay.selectedAudioKey, "a1");
        compare(overlay.seekSlider.value, 30);
        compare(overlay.volumeSlider.value, 0.8);

        overlay.playPauseButton.activate();
        compare(controller.videoEngine.toggleCalls, 1);
        compare(controller.videoEngine.paused, true);
        compare(overlay.playing, false);
        overlay.playPauseButton.activate();
        compare(controller.videoEngine.toggleCalls, 2);
        compare(overlay.playing, true);

        overlay.seekTo(60);
        compare(controller.videoEngine.seekCalls, 1);
        compare(controller.videoEngine.lastSeek, 60);
        wait(0);
        compare(overlay.seekSlider.value, 60);
        overlay.seekBy(-10);
        compare(controller.videoSession.seekRelativeCalls, 1);

        overlay.muteButton.activate();
        compare(controller.videoEngine.volumeCalls, 1);
        compare(controller.videoEngine.lastVolume, 0);
        compare(overlay.muted, true);
        overlay.muteButton.activate();
        compare(controller.videoEngine.volumeCalls, 2);
        compare(controller.videoEngine.lastVolume, 0.8);
        overlay.setVolume(0.5);
        compare(controller.videoEngine.volumeCalls, 3);
        compare(controller.videoEngine.lastVolume, 0.5);
        compare(overlay.volumeTextLabel.text, "Volume 50%");

        overlay.chooseAudioKey("a2");
        compare(controller.videoSession.audioKeyCalls[0], "a2");
        overlay.chooseSubtitleKey("s1");
        compare(controller.videoSession.subtitleKeyCalls[0], "s1");
        compare(overlay.selectedSubtitleKey, "s1");

        verify(overlay.skipIntroButton.visible);
        overlay.skipIntroButton.activate();
        compare(controller.videoSession.skipIntroCalls, 1);
        verify(overlay.countdownCard.visible);
        compare(overlay.countdownTitleText.text, "Up next: Episode 2");
        compare(overlay.countdownSecondsText.text, "Starts in 8s");
        overlay.countdownCancelButton.activate();
        compare(controller.videoSession.cancelCalls, 1);

        let fullscreenSignals = 0;
        overlay.fullscreenRequested.connect(function() { fullscreenSignals += 1; });
        overlay.fullscreenButton.activate();
        compare(fullscreenSignals, 1);

        overlay.backButton.activate();
        compare(controller.leaveCalls, 1);

        overlay.forceActiveFocus();
        wait(0);
        const before = controller.videoEngine.toggleCalls;
        keyClick(Qt.Key_Space);
        wait(0);
        compare(controller.videoEngine.toggleCalls, before + 1);
    }

    function test_player_loading_error_retry_and_disc_menu_layer() {
        const controller = makeController(testCase.Window.window.contentItem);
        controller.videoEngine.state = "loading";
        controller.videoEngine.paused = true;
        controller.videoEngine.duration = 0;
        const overlay = makeOverlay(controller);
        wait(0);
        verify(overlay.loadingIndicator.visible);
        verify(!overlay.errorPanel.visible);

        controller.videoError = "This video could not be played: delivery failed.";
        controller.videoEngine.errorMessage = "delivery failed";
        controller.videoEngine.state = "error";
        wait(0);
        verify(overlay.errorPanel.visible);
        compare(overlay.errorText.text, "This video could not be played: delivery failed.");
        verify(!overlay.loadingIndicator.visible);
        overlay.retryButton.activate();
        compare(controller.retryCalls, 1);
        overlay.errorBackButton.activate();
        compare(controller.leaveCalls, 1);

        controller.videoError = "";
        controller.videoEngine.errorMessage = "";
        controller.videoEngine.state = "playing";
        controller.discMenu.overlayVisible = true;
        controller.discMenu.overlayImage = "file:///tmp/disc-overlay-1.png";
        controller.discMenu.canSkip = true;
        controller.discMenu.overlay = { revision: 1, width: 1280, height: 720, popup: false };
        wait(0);
        verify(overlay.discMenuOverlay.visible);
        compare(overlay.discMenuOverlay.frameRatio, 1280 / 720);
        verify(String(overlay.discMenuOverlay.image.source).indexOf("disc-overlay-1.png") >= 0);
        verify(!overlay.discMenuOverlay.loadingText.visible);
        verify(overlay.discMenuOverlay.skipButton.visible);

        overlay.handleKey("right");
        compare(controller.discMenu.keyCalls[0], "right");
        controller.discMenu.titlePlaying = true;
        controller.discMenu.returnResult = true;
        overlay.handleKey("escape");
        compare(controller.discMenu.returnCalls, 1);
        compare(controller.discMenu.returnSeconds[0], 30);
        compare(controller.discMenu.closeCalls, 0);

        controller.discMenu.titlePlaying = false;
        overlay.handleKey("escape");
        compare(controller.discMenu.closeCalls, 1);
        compare(controller.leaveCalls, 2);

        controller.discMenu.overlayVisible = true;
        controller.discMenu.errorMessage = "The disc menu stopped working.";
        controller.discMenu.state = "failed";
        wait(0);
        verify(overlay.discMenuOverlay.errorPanel.visible);
        compare(overlay.discMenuOverlay.errorText.text, "The disc menu stopped working.");
        controller.discMenu.errorMessage = "";
        controller.discMenu.overlayImage = "";
        controller.discMenu.state = "preparing";
        wait(0);
        verify(overlay.discMenuOverlay.loadingText.visible);
    }

    function test_controller_keys_and_engine_finish_forward_to_disc_menu() {
        const controller = makeController(testCase.Window.window.contentItem);
        controller.discMenu.overlayVisible = true;
        controller.discMenu.titlePlaying = true;
        const overlay = makeOverlay(controller);
        wait(0);
        overlay.handleKey("left");
        compare(controller.discMenu.keyCalls[0], "left");
        controller.videoEngine.finished();
        wait(0);
        compare(overlay.selectedAudioKey, "a1");
        overlay.forceActiveFocus();
        wait(0);
        keyClick(Qt.Key_Escape);
        wait(0);
        compare(controller.discMenu.returnCalls, 1);
    }

    function test_engine_key_messages_drive_playback_and_leave() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        wait(0);
        controller.videoEngine.clientMessage("key", ["space"]);
        compare(controller.videoEngine.toggleCalls, 1);
        controller.videoEngine.clientMessage("key", ["escape"]);
        compare(controller.leaveCalls, 1);
    }

    Component {
        id: shellControllerComponent
        QtObject {
            id: shellController
            property bool playerOpen: false
            property string playerTitle: ""
            property string videoError: ""
            property string playbackCreditWarning: ""
            property int leaveCalls: 0
            function requestLeavePlayer() { leaveCalls += 1; }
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
            property QtObject videoEngine: QtObject {
                property string title: ""
                property string state: "idle"
                property bool paused: true
                property real position: 0
                property real duration: 0
                property real volume: 1
                property string informationLine: ""
                property string errorMessage: ""
                property var tracks: []
                function togglePause() { paused = !paused; }
                function seek(seconds) { position = seconds; }
                function setVolume(level) { volume = level; }
            }
            property QtObject videoSession: QtObject {
                property string title: ""
                property string state: "idle"
                property string errorMessage: ""
                property var audioTracks: []
                property var subtitleTracks: []
                property string selectedAudioKey: ""
                property string selectedSubtitleKey: "off"
                property bool skipIntroVisible: false
                property bool countdownVisible: false
                property int countdownSeconds: 0
                property string nextEpisodeTitle: ""
                function skipIntro() {}
                function cancelCountdown() {}
                function selectAudioTrack(key) {}
                function selectSubtitleTrack(key) {}
                function seekRelative(delta) {}
            }
            property QtObject discMenu: QtObject {
                property bool overlayVisible: false
                property bool accepting: false
                property bool actionActive: false
                property string state: "closed"
                property string overlayImage: ""
                property string overlayActionImage: ""
                property var overlay: ({})
                property string errorMessage: ""
                property string notice: ""
                property string presentationSource: ""
                property bool titlePlaying: false
                property bool canSkip: false
                function key(name) {}
                function close() {}
                function skipToMenu() {}
                function returnToMenu(seconds) { return false; }
                function titleEnded() {}
            }
        }
    }

    Component { id: shellComponent; DesktopShell { anchors.fill: parent } }

    Component {
        id: fakeUiModeComponent
        QtObject {
            property string mode: "desktop"
            property bool isDesktop: true
            function switchToTv() { mode = "tv"; }
            function switchToDesktop() { mode = "desktop"; }
        }
    }

    function test_shell_hosts_player_overlay_and_keeps_it_across_navigation() {
        const controller = createTemporaryObject(shellControllerComponent, testCase.Window.window.contentItem);
        const uiMode = createTemporaryObject(fakeUiModeComponent, testCase.Window.window.contentItem);
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, {
            controller: controller, uiMode: uiMode, auth: ({ authenticated: true })
        });
        verify(shell !== null);
        wait(0);
        verify(!shell.videoPlayer.active);
        verify(!shell.videoPlayer.visible);
        compare(shell.videoPlayer.objectName, "desktopVideoPlayer");

        controller.playerTitle = "Arrival";
        controller.videoEngine.title = "Arrival";
        controller.videoEngine.state = "playing";
        controller.playerOpen = true;
        wait(0);
        verify(shell.videoPlayer.active);
        verify(shell.videoPlayer.visible);
        compare(shell.videoPlayer.titleText.text, "Arrival");

        shell.navigate("/movies/browse");
        wait(0);
        compare(shell.router.path, "/movies/browse");
        verify(shell.videoPlayer.visible);
        compare(shell.videoPlayer.titleText.text, "Arrival");

        controller.playerOpen = false;
        wait(0);
        verify(!shell.videoPlayer.visible);
    }
}
