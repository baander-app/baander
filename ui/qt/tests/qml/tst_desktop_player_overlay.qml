import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopPlayerOverlay"
    when: windowShown
    width: 1440
    height: 900

    ScreenReader { id: reader }
    HeldKey { id: held }

    readonly property string longName: "The Extraordinarily Long and Winding Chronicle of a Household That Named Every Film After Its Entire Plot, Part Two"

    function init() { reader.spoken(); }
    function cleanup() {
        DesktopTheme.textScale = 1;
        DesktopTheme.reducedMotion = false;
    }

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
            property QtObject party: null
            property int playFeatureCalls: 0
            function playDiscFeature() { playFeatureCalls += 1; }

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
                property string qualityTier: ""
                property var tracks: [
                    { type: "audio", id: 1, streamIndex: 1, title: "English", selected: true },
                    { type: "sub", id: 2, streamIndex: 2, title: "English", selected: false }
                ]
                property var waiting: ({})
                property bool usesRenderContext: true
                property real bufferedUntil: 0
                property int subtitleOffsetMs: 0
                property int audioOffsetMs: 0
                property var appearanceCalls: []
                property int appearanceResets: 0
                function setSubtitleAppearance(size, background) {
                    appearanceCalls = appearanceCalls.concat([[String(size), background]]);
                }
                function resetSubtitleAppearance() { appearanceResets += 1; }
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
                function selectQualityTier(key) { qualityTier = String(key); }
            }

            property QtObject videoSession: QtObject {
                id: sessionObj
                property string title: "Arrival"
                property string state: "ready"
                property string errorMessage: ""
                property string notice: ""
                property var audioTracks: [
                    { key: "a1", label: "English" },
                    { key: "a2", label: "French" }
                ]
                property var subtitleTracks: [
                    { key: "s1", label: "English", codec: "subrip", isText: true },
                    { key: "s2", label: "Signs", codec: "ASS", isText: true },
                    { key: "s3", label: "Dansk", codec: "hdmv_pgs_subtitle", isText: false }
                ]
                property string selectedAudioKey: "a1"
                property string selectedSubtitleKey: "off"
                property var qualityOptions: [
                    { key: "auto", label: "Auto" },
                    { key: "1080p", label: "1080p" },
                    { key: "720p", label: "720p" }
                ]
                property string selectedQualityKey: "auto"
                property bool playsLocalFile: false
                property string titleKind: "movie"
                property string videoId: ""
                property string episodeId: ""
                property string qualityMessage: ""
                property string deliveryKind: "original"
                property string deliveryLabel: "Direct play"
                property bool skipIntroVisible: true
                property bool countdownVisible: true
                property int countdownSeconds: 8
                property string nextEpisodeTitle: "Episode 2"
                property var chapters: [
                    { start: 0, end: 40, title: "Opening" },
                    { start: 40, end: 90, title: "Contact" },
                    { start: 90, end: 120, title: "Departure" }
                ]
                property var timelinePreview: ({})
                property string informationState: "ready"
                property int reloadCalls: 0
                function reloadInformation() { reloadCalls += 1; informationState = "loading"; }
                property real resumedAt: 0
                property int startOverCalls: 0
                function startOver() { startOverCalls += 1; resumedAt = 0; }
                function dismissResumeNotice() { resumedAt = 0; }
                function setSubtitleOffset(milliseconds) { engineObj.subtitleOffsetMs = milliseconds; }
                function setAudioOffset(milliseconds) { engineObj.audioOffsetMs = milliseconds; }
                property int skipIntroCalls: 0
                property int cancelCalls: 0
                property int seekRelativeCalls: 0
                property var audioKeyCalls: []
                property var subtitleKeyCalls: []
                property var qualityKeyCalls: []
                function skipIntro() { skipIntroCalls += 1; skipIntroVisible = false; }
                function cancelCountdown() { cancelCalls += 1; countdownVisible = false; }
                function seekRelative(delta) { seekRelativeCalls += 1; }
                function selectAudioTrack(key) { audioKeyCalls = audioKeyCalls.concat([String(key)]); selectedAudioKey = String(key); }
                function selectSubtitleTrack(key) {
                    subtitleKeyCalls = subtitleKeyCalls.concat([String(key)]);
                    selectedSubtitleKey = String(key);
                }
                function selectQuality(key) {
                    qualityKeyCalls = qualityKeyCalls.concat([String(key)]);
                    selectedQualityKey = String(key);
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
                property bool popupSupported: true
                property bool lostDuringTitle: false
                property var presentations: []
                property var popupSeconds: []
                property var pointCalls: []
                property var activateCalls: []
                function togglePopup(seconds) { popupSeconds = popupSeconds.concat([Number(seconds)]); return true; }
                function pointTo(x, y) { pointCalls = pointCalls.concat([[x, y]]); return true; }
                function activate(x, y) { activateCalls = activateCalls.concat([[x, y]]); return true; }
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

    function test_hidden_controls_stand_still_and_are_right_when_they_come_back() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        wait(0);
        compare(overlay.positionTextLabel.text, "0:30");
        overlay.chromeVisible = false;
        controller.videoEngine.position = 45;
        compare(overlay.position, 45);
        compare(overlay.shownPosition, 30);
        overlay.chromeVisible = true;
        compare(overlay.shownPosition, 45);
        compare(overlay.positionTextLabel.text, "0:45");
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
        compare(overlay.audioOptions.length, 2);
        compare(overlay.subtitleOptions.length, 4);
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

        compare(overlay.qualityOptions.length, 3);
        compare(overlay.qualityOptions[0].value, "auto");
        compare(overlay.qualityOptions[1].value, "1080p");
        compare(overlay.qualityOptions[1].label, "1080p");
        overlay.chooseQualityKey("720p");
        compare(controller.videoSession.qualityKeyCalls[0], "720p");
        compare(overlay.selectedQualityKey, "720p");
        controller.videoSession.qualityMessage = "The chosen quality is not available for this video, so it plays in Auto quality.";
        wait(0);
        verify(overlay.qualityNoticeText.visible);
        verify(overlay.qualityNoticeText.text.indexOf("Auto") >= 0);
        controller.videoSession.qualityMessage = "";
        controller.videoSession.selectedQualityKey = "auto";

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
        controller.videoEngine.duration = 0;
        controller.videoEngine.waiting = { cause: "start", target: 0, stage: "", startedAt: Date.now() - 600 };
        const overlay = makeOverlay(controller);
        wait(0);
        verify(overlay.waitingScreen.visible);
        verify(overlay.waitingScreen.progressCard.visible);
        verify(!overlay.errorPanel.visible);

        controller.videoError = "This video could not be played: delivery failed.";
        controller.videoEngine.errorMessage = "delivery failed";
        controller.videoEngine.state = "error";
        wait(0);
        verify(overlay.errorPanel.visible);
        compare(overlay.errorText.text, "This video could not be played: delivery failed.");
        verify(!overlay.waitingScreen.visible);
        controller.videoEngine.waiting = {};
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

    function test_pointer_selects_and_activates_disc_menu_buttons_in_coded_coordinates() {
        const controller = makeController(testCase.Window.window.contentItem);
        controller.discMenu.presentations = [{ sequence: 3, aspect: "16:9", width: 720, height: 576 }];
        controller.discMenu.overlay = { revision: 1, presentation: 3, width: 720, height: 576, popup: false };
        controller.discMenu.overlayImage = "file:///tmp/disc-overlay-1.png";
        controller.discMenu.overlayVisible = true;
        const overlay = makeOverlay(controller);
        wait(0);
        const menu = overlay.discMenuOverlay;
        // An anamorphic DVD menu is coded 720×576 and shown 16:9.
        fuzzyCompare(menu.frameRatio, 16 / 9, 0.001);
        const area = menu.pointerArea;
        fuzzyCompare(area.width / area.height, 16 / 9, 0.01);
        mouseMove(area, area.width / 2, area.height / 2);
        compare(controller.discMenu.pointCalls[controller.discMenu.pointCalls.length - 1], [360, 288]);
        mouseClick(area, area.width - 1, 1);
        compare(controller.discMenu.activateCalls.length, 1);
        compare(controller.discMenu.activateCalls[0][0], 719);
        compare(controller.discMenu.activateCalls[0][1], 0);

        controller.discMenu.accepting = false;
        mouseClick(area, 10, 10);
        compare(controller.discMenu.activateCalls.length, 1);
    }

    function test_popup_menu_opens_over_a_title_and_closes_before_the_player() {
        const controller = makeController(testCase.Window.window.contentItem);
        controller.videoSession.countdownVisible = false;
        controller.discMenu.accepting = false;
        controller.discMenu.titlePlaying = true;
        const overlay = makeOverlay(controller);
        wait(0);
        verify(overlay.discPopupButton.visible);
        overlay.discPopupButton.clicked();
        compare(controller.discMenu.popupSeconds, [30]);

        controller.discMenu.accepting = true;
        controller.discMenu.overlay = { revision: 2, presentation: null, width: 1920, height: 1080, popup: true };
        controller.discMenu.overlayVisible = true;
        wait(0);
        overlay.handleKey("down");
        overlay.handleKey("enter");
        compare(controller.discMenu.keyCalls, ["down", "enter"]);
        overlay.handleKey("escape");
        compare(controller.discMenu.popupSeconds.length, 2);
        compare(controller.discMenu.returnCalls, 0);
        compare(controller.leaveCalls, 0);

        controller.discMenu.overlayVisible = false;
        controller.discMenu.popupSupported = false;
        wait(0);
        verify(!overlay.discPopupButton.visible);
        verify(overlay.discMenuButton.visible);
        overlay.discMenuButton.clicked();
        compare(controller.discMenu.returnSeconds, [30]);
        controller.discMenu.titlePlaying = false;
        wait(0);
        verify(!overlay.discMenuButton.visible);
    }

    function test_a_failed_disc_menu_offers_the_film() {
        const controller = makeController(testCase.Window.window.contentItem);
        controller.discMenu.overlayVisible = true;
        controller.discMenu.accepting = false;
        controller.discMenu.state = "failed";
        controller.discMenu.errorMessage = "The disc menu stopped working.";
        const overlay = makeOverlay(controller);
        wait(0);
        verify(overlay.discMenuOverlay.errorPanel.visible);
        verify(overlay.discMenuOverlay.playFeatureButton.visible);
        overlay.discMenuOverlay.playFeatureButton.clicked();
        compare(controller.playFeatureCalls, 1);

        controller.discMenu.lostDuringTitle = true;
        wait(0);
        verify(!overlay.discMenuOverlay.visible);
        verify(overlay.playbackNoticeText.visible);
        verify(overlay.playbackNoticeText.text.indexOf("disc menu") >= 0);
        overlay.handleKey("space");
        compare(controller.videoEngine.toggleCalls, 1);
    }

    function test_a_subtitle_or_save_problem_leaves_the_player_usable() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        wait(0);
        verify(!overlay.playbackNoticeText.visible);
        controller.videoSession.notice = "The selected subtitle could not be loaded.";
        controller.videoSession.errorMessage = "stale";
        wait(0);
        verify(!overlay.errorPanel.visible);
        verify(overlay.playbackNoticeText.visible);
        compare(overlay.playbackNoticeText.text, "The selected subtitle could not be loaded.");
        controller.videoSession.state = "error";
        wait(0);
        verify(overlay.errorPanel.visible);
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
        controller.videoSession.countdownVisible = false;
        const overlay = makeOverlay(controller);
        wait(0);
        controller.videoEngine.clientMessage("key", ["space"]);
        compare(controller.videoEngine.toggleCalls, 1);
        controller.videoEngine.clientMessage("key", ["escape"]);
        compare(controller.leaveCalls, 1);
    }

    function test_escape_leads_out_of_full_screen_before_it_ends_the_film() {
        const controller = makeController(testCase.Window.window.contentItem);
        controller.videoSession.countdownVisible = false;
        const overlay = makeOverlay(controller);
        const toggles = createTemporaryQmlObject(
            'import QtTest; SignalSpy { signalName: "fullscreenRequested" }', testCase);
        toggles.target = overlay;
        // mpv's own window and the render context: the shell decides where the picture goes.
        for (const drawn of [true, false]) {
            toggles.clear();
            controller.leaveCalls = 0;
            controller.videoEngine.usesRenderContext = drawn;
            overlay.fullscreen = false;
            verify(overlay.fullscreenButton.visible);
            mouseClick(overlay.fullscreenButton);
            controller.videoEngine.clientMessage("key", ["f"]);
            compare(toggles.count, 2);
            overlay.fullscreen = true;
            controller.videoEngine.clientMessage("key", ["f"]);
            controller.videoEngine.clientMessage("key", ["escape"]);
            compare(toggles.count, 4);
            compare(controller.leaveCalls, 0);
            overlay.fullscreen = false;
            controller.videoEngine.clientMessage("key", ["escape"]);
            compare(toggles.count, 4);
            compare(controller.leaveCalls, 1);
        }
    }

    function test_space_pauses_after_a_click_on_the_full_screen_button() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        overlay.fullscreenRequested.connect(function() { overlay.fullscreen = !overlay.fullscreen; });
        mouseClick(overlay.fullscreenButton);
        verify(overlay.fullscreen);
        tryVerify(function() { return !overlay.fullscreenButton.activeFocus; });
        verify(overlay.activeFocus);
        keyClick(Qt.Key_Space);
        compare(controller.videoEngine.toggleCalls, 1);
        verify(overlay.fullscreen);
    }

    function test_moving_the_pointer_over_mpv_only_shows_the_controls() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        overlay.chromeAutoHideMs = 30;
        controller.videoEngine.paused = false;
        tryVerify(function() { return !overlay.chromeVisible; }, 2000);
        const volume = controller.videoEngine.volume;
        controller.videoEngine.clientMessage("key", ["pointer"]);
        verify(overlay.chromeVisible);
        compare(controller.videoEngine.volume, volume);
        compare(controller.videoEngine.toggleCalls, 0);
    }

    function test_a_drag_that_is_taken_away_does_not_skip() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        const slider = overlay.seekSlider;
        const middle = slider.height / 2;
        const touch = touchEvent(slider);
        touch.press(1, slider, slider.width * 0.25, middle).commit();
        touch.move(1, slider, slider.width * 0.5, middle).commit();
        touch.move(1, slider, slider.width * 0.75, middle).commit();
        verify(slider.pressed);
        // The window closes under the finger, as it does when the film moves to the other one.
        slider.enabled = false;
        tryVerify(function() { return !slider.pressed; });
        touch.release(1, slider, slider.width * 0.75, middle).commit();
        compare(controller.videoEngine.seekCalls, 0);
        slider.enabled = true;
        touch.press(2, slider, slider.width * 0.5, middle).commit();
        touch.release(2, slider, slider.width * 0.5, middle).commit();
        compare(controller.videoEngine.seekCalls, 1);
        verify(Math.abs(controller.videoEngine.lastSeek - 60) < 2);
    }

    function test_toasts_and_tooltips_appear_above_the_open_player() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        const layer = findChild(overlay, "desktopPlayerToasts");
        compare(DesktopToasts.layer, layer);
        verify(DesktopTooltipLayer.host !== null);
        verify(layer.z > overlay.chromeLayer.z);
        const stack = createTemporaryObject(toastOverlayComponent, testCase.Window.window.contentItem);
        stack.notify("Saved to playlist", "success");
        const toast = findChild(layer, "desktopToast");
        tryVerify(function() { return findChild(layer, "desktopToast") !== null; });
        controller.playerOpen = false;
        tryCompare(DesktopToasts, "layer", null);
        compare(DesktopTooltipLayer.host, null);
        compare(findChild(layer, "desktopToast"), null);
    }

    Component { id: toastOverlayComponent; DesktopToastOverlay { anchors.fill: parent } }

    function test_chrome_auto_hides_while_playing_and_returns_on_activity() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        wait(0);
        overlay.chromeAutoHideMs = 60;
        verify(overlay.chromeLayer.visible);
        tryVerify(function() { return !overlay.chromeVisible; }, 2000);
        tryCompare(overlay.chromeLayer, "visible", false);

        mouseMove(overlay, 120, 120);
        wait(0);
        verify(overlay.chromeVisible);
        verify(overlay.chromeLayer.visible);
        tryVerify(function() { return !overlay.chromeVisible; }, 2000);

        controller.videoEngine.clientMessage("key", ["left"]);
        wait(0);
        verify(overlay.chromeVisible);
        tryVerify(function() { return !overlay.chromeVisible; }, 2000);

        controller.videoEngine.paused = true;
        wait(0);
        verify(overlay.chromeVisible);
        wait(120);
        verify(overlay.chromeVisible);

        controller.videoEngine.paused = false;
        wait(0);
        verify(overlay.chromeVisible);
        tryVerify(function() { return !overlay.chromeVisible; }, 2000);
    }

    function test_the_controls_fade_and_stay_themselves_until_they_are_gone() {
        const overlay = makeQuietPlayer({ chromeAutoHideMs: 10000 });
        const layer = overlay.chromeLayer;
        overlay.chromeVisible = false;
        verify(layer.visible, "they fade");
        // A button that is switched off has another look, and a click on its way would be lost.
        compare(overlay.playPauseButton.opacity, 1);
        overlay.playPauseButton.activate();
        compare(overlay.controller.videoEngine.toggleCalls, 1);
        overlay.togglePlayPause();
        overlay.chromeVisible = false;
        tryCompare(layer, "visible", false);
        overlay.chromeVisible = true;
        verify(layer.visible);
        tryCompare(layer, "opacity", 1);

        DesktopTheme.reducedMotion = true;
        overlay.chromeVisible = false;
        wait(0);
        compare(layer.opacity, 0);
        verify(!layer.visible);
    }

    function test_the_first_tab_finds_controls_that_have_gone() {
        const overlay = makeQuietPlayer({ chromeAutoHideMs: 60 });
        tryCompare(overlay.chromeLayer, "visible", false);
        keyClick(Qt.Key_Tab);
        compare(overlay.backButton.activeFocus, true);
    }

    function test_a_drag_of_the_volume_keeps_the_controls() {
        const overlay = makeQuietPlayer({ chromeAutoHideMs: 60 });
        mouseMove(overlay, 100, 100);
        const slider = overlay.volumeSlider;
        mousePress(slider, slider.width / 2, slider.height / 2);
        wait(200);
        compare(overlay.chromeVisible, true);
        mouseRelease(slider, slider.width / 2, slider.height / 2);
        mouseMove(overlay, 200, 200);
        tryCompare(overlay, "chromeVisible", false);
    }

    function test_the_pointer_goes_with_the_controls_in_full_screen() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        const shape = () => findChild(overlay, "playerPointerArea").cursorShape;
        overlay.chromeAutoHideMs = 60;
        mouseMove(overlay, 100, 100);
        tryVerify(() => !overlay.chromeVisible, 2000);
        compare(shape(), Qt.ArrowCursor, "in the window it stays");

        overlay.fullscreen = true;
        mouseMove(overlay, 140, 140);
        verify(overlay.chromeVisible);
        compare(shape(), Qt.ArrowCursor);
        tryVerify(() => !overlay.chromeVisible, 2000);
        compare(shape(), Qt.BlankCursor);
        mouseMove(overlay, 180, 180);
        verify(overlay.chromeVisible);
        compare(shape(), Qt.ArrowCursor);

        // A paused film keeps its controls, and the pointer to use them.
        controller.videoEngine.paused = true;
        wait(120);
        compare(shape(), Qt.ArrowCursor);
    }

    function test_the_destination_menu_keeps_the_controls_and_its_keys() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        overlay.chromeAutoHideMs = 60;
        overlay.noteActivity();
        const button = findChild(overlay, "desktopPlayerDestination");
        button.clicked();
        tryVerify(function() { return button.menu.opened; });
        verify(!findChild(button.entries, "playbackDestinationEqualizer").visible, "The equalizer would take the viewer out of the film.");
        wait(150);
        verify(overlay.chromeVisible);

        keyClick(Qt.Key_Space);
        compare(controller.videoEngine.toggleCalls, 0);
        keyClick(Qt.Key_Escape);
        tryVerify(function() { return !button.menu.visible; });
        button.clicked();
        tryVerify(function() { return button.menu.opened; });
        controller.videoEngine.clientMessage("key", ["escape"]);
        tryVerify(function() { return !button.menu.visible; });
        compare(controller.leaveCalls, 0);
        tryVerify(function() { return !overlay.chromeVisible; }, 2000);
    }

    function openPanel(overlay, button) {
        button.clicked();
        wait(0);
        verify(overlay.sidePanel.visible);
    }

    function test_choosing_a_chapter_seeks_to_its_start_and_names_the_current_one() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        wait(0);
        compare(overlay.chapterText.text, "Opening");
        openPanel(overlay, overlay.chaptersButton);
        compare(overlay.chaptersPanel.chapterButtons.count, 3);
        compare(overlay.chaptersPanel.chapterButtons.itemAt(1).text, "0:40 · Contact");
        compare(overlay.chaptersPanel.currentIndex, 0);

        overlay.chaptersPanel.chapterButtons.itemAt(1).clicked();
        compare(controller.videoEngine.lastSeek, 40);
        verify(!overlay.sidePanel.visible);
        compare(overlay.chapterText.text, "Contact");
        controller.videoEngine.position = 119.5;
        compare(overlay.chapterText.text, "Departure");
        controller.videoEngine.position = 121;
        compare(overlay.chapterText.text, "Arrival");

        controller.videoSession.chapters = [];
        openPanel(overlay, overlay.chaptersButton);
        compare(overlay.chaptersPanel.emptyText.text, "No chapters are available for this video.");
        controller.videoSession.informationState = "loading";
        compare(overlay.chaptersPanel.emptyText.text, "Loading chapters…");
        controller.videoSession.informationState = "failed";
        verify(!overlay.chaptersPanel.emptyText.visible);
        verify(overlay.informationRetryButton.visible);
        overlay.informationRetryButton.clicked();
        compare(controller.videoSession.reloadCalls, 1);
    }

    function test_track_timing_moves_in_tenths_of_a_second_within_ten() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        wait(0);
        openPanel(overlay, overlay.settingsButton);
        const audio = overlay.settingsPanel.audioTiming;
        const subtitle = overlay.settingsPanel.subtitleTiming;
        verify(audio.enabled);
        verify(!subtitle.enabled);
        controller.videoSession.selectedSubtitleKey = "s1";
        verify(subtitle.enabled);

        compare(subtitle.valueText.text, "0 ms");
        verify(!subtitle.resetButton.enabled);
        subtitle.laterButton.clicked();
        compare(controller.videoEngine.subtitleOffsetMs, 100);
        compare(subtitle.valueText.text, "+100 ms");
        subtitle.resetButton.clicked();
        compare(controller.videoEngine.subtitleOffsetMs, 0);
        subtitle.earlierButton.clicked();
        compare(controller.videoEngine.subtitleOffsetMs, -100);
        compare(subtitle.valueText.text, "-100 ms");

        controller.videoEngine.audioOffsetMs = 9900;
        audio.laterButton.clicked();
        compare(controller.videoEngine.audioOffsetMs, 10000);
        verify(!audio.laterButton.enabled);
        controller.videoEngine.audioOffsetMs = -10000;
        verify(!audio.earlierButton.enabled);
        verify(audio.laterButton.enabled);
    }

    function test_settings_choose_tracks_quality_and_subtitle_look() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        wait(0);
        const settings = overlay.settingsPanel;
        openPanel(overlay, overlay.settingsButton);
        verify(settings.qualityCombo.visible);
        settings.qualityCombo.selectIndex(1);
        compare(controller.videoSession.qualityKeyCalls, ["1080p"]);
        // The session refused the tier later, so the list shows the quality that plays.
        controller.videoSession.selectedQualityKey = "auto";
        compare(settings.qualityCombo.value, "auto");
        settings.audioCombo.selectIndex(1);
        compare(controller.videoSession.audioKeyCalls, ["a2"]);

        const looks = controller.videoEngine.appearanceCalls;
        compare(looks[looks.length - 1], ["normal", true]);
        verify(!settings.subtitleSizeCombo.enabled);
        settings.subtitleCombo.selectIndex(1);
        compare(controller.videoSession.subtitleKeyCalls, ["s1"]);
        verify(settings.subtitleSizeCombo.enabled);
        settings.subtitleSizeCombo.selectIndex(2);
        settings.subtitleBackgroundCombo.selectIndex(1);
        compare(controller.videoEngine.appearanceCalls.slice(looks.length), [["large", true], ["large", false]]);
        for (const key of ["s2", "s3"]) {
            controller.videoSession.selectedSubtitleKey = key;
            verify(!settings.subtitleSizeCombo.enabled);
            verify(!settings.subtitleBackgroundCombo.enabled);
        }

        // The server makes the other qualities, so a downloaded file and a disc title have one.
        controller.videoSession.playsLocalFile = true;
        verify(!settings.qualityCombo.visible);
        verify(settings.audioCombo.visible);
        controller.videoSession.playsLocalFile = false;
        verify(settings.qualityCombo.visible);
        controller.discMenu.titlePlaying = true;
        verify(!settings.qualityCombo.visible);
        controller.playerOpen = false;
        compare(controller.videoEngine.appearanceResets, 1);
        verify(!overlay.sidePanel.visible);
    }

    function test_a_resumed_title_says_where_and_offers_a_fresh_start() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        wait(0);
        verify(!overlay.resumeNotice.visible);
        controller.videoSession.resumedAt = 754.9;
        verify(overlay.resumeNotice.visible);
        compare(overlay.resumeText.text, "Resumed at 12:34");
        overlay.startOverButton.clicked();
        compare(controller.videoSession.startOverCalls, 1);
        verify(!overlay.resumeNotice.visible);
        controller.videoSession.resumedAt = 60;
        overlay.dismissResumeButton.clicked();
        verify(!overlay.resumeNotice.visible);
        compare(controller.videoSession.startOverCalls, 1);
    }

    function test_escape_closes_a_list_then_the_panel_then_full_screen_then_the_player() {
        const controller = makeController(testCase.Window.window.contentItem);
        controller.videoSession.countdownVisible = false;
        const overlay = makeOverlay(controller);
        overlay.fullscreen = true;
        let toggles = 0;
        overlay.fullscreenRequested.connect(function() { toggles += 1; overlay.fullscreen = false; });
        wait(0);
        openPanel(overlay, overlay.settingsButton);
        overlay.settingsPanel.audioCombo.forceActiveFocus();
        overlay.settingsPanel.audioCombo.open();
        tryVerify(function() { return overlay.settingsPanel.audioCombo.popup.opened; });
        controller.videoEngine.clientMessage("key", ["escape"]);
        tryVerify(function() { return !overlay.settingsPanel.audioCombo.popup.visible; });
        verify(overlay.sidePanel.visible);
        overlay.settingsPanel.audioCombo.forceActiveFocus();
        keyClick(Qt.Key_Escape);
        verify(!overlay.sidePanel.visible);
        compare(toggles, 0);
        keyClick(Qt.Key_Escape);
        compare(toggles, 1);
        compare(controller.leaveCalls, 0);
        keyClick(Qt.Key_Escape);
        compare(controller.leaveCalls, 1);
    }

    function test_each_web_player_key_works_here() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        let toggles = 0;
        overlay.fullscreenRequested.connect(function() { toggles += 1; });
        const engine = controller.videoEngine;
        const session = controller.videoSession;
        overlay.forceActiveFocus();
        wait(0);
        keyClick(Qt.Key_Space);
        keyClick(Qt.Key_K);
        compare(engine.toggleCalls, 2);
        keyClick(Qt.Key_Left);
        keyClick(Qt.Key_Right);
        compare(session.seekRelativeCalls, 2);
        keyClick(Qt.Key_Up);
        fuzzyCompare(engine.lastVolume, 0.85, 0.001);
        keyClick(Qt.Key_Down);
        fuzzyCompare(engine.lastVolume, 0.8, 0.001);
        keyClick(Qt.Key_Up, Qt.ControlModifier);
        fuzzyCompare(engine.lastVolume, 0.85, 0.001);
        keyClick(Qt.Key_Down, Qt.ControlModifier);
        fuzzyCompare(engine.lastVolume, 0.8, 0.001);
        keyClick(Qt.Key_M);
        compare(engine.lastVolume, 0);
        keyClick(Qt.Key_F);
        compare(toggles, 1);
        for (const name of ["k", "m", "f"]) engine.clientMessage("key", [name]);
        compare(engine.toggleCalls, 3);
        fuzzyCompare(engine.lastVolume, 0.8, 0.001);
        compare(toggles, 2);

        keyClick(Qt.Key_K, Qt.ControlModifier);
        keyClick(Qt.Key_Left, Qt.AltModifier);
        compare(engine.toggleCalls, 3);
        compare(session.seekRelativeCalls, 2);

        // The panel keeps the keys its controls use; the media keys still reach the player.
        openPanel(overlay, overlay.settingsButton);
        keyClick(Qt.Key_K);
        keyClick(Qt.Key_Right);
        compare(engine.toggleCalls, 3);
        compare(session.seekRelativeCalls, 2);
        keyClick(Qt.Key_MediaTogglePlayPause);
        compare(engine.toggleCalls, 4);
    }

    function test_the_controls_stay_hidden_under_a_resting_pointer() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        const timeline = overlay.timeline;
        controller.videoEngine.paused = false;
        wait(0);
        mouseMove(timeline, timeline.width / 2, timeline.height / 2);
        tryVerify(function() { return timeline.previewCard.visible; });
        overlay.chromeAutoHideMs = 50;
        tryVerify(function() { return !overlay.chromeVisible; }, 2000);
        let changes = 0;
        overlay.chromeVisibleChanged.connect(function() { changes += 1; });
        wait(200);
        compare(changes, 0);
        mouseMove(timeline, timeline.width / 2 + 20, timeline.height / 2);
        tryCompare(overlay, "chromeVisible", true);
    }

    function test_the_controls_stay_usable_and_shown_while_the_player_waits() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        overlay.chromeAutoHideMs = 30;
        controller.videoEngine.waiting = { cause: "skip", target: 90, stage: "", startedAt: Date.now() };
        wait(0);
        verify(overlay.waitingScreen.visible);
        verify(!overlay.waitingScreen.progressCard.visible);
        wait(100);
        verify(overlay.chromeLayer.visible);
        mouseClick(overlay.playPauseButton);
        compare(controller.videoEngine.toggleCalls, 1);
        controller.videoEngine.paused = false;
        controller.videoEngine.waiting = {};
        verify(!overlay.waitingScreen.visible);
        tryVerify(function() { return !overlay.chromeVisible; }, 2000);
    }

    Component { id: clientComponent; ScriptedClient {} }

    Component {
        id: partyComponent
        QtObject {
            property string sessionId: ""
            property bool connected: true
            property bool playsHere: true
            property string mode: "following"
            function enter(id) { sessionId = id }
            function follow(id) { sessionId = id }
        }
    }

    function test_a_film_becomes_a_watch_party_whose_link_opens_beside_it() {
        const party = {
            publicId: "friday", kind: "watch_party", hostUserId: "user_anna", controlShared: false, waitForEveryone: false,
            playbackState: "playing", revision: 1, isActive: true, roomId: null, roomName: null, stateDeadlineKind: null,
            stateDeadlineAt: null, serverTime: new Date().toISOString(), currentItem: null, queue: [],
            members: [{ publicId: "m-1", userId: "user_anna", displayName: "Anna", role: "host", state: "following", syncHealth: "in_sync", loaded: true }]
        };
        const reads = {
            "/api/user/settings": [{ key: "party.may_host", value: true }], "/api/party/sessions/": [party],
            "/api/party/sessions/friday": party, "/api/party/sessions/friday/requests/": []
        };
        const started = [];
        const client = createTemporaryObject(clientComponent, testCase, { server: {
            request: (method, path, body, query, callback) => {
                if (method === "POST" && path === "/api/party/sessions/") {
                    started.push(body);
                    callback({ ok: true, status: 201, data: { data: party } });
                } else {
                    callback(reads[path] !== undefined ? { ok: true, status: 200, data: { data: reads[path] } } : { ok: false, status: 404, error: "Not found" });
                }
            }
        } });
        tryCompare(client, "current", true);
        const controller = makeController(testCase.Window.window.contentItem);
        controller.party = createTemporaryObject(partyComponent, testCase);
        controller.videoSession.videoId = "video-1";
        const overlay = makeOverlay(controller);
        const controls = overlay.partyControls;
        controls.client = client;
        tryCompare(controls.inviteButton.button, "visible", true);
        verify(!controls.chip.visible);

        mouseMove(overlay, 200, 200);
        verify(waitForPolish(testCase.Window.window));
        mouseClick(controls.inviteButton.button);
        tryCompare(overlay, "panel", "party");
        compare(started, [{ kind: "watch_party", playback: { current: { type: "video", id: "video-1" }, position: 30, queue: [] } }]);
        client.followParty();
        const panel = findChild(overlay, "desktopPlayerParty");
        tryCompare(panel, "state", "ready");
        tryCompare(panel.inviteCard.link, "address", "https://music.baander.app/party/friday");
        verify(!controls.inviteButton.visible);
        compare(controls.chip.text, "1");
        verify(overlay.sidePanel.visible);
        verify(panel.height > 200);

        controls.chip.clicked();
        compare(overlay.panel, "");
        controls.chip.clicked();
        compare(overlay.panel, "party");
        client.tellParty({ type: "party.notice", sessionId: "friday", notice: "party_ended" });
        tryCompare(overlay, "panel", "");
    }

    /** An open player without the notices that the stand-in shows from the start. */
    function makeQuietPlayer(properties) {
        const controller = makeController(testCase.Window.window.contentItem);
        controller.playbackCreditWarning = "";
        controller.videoSession.skipIntroVisible = false;
        controller.videoSession.countdownVisible = false;
        const overlay = makeOverlay(controller);
        overlay.fullscreenRequested.connect(() => controller.fullscreenCalls += 1);
        // The pointer rests where the test before left it. The window reports that a frame later, and a new
        // player takes the first report for a movement.
        mouseMove(overlay, overlay.width / 2, overlay.height / 2);
        for (const name in properties || {}) overlay[name] = properties[name];
        wait(0);
        verify(overlay.activeFocus);
        return overlay;
    }

    function focused() { return testCase.Window.window.activeFocusItem; }

    Component { id: neighbourComponent; DesktopButton { text: "Menu" } }

    function test_tab_brings_the_controls_back_and_they_stay_while_one_has_the_focus() {
        // The window has a stop of its own before the player, as the title bar does.
        const neighbour = createTemporaryObject(neighbourComponent, testCase.Window.window.contentItem);
        const overlay = makeQuietPlayer({ chromeAutoHideMs: 60 });
        tryCompare(overlay, "chromeVisible", false);
        keyClick(Qt.Key_Tab);
        compare(overlay.chromeVisible, true);
        compare(overlay.backButton.activeFocus, true);
        wait(200);
        compare(overlay.chromeVisible, true);
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        compare(overlay.fullscreenButton.activeFocus, true);
        compare(neighbour.activeFocus, false);

        // The keys go back to the film first, so that the controls can hide without leaving it.
        keyClick(Qt.Key_Escape);
        compare(overlay.fullscreenButton.activeFocus, false);
        compare(overlay.controller.leaveCalls, 0);
        tryCompare(overlay, "chromeVisible", false);
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        compare(overlay.fullscreenButton.activeFocus, true);
        keyClick(Qt.Key_Escape);
        keyClick(Qt.Key_Escape);
        compare(overlay.controller.leaveCalls, 1);
    }

    function test_a_click_on_a_button_leaves_the_keys_with_the_film() {
        const overlay = makeQuietPlayer({ chromeAutoHideMs: 200, fullscreen: true });
        const engine = overlay.controller.videoEngine;
        mouseClick(overlay.muteButton);
        compare(engine.volume, 0);
        wait(0);
        keyClick(Qt.Key_Space);
        compare(engine.volume, 0);
        compare(engine.toggleCalls, 1);
        keyClick(Qt.Key_Space);
        compare(engine.toggleCalls, 2);
        mouseClick(overlay.seekSlider);
        wait(0);
        keyClick(Qt.Key_Right);
        compare(overlay.controller.videoSession.seekRelativeCalls, 1);
        compare(overlay.chromeVisible, true);
        tryCompare(overlay, "chromeVisible", false);
        compare(findChild(overlay, "playerPointerArea").cursorShape, Qt.BlankCursor);
    }

    function test_a_menu_that_a_click_opens_keeps_the_keys() {
        const overlay = makeQuietPlayer();
        const button = findChild(overlay, "desktopPlayerDestination");
        mouseClick(button);
        tryCompare(button.menu, "opened", true);
        wait(50);
        keyClick(Qt.Key_Space);
        compare(overlay.controller.videoEngine.toggleCalls, 0);
        keyClick(Qt.Key_Escape);
        tryCompare(button.menu, "visible", false);
        compare(overlay.controller.leaveCalls, 0);
    }

    function test_a_control_that_goes_gives_the_keys_back() {
        const overlay = makeQuietPlayer();
        overlay.controller.videoSession.skipIntroVisible = true;
        keyClick(Qt.Key_Tab);
        while (!overlay.skipIntroButton.activeFocus) {
            verify(focused() !== overlay.settingsButton);
            keyClick(Qt.Key_Tab);
        }
        keyClick(Qt.Key_Space);
        compare(overlay.controller.videoSession.skipIntroCalls, 1);
        wait(0);
        verify(!overlay.skipIntroButton.activeFocus);
        keyClick(Qt.Key_Space);
        compare(overlay.controller.videoEngine.toggleCalls, 1);
    }

    function test_an_error_is_spoken_and_gives_the_focus_to_retry() {
        const overlay = makeQuietPlayer();
        const controller = overlay.controller;
        mouseMove(overlay, 100, 100);
        mouseClick(overlay.settingsButton);
        reader.spoken();
        controller.videoError = "The server could not deliver this video.";
        tryCompare(overlay.retryButton, "activeFocus", true);
        wait(20);
        compare(reader.spoken(), ["The server could not deliver this video."]);
        const card = reader.read(overlay.errorPanel);
        compare(card.role, "Dialog");
        compare(card.name, "This video could not be played");
        keyClick(Qt.Key_Return);
        compare(controller.retryCalls, 1);

        controller.videoError = "";
        tryCompare(overlay.retryButton, "activeFocus", false);
        keyClick(Qt.Key_Space);
        compare(controller.videoEngine.toggleCalls, 1);
    }

    /** The player at the smallest size of the window, below its title bar. */
    function makeSmallPlayer(scale) {
        const place = createTemporaryObject(placeComponent, testCase.Window.window.contentItem, {
            width: DesktopTheme.layout.windowMinWidth, height: DesktopTheme.layout.windowMinHeight - 32 });
        DesktopTheme.textScale = scale;
        const overlay = createTemporaryObject(overlayComponent, place, { controller: makeController(place) });
        wait(0);
        return overlay;
    }

    Component { id: placeComponent; Item {} }

    function isInside(item, area) {
        const place = item.mapToItem(area, 0, 0);
        return place.x >= -0.5 && place.y >= -0.5 && place.x + item.width <= area.width + 0.5 && place.y + item.height <= area.height + 0.5;
    }

    function test_an_error_of_any_length_leaves_retry_in_the_window() {
        const overlay = makeSmallPlayer(1.3);
        overlay.controller.videoError = "The encoder failed: " + "/storage/media/averyveryveryveryveryveryveryveryveryverylongpathwithoutanyspace.mkv ".repeat(20);
        tryCompare(overlay.retryButton, "activeFocus", true);
        verify(isInside(overlay.errorPanel, overlay));
        verify(isInside(overlay.retryButton, overlay.errorPanel));
        verify(isInside(overlay.errorBackButton, overlay.errorPanel));
        verify(overlay.errorText.contentWidth <= overlay.errorText.width);

        // The keys that change the volume of a film read the message on.
        const view = overlay.errorScroller.flickableItem;
        verify(view.contentHeight > view.height);
        keyClick(Qt.Key_Down);
        verify(view.contentY > 0);
        keyClick(Qt.Key_End);
        fuzzyCompare(view.contentY, view.contentHeight - view.height, 1);
        compare(overlay.controller.videoEngine.volumeCalls, 0);

        overlay.controller.videoError = "Not found.";
        tryVerify(() => overlay.errorPanel.height < 300);
        compare(overlay.errorScroller.height, overlay.errorText.height);
    }

    function test_up_next_stands_above_the_controls_however_much_they_say() {
        const controller = makeController(testCase.Window.window.contentItem);
        const session = controller.videoSession;
        const overlay = makeOverlay(controller);
        session.nextEpisodeTitle = longName;
        wait(0);
        const bottom = () => overlay.countdownCard.y + overlay.countdownCard.height;
        verify(bottom() <= overlay.controlsBar.y);
        const before = overlay.controlsBar.y;
        session.qualityMessage = "The chosen quality is not available for this video, so it plays in Auto quality.";
        session.notice = longName.repeat(8);
        tryVerify(() => overlay.controlsBar.y < before);
        verify(bottom() <= overlay.controlsBar.y);
        verify(overlay.countdownTitleText.lineCount <= 3);
        // The message is read in full, unless it is longer than any of the client's own.
        compare(overlay.playbackNoticeText.lineCount, 3);
        session.notice = longName.repeat(3);
        tryVerify(() => !overlay.playbackNoticeText.truncated);
        compare(overlay.playbackNoticeText.lineCount, 2);
    }

    function test_the_times_stay_in_a_small_window_data() {
        return [{ tag: "normal text", scale: 1 }, { tag: "larger text", scale: 1.3 }];
    }

    function test_the_times_stay_in_a_small_window(data) {
        const overlay = makeSmallPlayer(data.scale);
        const engine = overlay.controller.videoEngine;
        engine.duration = 11000;
        engine.position = 5025;
        overlay.controller.videoSession.chapters = [{ start: 0, end: 11000, title: longName }];
        wait(50);
        verify(isInside(overlay.positionTextLabel, overlay));
        verify(isInside(overlay.durationTextLabel, overlay));
        compare(overlay.remainingText.text, "−1:39:35");
        verify(isInside(overlay.remainingText, overlay));
        for (const button of [overlay.playPauseButton, overlay.fullscreenButton]) verify(isInside(button, overlay));

        // A length that nobody knows is none.
        engine.duration = 0;
        wait(0);
        verify(!overlay.durationTextLabel.visible);
        verify(!overlay.remainingText.visible);
    }

    function test_the_list_of_chapters_opens_at_the_current_one() {
        const controller = makeController(testCase.Window.window.contentItem);
        const overlay = makeOverlay(controller);
        controller.videoEngine.duration = 10800;
        controller.videoEngine.position = 5025;
        controller.videoSession.chapters = Array.from({ length: 60 }, (_, i) => ({ start: i * 180, end: (i + 1) * 180, title: "رحلة " + i }));
        openPanel(overlay, overlay.chaptersButton);
        const row = overlay.chaptersPanel.chapterButtons.itemAt(27);
        compare(overlay.chaptersPanel.currentIndex, 27);
        tryVerify(() => isInside(row, overlay.sidePanel));
        // They can come later than the panel.
        const chapters = controller.videoSession.chapters;
        controller.videoSession.chapters = [];
        wait(0);
        controller.videoSession.chapters = chapters;
        tryVerify(() => isInside(overlay.chaptersPanel.chapterButtons.itemAt(27), overlay.sidePanel));
        // The time stands before a name that is read from right to left.
        compare(overlay.chaptersPanel.chapterButtons.itemAt(27).text, "1:21:00 · \u2068رحلة 27\u2069");
        overlay.closePanel();

        controller.videoEngine.position = 0;
        openPanel(overlay, overlay.chaptersButton);
        tryVerify(() => isInside(overlay.chaptersPanel.chapterButtons.itemAt(0), overlay.sidePanel));
    }

    function test_skip_intro_comes_and_goes_without_moving_the_controls() {
        const overlay = makeQuietPlayer();
        const session = overlay.controller.videoSession;
        const before = overlay.controlsBar.y;
        session.skipIntroVisible = true;
        wait(50);
        compare(overlay.controlsBar.y, before);
        const button = overlay.skipIntroButton;
        compare(button.x + button.width, overlay.width - 16);
        verify(button.y + button.height < before);
        overlay.openPanel("chapters");
        verify(button.x + button.width < overlay.sidePanel.x);
        session.countdownVisible = true;
        verify(button.x + button.width < overlay.countdownCard.x);
        // It stays while it is offered, also without the controls, and stands at the edge then.
        overlay.closePanel();
        session.countdownVisible = false;
        overlay.chromeVisible = false;
        tryCompare(overlay.chromeLayer, "visible", false);
        compare(button.y + button.height, overlay.height - 16);
        mouseClick(button);
        compare(session.skipIntroCalls, 1);
    }

    function test_all_controls_fit_in_a_small_window_data() {
        return [{ tag: "normal text", scale: 1 }, { tag: "larger text", scale: 1.3 }];
    }

    function test_all_controls_fit_in_a_small_window(data) {
        const overlay = makeSmallPlayer(data.scale);
        overlay.controller.discMenu.titlePlaying = true;
        wait(50);
        verify(overlay.discPopupButton.visible);
        const row = [overlay.seekBackButton, overlay.playPauseButton, overlay.volumeTextLabel, overlay.discPopupButton,
                     overlay.discMenuButton, overlay.chaptersButton, overlay.fullscreenButton];
        let last = 0;
        for (const control of row) {
            const left = control.mapToItem(overlay, 0, 0).x;
            verify(left >= last);
            last = left + control.width;
        }
        verify(last <= overlay.width - 16);
    }

    function test_the_settings_say_how_the_film_comes_and_only_while_they_are_open() {
        const overlay = makeQuietPlayer();
        const controller = overlay.controller;
        compare(overlay.deliveryText.text, "");
        overlay.openPanel("settings");
        compare(overlay.deliveryText.text, "Direct play\n1920×1080 · HEVC");
        controller.videoSession.deliveryLabel = "Transcoding";
        compare(overlay.deliveryText.text, "Transcoding\n1920×1080 · HEVC");
        controller.videoSession.deliveryLabel = "";
        controller.videoEngine.informationLine = "";
        verify(!overlay.deliveryText.visible);
    }

    function test_the_texts_and_the_track_stand_in_one_line() {
        const overlay = makeQuietPlayer();
        wait(50);
        const left = item => Math.round(item.mapToItem(overlay, 0, 0).x);
        const track = overlay.seekSlider.control.background;
        compare(left(track), left(overlay.chapterText));
        compare(left(track) + track.width, overlay.width - left(track));
        const sign = overlay.backButton.icon;
        compare(left(sign), left(track));
    }

    function test_a_tooltip_names_the_key_and_the_reader_hears_it_once() {
        const overlay = makeQuietPlayer({ fullscreen: true });
        compare(overlay.fullscreenButton.iconName, "exit-fullscreen");
        const read = reader.read(overlay.fullscreenButton);
        compare(read.name, "Exit full screen");
        compare(read.description, "F");
        compare(reader.read(overlay.seekBackButton).description, "Left");
        compare(reader.read(overlay.remainingText).name, "1:30 remaining");
        mouseMove(overlay.fullscreenButton);
        tryVerify(() => shownTexts(overlay).indexOf("Exit full screen (F)") >= 0);
    }

    function shownTexts(item, into) {
        const texts = into || [];
        if (!item.visible) return texts;
        if (item.text !== undefined && item.truncated !== undefined) texts.push(String(item.text));
        for (const child of item.children) shownTexts(child, texts);
        return texts;
    }

    function test_a_held_key_switches_once_and_skips_again() {
        const overlay = makeQuietPlayer();
        const controller = overlay.controller;
        const hold = key => {
            keyPress(key);
            for (let i = 0; i < 3; ++i) held.repeat(focused(), key);
            keyRelease(key);
        };
        hold(Qt.Key_Space);
        compare(controller.videoEngine.toggleCalls, 1);
        hold(Qt.Key_F);
        compare(controller.fullscreenCalls, 1);
        hold(Qt.Key_M);
        compare(controller.videoEngine.volumeCalls, 1);
        hold(Qt.Key_Right);
        compare(controller.videoSession.seekRelativeCalls, 4);
        // One Escape closes the panel and not the film as well.
        overlay.openPanel("settings");
        hold(Qt.Key_Escape);
        verify(!overlay.sidePanel.visible);
        compare(controller.leaveCalls, 0);
    }

    function test_up_next_is_spoken_once_and_escape_or_its_button_cancels_it() {
        const overlay = makeQuietPlayer({ fullscreen: true });
        const controller = overlay.controller;
        const session = controller.videoSession;
        reader.spoken();
        session.countdownVisible = true;
        let spoken = [];
        for (let seconds = 8; seconds > 5; --seconds) {
            session.countdownSeconds = seconds;
            wait(20);
            spoken = spoken.concat(reader.spoken());
        }
        compare(spoken.length, 1);
        verify(spoken[0].startsWith("Up next: Episode 2"), spoken[0]);

        keyClick(Qt.Key_Escape);
        compare(session.cancelCalls, 1);
        compare(controller.fullscreenCalls, 0);
        keyClick(Qt.Key_Escape);
        compare(controller.fullscreenCalls, 1);

        session.countdownVisible = true;
        controller.videoEngine.clientMessage("key", ["escape"]);
        compare(session.cancelCalls, 2);

        session.countdownVisible = true;
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        compare(overlay.countdownCancelButton.activeFocus, true);
        keyClick(Qt.Key_Return);
        compare(session.cancelCalls, 3);
        compare(controller.leaveCalls, 0);
    }

    function test_what_appears_beside_the_film_is_spoken_data() {
        return [
            { tag: "resumed", change: controller => controller.videoSession.resumedAt = 754, text: "Resumed at 12:34" },
            { tag: "intro", change: controller => controller.videoSession.skipIntroVisible = true, text: "Skip intro is available." },
            { tag: "notice", change: controller => controller.videoSession.notice = "The subtitle could not be loaded.", text: "The subtitle could not be loaded." },
            { tag: "quality", change: controller => controller.videoSession.qualityMessage = "It plays in Auto quality.", text: "It plays in Auto quality." },
            { tag: "credit", change: controller => controller.playbackCreditWarning = "Alice gets no credit.", text: "Alice gets no credit." },
            { tag: "waiting", change: controller => controller.videoEngine.waiting = { cause: "stall", stage: "", startedAt: Date.now() - 3100 }, text: "Waiting for the server…" }
        ];
    }

    function test_what_appears_beside_the_film_is_spoken(data) {
        const overlay = makeQuietPlayer({ chromeAutoHideMs: 60 });
        wait(0);
        reader.spoken();
        data.change(overlay.controller);
        wait(20);
        compare(reader.spoken(), [data.text]);
        // The controls that hide and return with it say nothing new.
        overlay.controller.videoEngine.waiting = {};
        tryCompare(overlay, "chromeVisible", false);
        mouseMove(overlay, 200, 200);
        mouseMove(overlay, 240, 200);
        compare(overlay.chromeVisible, true);
        wait(20);
        compare(reader.spoken(), []);
    }

    /** QtTest keeps two mouse clicks too far apart in time for a double click, but not two taps. */
    function doubleTap(item, x, y) {
        const touch = touchEvent(item);
        for (let i = 0; i < 2; ++i) {
            touch.press(1, item, x, y).commit();
            touch.release(1, item, x, y).commit();
        }
        wait(20);
    }

    function test_a_double_click_on_the_picture_fills_the_screen_without_a_pause() {
        const overlay = makeQuietPlayer();
        const controller = overlay.controller;
        doubleTap(overlay, 700, 400);
        compare(controller.fullscreenCalls, 1);
        mouseClick(overlay, 700, 400);
        compare(controller.videoEngine.toggleCalls, 0);
        compare(controller.fullscreenCalls, 1);
    }

    function test_a_click_on_the_picture_takes_the_keys_from_a_control() {
        const overlay = makeQuietPlayer({ chromeAutoHideMs: 60 });
        keyClick(Qt.Key_Tab);
        compare(overlay.backButton.activeFocus, true);
        mouseClick(overlay, 700, 400);
        compare(overlay.backButton.activeFocus, false);
        tryCompare(overlay, "chromeVisible", false);
    }

    function test_the_wheel_over_the_picture_changes_the_volume_in_steps() {
        const overlay = makeQuietPlayer({ chromeAutoHideMs: 60 });
        const engine = overlay.controller.videoEngine;
        tryCompare(overlay, "chromeVisible", false);
        mouseWheel(overlay, 700, 400, 0, 120);
        fuzzyCompare(engine.volume, 0.85, 0.001);
        compare(overlay.chromeVisible, true);
        mouseWheel(overlay, 700, 400, 0, -240);
        fuzzyCompare(engine.volume, 0.75, 0.001);

        // A touchpad turns a little at a time.
        const calls = engine.volumeCalls;
        for (let i = 0; i < 7; ++i) mouseWheel(overlay, 700, 400, 0, 15);
        compare(engine.volumeCalls, calls);
        mouseWheel(overlay, 700, 400, 0, 15);
        fuzzyCompare(engine.volume, 0.8, 0.001);
        // Turning back begins anew instead of undoing the rest.
        mouseWheel(overlay, 700, 400, 0, 105);
        mouseWheel(overlay, 700, 400, 0, -120);
        fuzzyCompare(engine.volume, 0.75, 0.001);
    }

    function test_the_mouse_reaches_no_picture_through_what_lies_on_it_data() {
        const over = name => overlay => findChild(overlay, name);
        return [
            { tag: "a button", item: overlay => findChild(overlay, "desktopPlayerSeekForward") },
            { tag: "header", item: over("desktopPlayerTitle") },
            { tag: "console", item: over("desktopPlayerChapter") },
            { tag: "side panel", panel: "settings", item: over("desktopPlayerPanel") },
            { tag: "chapters", panel: "chapters", item: overlay => overlay.chaptersPanel.chapterButtons.itemAt(1) },
            { tag: "up next", prepare: controller => controller.videoSession.countdownVisible = true, item: over("desktopPlayerCountdownTitle") },
            { tag: "skip intro", prepare: controller => controller.videoSession.skipIntroVisible = true, item: over("desktopPlayerSkipIntro") },
            { tag: "error card", prepare: controller => controller.videoError = "It failed.", item: over("desktopPlayerErrorMessage") },
            { tag: "beside the error card", prepare: controller => controller.videoError = "It failed.", item: over("desktopPlayerVideoSurface") },
            { tag: "disc menu", prepare: controller => {
                controller.discMenu.overlayImage = "file:///tmp/disc-overlay-1.png";
                controller.discMenu.overlayVisible = true;
            }, item: over("desktopDiscMenuPointer") },
            { tag: "beside the disc menu", prepare: controller => {
                controller.discMenu.overlay = { revision: 1, width: 640, height: 720, popup: false };
                controller.discMenu.overlayImage = "file:///tmp/disc-overlay-1.png";
                controller.discMenu.overlayVisible = true;
            }, item: over("desktopDiscMenuOverlay"), x: 4 }
        ];
    }

    function test_the_mouse_reaches_no_picture_through_what_lies_on_it(data) {
        const overlay = makeQuietPlayer();
        const controller = overlay.controller;
        if (data.prepare) data.prepare(controller);
        if (data.panel) overlay.openPanel(data.panel);
        wait(0);
        verify(waitForPolish(testCase.Window.window));
        const item = data.item(overlay);
        verify(item !== null);
        const x = data.x || item.width / 2;
        const volume = controller.videoEngine.volume;
        mouseWheel(item, x, item.height / 2, 0, 240);
        mouseClick(item, x, item.height / 2, Qt.RightButton);
        compare(findChild(overlay, "desktopPlayerMenu").opened, false);
        doubleTap(item, x, item.height / 2);
        compare(controller.fullscreenCalls, 0);
        compare(controller.videoEngine.volume, volume);
        compare(controller.videoEngine.toggleCalls, 0);
    }

    function openedMenu(overlay) {
        const menu = findChild(overlay, "desktopPlayerMenu");
        tryCompare(menu, "opened", true);
        return menu;
    }

    function menuLabels(menu) { return menu.model.filter(entry => !entry.separator).map(entry => entry.label); }

    function choose(overlay, id) {
        mouseClick(overlay, 700, 400, Qt.RightButton);
        const menu = openedMenu(overlay);
        menu.triggerIndex(menu.model.findIndex(entry => entry.id === id));
        tryCompare(menu, "visible", false);
    }

    function test_a_right_click_opens_the_main_actions_of_the_player() {
        const overlay = makeQuietPlayer({ chromeAutoHideMs: 60 });
        const controller = overlay.controller;
        mouseClick(overlay, 700, 400, Qt.RightButton);
        const menu = openedMenu(overlay);
        compare(menuLabels(menu), ["Pause", "Full screen", "Audio and subtitles", "Chapters", "Close"]);
        verify(menu.model.filter(entry => entry.icon).length <= 3);
        wait(150);
        compare(overlay.chromeVisible, true);
        keyClick(Qt.Key_Escape);
        tryCompare(menu, "visible", false);
        compare(controller.leaveCalls, 0);
        tryCompare(overlay, "chromeVisible", false);

        choose(overlay, "play");
        compare(controller.videoEngine.toggleCalls, 1);
        choose(overlay, "fullscreen");
        compare(controller.fullscreenCalls, 1);
        choose(overlay, "settings");
        compare(overlay.panel, "settings");
        compare(overlay.sidePanel.activeFocus, true);
        choose(overlay, "chapters");
        compare(overlay.panel, "chapters");
        overlay.closePanel();
        choose(overlay, "close");
        compare(controller.leaveCalls, 1);

        overlay.fullscreen = true;
        controller.videoSession.chapters = [];
        mouseClick(overlay, 700, 400, Qt.RightButton);
        compare(menuLabels(openedMenu(overlay)), ["Play", "Exit full screen", "Audio and subtitles", "Close"]);
    }

    function test_the_keyboard_opens_the_menu_and_f11_fills_the_screen() {
        const overlay = makeQuietPlayer();
        const controller = overlay.controller;
        for (const press of [[Qt.Key_Menu, Qt.NoModifier], [Qt.Key_F10, Qt.ShiftModifier]]) {
            keyClick(press[0], press[1]);
            const menu = openedMenu(overlay);
            tryVerify(() => menu.listView.currentItem !== null && menu.listView.currentItem.Accessible.name.length > 0);
            keyClick(Qt.Key_Down);
            keyClick(Qt.Key_Return);
            tryCompare(menu, "visible", false);
        }
        compare(controller.fullscreenCalls, 2);
        keyClick(Qt.Key_F11);
        compare(controller.fullscreenCalls, 3);
        overlay.openPanel("settings");
        keyClick(Qt.Key_F11);
        compare(controller.fullscreenCalls, 4);
        // The controls of a panel may have a menu themselves.
        overlay.settingsPanel.audioCombo.forceActiveFocus();
        keyClick(Qt.Key_Menu);
        compare(findChild(overlay, "desktopPlayerMenu").opened, false);
    }

    function test_the_menu_takes_the_keys_that_arrive_through_mpv() {
        const overlay = makeQuietPlayer({ fullscreen: true });
        const controller = overlay.controller;
        const press = name => controller.videoEngine.clientMessage("key", [name]);
        const volume = controller.videoEngine.volume;
        press("menu");
        const menu = openedMenu(overlay);
        press("down");
        press("enter");
        tryCompare(menu, "visible", false);
        compare(controller.fullscreenCalls, 1);
        press("menu");
        openedMenu(overlay);
        press("escape");
        tryCompare(menu, "visible", false);
        compare(controller.fullscreenCalls, 1);
        compare(controller.leaveCalls, 0);
        compare(controller.videoEngine.volume, volume);
    }

    function test_a_panel_opens_with_the_focus_at_its_top() {
        const overlay = makeQuietPlayer();
        overlay.openPanel("settings");
        overlay.settingsPanel.audioCombo.forceActiveFocus();
        overlay.openPanel("chapters");
        keyClick(Qt.Key_Space);
        compare(overlay.settingsPanel.audioCombo.popup.visible, false);
        keyClick(Qt.Key_Tab);
        compare(overlay.sidePanel.closeButton.activeFocus, true);
        keyClick(Qt.Key_Tab);
        compare(overlay.chaptersPanel.chapterButtons.itemAt(0).activeFocus, true);
    }

    PointerShape { id: pointer }

    function test_each_control_shows_the_hand_and_the_picture_does_not() {
        const overlay = makeQuietPlayer();
        overlay.controller.videoSession.skipIntroVisible = true;
        overlay.controller.videoSession.countdownVisible = true;
        verify(waitForPolish(testCase.Window.window));
        const over = (item, x, y) => {
            mouseMove(item, x - 3, y);
            mouseMove(item, x, y);
            return pointer.over(item);
        };
        for (const control of [overlay.playPauseButton, overlay.backButton, overlay.skipIntroButton, overlay.countdownCancelButton,
                               overlay.volumeSlider, overlay.seekSlider]) {
            compare(over(control, control.width / 2, control.height / 2), Qt.PointingHandCursor, control.objectName);
        }
        compare(over(overlay, 700, 400), Qt.ArrowCursor);
        compare(over(overlay.chapterText, 5, 5), Qt.ArrowCursor);
    }

    function test_the_panels_tell_a_reader_what_they_hold_and_what_is_set() {
        const overlay = makeQuietPlayer();
        overlay.controller.videoSession.selectedSubtitleKey = "s1";
        overlay.openPanel("chapters");
        compare(reader.read(overlay.sidePanel).name, "Chapters");
        compare(reader.read(focused()).name, "Chapters");
        const rows = [0, 1, 2].map(index => overlay.chaptersPanel.chapterButtons.itemAt(index));
        compare(rows.map(row => row.icon.opacity), [1, 0, 0]);
        verify(reader.read(rows[0]).states.includes("checked"));
        verify(!reader.read(rows[1]).states.includes("checked"));

        overlay.openPanel("settings");
        compare(reader.read(overlay.sidePanel).name, "Settings");
        const settings = overlay.settingsPanel;
        compare(reader.read(settings.audioTiming.laterButton).name, "Later: Audio timing");
        compare(reader.read(settings.subtitleTiming.laterButton).name, "Later: Subtitle timing");
        wait(0);
        reader.spoken();
        settings.audioTiming.laterButton.clicked();
        wait(0);
        compare(reader.spoken(), ["+100 ms"]);
    }

    function test_escape_leads_out_of_a_disc_menu_from_the_inside() {
        const overlay = makeQuietPlayer({ fullscreen: true });
        const controller = overlay.controller;
        const menu = controller.discMenu;
        overlay.fullscreenRequested.connect(() => overlay.fullscreen = false);
        menu.titlePlaying = true;
        menu.overlay = { revision: 2, width: 1920, height: 1080, popup: true };
        menu.overlayVisible = true;
        // The way out is the same from a button of the menu.
        keyClick(Qt.Key_Tab);
        compare(overlay.discMenuOverlay.closeButton.activeFocus, true);
        keyClick(Qt.Key_Escape);
        compare(menu.popupSeconds, [30]);
        menu.overlay = { revision: 3, width: 1920, height: 1080, popup: false };
        keyClick(Qt.Key_Escape);
        compare(menu.returnCalls, 1);
        menu.titlePlaying = false;
        keyClick(Qt.Key_Escape);
        compare(controller.fullscreenCalls, 1);
        compare(menu.closeCalls, 0);
        keyClick(Qt.Key_Escape);
        compare(menu.closeCalls, 1);
        compare(controller.leaveCalls, 1);
        wait(0);
        verify(overlay.activeFocus);
    }

    function test_a_disc_menu_speaks_its_state_and_offers_the_film_after_an_error() {
        const overlay = makeQuietPlayer();
        const menu = overlay.controller.discMenu;
        reader.spoken();
        menu.accepting = false;
        menu.overlayVisible = true;
        wait(20);
        compare(reader.spoken(), ["Preparing the disc menu…"]);
        menu.notice = "This disc asks for another player.";
        wait(20);
        compare(reader.spoken(), ["This disc asks for another player."]);
        menu.errorMessage = "The disc menu stopped working.";
        tryCompare(overlay.discMenuOverlay.playFeatureButton, "activeFocus", true);
        wait(20);
        compare(reader.spoken(), ["The disc menu stopped working."]);
        keyClick(Qt.Key_Return);
        compare(overlay.controller.playFeatureCalls, 1);
    }
}
