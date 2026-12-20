pragma ComponentBehavior: Bound
import QtQuick
import QtTest
import Baander.Screens

TestCase {
    id: testCase
    name: "PlayerScreen"
    when: windowShown
    width: 1728
    height: 972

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

    Component {
        id: playerComponent
        PlayerScreen {
            width: 1600
            height: 900
            title: "Severance"
            position: 25
            duration: 100
            informationLine: "HDR · decoder vaapi · 23.976 Hz · 3 dropped frames"
            audioTracks: [
                { key: "a-en", label: "English · TRUEHD · 6 ch", selected: true },
                { key: "a-da", label: "Danish · AC3 · 2 ch", selected: false }
            ]
            subtitleTracks: [
                { key: "s-en", label: "English · SDH", selected: false },
                { key: "s-da", label: "Danish", selected: false }
            ]
            selectedAudioKey: "a-en"
            selectedSubtitleKey: "s-en"
        }
    }

    Component {
        id: playerWithEngineComponent
        PlayerScreen {
            width: 1600
            height: 900
            engine: fakeEngine
        }
    }

    QtObject {
        id: fakeEngine
        property string title: "Severance"
        property string informationLine: "HDR · decoder vaapi · 23.976 Hz · 3 dropped frames"
        property real position: 50
        property real duration: 100
        property bool paused: false
        property int toggleCount: 0
        property real volume: 0.5
        property bool sourceQualityAvailable: false
        property string qualityTier: ""
        property string deliveryKind: ""
        signal clientMessage(string name, var args)

        function sendKey(name) {
            clientMessage("key", [name]);
        }

        function togglePause() {
            toggleCount += 1;
            paused = !paused;
        }

        function setVolume(value) {
            volume = Math.max(0, Math.min(1, value));
        }
    }

    function test_hidden_right_seeks_and_ok_shows_chrome() {
        const screen = create(playerComponent, { chromeVisible: false });
        verify(screen !== null);
        wait(0);
        const deltas = [];
        screen.seekRelativeRequested.connect(function(delta) { deltas.push(delta); });

        pressKey(Qt.Key_Right);
        compare(deltas.length, 1);
        compare(deltas[0], 10);
        verify(!screen.chromeVisible);

        pressKey(Qt.Key_Left);
        compare(deltas.length, 2);
        compare(deltas[1], -10);
        verify(!screen.chromeVisible);

        pressKey(Qt.Key_Return);
        verify(screen.chromeVisible);
        verify(screen.backButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
    }

    function test_first_back_hides_chrome_and_second_leaves_player() {
        const screen = create(playerComponent);
        verify(screen !== null);
        wait(0);
        let leaves = 0;
        screen.backRequested.connect(function() { leaves += 1; });
        verify(screen.backButton.activeFocus);

        pressKey(Qt.Key_Escape);
        verify(!screen.chromeVisible);
        compare(leaves, 0);
        verify(screen.activeFocus);

        pressKey(Qt.Key_Escape);
        compare(leaves, 1);
        verify(!screen.chromeVisible);
    }

    function test_skip_intro_takes_focus_and_ok_skips() {
        const screen = create(playerComponent);
        verify(screen !== null);
        wait(0);
        let skips = 0;
        screen.skipIntroRequested.connect(function() { skips += 1; });

        screen.skipIntroVisible = true;
        wait(0);
        verify(screen.skipIntroButton.visible);
        verify(screen.chromeVisible);
        verify(screen.skipIntroButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);

        pressKey(Qt.Key_Return);
        compare(skips, 1);

        screen.skipIntroVisible = false;
        wait(0);
        verify(!screen.skipIntroButton.visible);
    }

    function test_countdown_takes_focus_when_it_appears() {
        const screen = create(playerComponent);
        verify(screen !== null);
        wait(0);
        let cancelled = 0;
        screen.countdownCancelled.connect(function() { cancelled += 1; });

        screen.nextEpisodeTitle = "Episode 2";
        screen.countdownSeconds = 10;
        screen.countdownVisible = true;
        wait(0);
        verify(screen.countdownCard.visible);
        verify(screen.countdownCancelButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(screen.countdownTitleText.text, "Up next: Episode 2");
        compare(screen.countdownSecondsText.text, "Starts in 10s");

        pressKey(Qt.Key_Return);
        compare(cancelled, 1);
    }

    function test_chrome_arrows_move_focus_among_controls() {
        const screen = create(playerComponent);
        verify(screen !== null);
        wait(0);
        verify(screen.backButton.activeFocus);
        compare(visibleFocusRings(screen), 1);

        pressKey(Qt.Key_Right);
        verify(screen.audioButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.subtitleButton.activeFocus);
        pressKey(Qt.Key_Left);
        verify(screen.audioButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);
    }

    function test_panels_open_choose_and_toggle_closed() {
        const screen = create(playerComponent);
        verify(screen !== null);
        wait(0);
        const chosenAudio = [];
        const chosenSubtitles = [];
        screen.audioTrackChosen.connect(function(key) { chosenAudio.push(key); });
        screen.subtitleTrackChosen.connect(function(key) { chosenSubtitles.push(key); });

        screen.audioButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        verify(screen.audioPanel.open);
        compare(screen.audioPanel.optionRepeater.count, 2);
        verify(screen.audioPanel.optionRepeater.itemAt(0).activeFocus);
        pressKey(Qt.Key_Down);
        verify(screen.audioPanel.optionRepeater.itemAt(1).activeFocus);
        pressKey(Qt.Key_Return);
        verify(!screen.audioPanel.open);
        compare(chosenAudio.length, 1);
        compare(chosenAudio[0], "a-da");
        verify(screen.audioButton.activeFocus);

        pressKey(Qt.Key_Return);
        verify(screen.audioPanel.open);
        pressKey(Qt.Key_Escape);
        verify(!screen.audioPanel.open);
        verify(screen.audioButton.activeFocus);

        pressKey(Qt.Key_Right);
        verify(screen.subtitleButton.activeFocus);
        pressKey(Qt.Key_Return);
        verify(screen.subtitlePanel.open);
        compare(screen.subtitlePanel.optionRepeater.count, 3);
        compare(screen.subtitlePanel.model[0].key, "off");
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        verify(screen.subtitlePanel.optionRepeater.itemAt(2).activeFocus);
        pressKey(Qt.Key_Return);
        verify(!screen.subtitlePanel.open);
        compare(chosenSubtitles.length, 1);
        compare(chosenSubtitles[0], "s-da");
    }

    function test_quality_selector_lists_choices_and_hides_unavailable_source() {
        const qualityChoices = [
            { id: "source", label: "Source (1080p)", height: 1080 },
            { id: "720p", label: "720p", height: 720 },
            { id: "1080p", label: "1080p", height: 1080 }
        ];
        const screen = create(playerComponent, {
            qualityChoices: qualityChoices,
            selectedQualityKey: "auto"
        });
        verify(screen !== null);
        wait(0);
        verify(screen.qualityButton.visible);
        compare(screen.qualityOptions.length, 3);
        compare(screen.qualityOptions[0].key, "auto");
        compare(screen.qualityOptions[1].key, "1080p");
        compare(screen.qualityOptions[2].key, "720p");

        const chosen = [];
        screen.qualityChosen.connect(function(key) { chosen.push(key); });
        screen.qualityButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        verify(screen.qualityPanel.open);
        compare(screen.qualityPanel.optionRepeater.count, 3);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Return);
        verify(!screen.qualityPanel.open);
        compare(chosen.length, 1);
        compare(chosen[0], "1080p");
        verify(screen.qualityButton.activeFocus);

        fakeEngine.sourceQualityAvailable = false;
        fakeEngine.qualityTier = "";
        const withEngine = create(playerWithEngineComponent, { qualityChoices: qualityChoices });
        verify(withEngine !== null);
        wait(0);
        compare(withEngine.qualityOptions.length, 3);
        fakeEngine.sourceQualityAvailable = true;
        wait(0);
        compare(withEngine.qualityOptions.length, 4);
        compare(withEngine.qualityOptions[1].key, "source");
        compare(withEngine.qualityOptions[1].label, "Source (1080p)");
        compare(withEngine.qualityOptions[2].key, "1080p");
        compare(withEngine.qualityOptions[2].label, "1080p · Transcode");
        compare(withEngine.qualityOptions[3].key, "720p");
        compare(withEngine.qualityOptions[3].label, "720p · Transcode");
        fakeEngine.deliveryKind = "original";
        wait(0);
        compare(withEngine.qualityButton.text, "Quality: Auto · Direct play");
        fakeEngine.deliveryKind = "encoded";
        wait(0);
        compare(withEngine.qualityButton.text, "Quality: Auto · Transcoding");
        fakeEngine.deliveryKind = "copy";
        wait(0);
        compare(withEngine.qualityButton.text, "Quality: Auto · Direct stream");
        fakeEngine.sourceQualityAvailable = false;
        fakeEngine.deliveryKind = "";
        wait(0);
        compare(withEngine.qualityOptions.length, 3);
    }

    function test_media_play_pause_keys_toggle_playback() {
        const screen = create(playerWithEngineComponent);
        verify(screen !== null);
        wait(0);
        fakeEngine.paused = false;
        fakeEngine.toggleCount = 0;

        pressKey(Qt.Key_MediaTogglePlayPause);
        compare(fakeEngine.toggleCount, 1);
        compare(fakeEngine.paused, true);

        pressKey(Qt.Key_MediaPause);
        compare(fakeEngine.toggleCount, 1);
        pressKey(Qt.Key_MediaPlay);
        compare(fakeEngine.toggleCount, 2);
        compare(fakeEngine.paused, false);
    }

    function test_information_line_title_progress_and_engine_key_seam() {
        const screen = create(playerWithEngineComponent);
        verify(screen !== null);
        wait(0);
        const deltas = [];
        screen.seekRelativeRequested.connect(function(delta) { deltas.push(delta); });

        compare(screen.titleText.text, "Severance");
        compare(screen.informationLineText.text,
                "HDR · decoder vaapi · 23.976 Hz · 3 dropped frames");
        compare(screen.progressFraction, 0.5);
        compare(screen.progressFill.width, screen.progressBar.width * 0.5);
        compare(screen.backButton.text, "Back");

        screen.chromeVisible = false;
        wait(0);
        fakeEngine.sendKey("right");
        wait(0);
        compare(deltas.length, 1);
        compare(deltas[0], 10);
        verify(!screen.chromeVisible);

        fakeEngine.sendKey("enter");
        wait(0);
        verify(screen.chromeVisible);
        verify(screen.backButton.activeFocus);
    }

    function test_volume_controls_show_and_adjust_engine_volume() {
        const screen = create(playerWithEngineComponent);
        verify(screen !== null);
        wait(0);
        compare(screen.volumeTextLabel.text, "Volume 50%");
        verify(screen.backButton.activeFocus);

        pressKey(Qt.Key_Right);
        verify(screen.audioButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.subtitleButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.volumeDownButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);
        pressKey(Qt.Key_Return);
        fuzzyCompare(fakeEngine.volume, 0.45, 0.0001);
        compare(screen.volumeTextLabel.text, "Volume 45%");

        pressKey(Qt.Key_Right);
        verify(screen.volumeUpButton.activeFocus);
        pressKey(Qt.Key_Return);
        fuzzyCompare(fakeEngine.volume, 0.5, 0.0001);
        compare(screen.volumeTextLabel.text, "Volume 50%");

        screen.chromeVisible = false;
        wait(0);
        pressKey(Qt.Key_VolumeDown);
        fuzzyCompare(fakeEngine.volume, 0.45, 0.0001);
        compare(screen.volumeTextLabel.text, "Volume 45%");

        fakeEngine.volume = 0.99;
        wait(0);
        pressKey(Qt.Key_VolumeUp);
        fuzzyCompare(fakeEngine.volume, 1.0, 0.0001);
        compare(screen.volumeTextLabel.text, "Volume 100%");

        screen.chromeVisible = true;
        wait(0);
        screen.backButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        let leaves = 0;
        screen.backRequested.connect(function() { leaves += 1; });
        pressKey(Qt.Key_Escape);
        verify(!screen.chromeVisible);
        compare(leaves, 0);
    }
}
