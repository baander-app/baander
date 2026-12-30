import QtQuick
import QtTest
import Baander.Components
import Baander.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "PlayerScreen"
    when: windowShown
    width: 1920
    height: 1080

    Component {
        id: engineComponent
        QtObject {
            property string title: "A Light on Skerry Nine"
            property string state: "playing"
            property string informationLine: "HDR · decoder vaapi · 23.976 Hz · 3 dropped frames"
            property real position: 826
            property real duration: 3060
            property real bufferedUntil: 1100
            property bool paused: false
            property real volume: 0.5
            property var waiting: ({})
            property bool reconnecting: false
            property int toggles: 0
            property var seeks: []
            property real raised: 0
            signal clientMessage(string name, var args)
            signal finished()

            function sendKey(name) { clientMessage("key", [name]); }
            function togglePause() { toggles += 1; paused = !paused; }
            function setVolume(value) { volume = value; }
            function raiseSubtitles(share) { raised = share; }
            function seek(seconds) { seeks = seeks.concat([seconds]); position = seconds; }
            function seekRelative(seconds) { seek(position + seconds); }
        }
    }

    Component {
        id: sessionComponent
        QtObject {
            property string title: "A Light on Skerry Nine"
            property string state: "ready"
            property var audioTracks: [{ key: "a-da", label: "Dansk · DAN · AC3 · 5.1" }, { key: "a-en", label: "English · ENG · AAC · 2 ch" }]
            property var subtitleTracks: [{ key: "s-en", label: "English" }, { key: "s-da", label: "Dansk" }]
            property string selectedAudioKey: "a-da"
            property string selectedSubtitleKey: "off"
            property var qualityOptions: [{ key: "auto", label: "Auto" }, { key: "source", label: "Source (1080p)" }, { key: "720p", label: "720p" }]
            property string selectedQualityKey: "auto"
            property string qualityMessage: ""
            property string deliveryLabel: "Direct play"
            property string notice: ""
            property bool skipIntroVisible: false
            property bool countdownVisible: false
            property int countdownSeconds: 8
            property string nextEpisodeTitle: "Slack Water"
            property int skips: 0

            // As the client does it: a choice tells of all tracks anew.
            function selectAudioTrack(key) { selectedAudioKey = key; audioTracks = audioTracks.slice(); }
            function selectSubtitleTrack(key) { selectedSubtitleKey = key; subtitleTracks = subtitleTracks.slice(); }
            function selectQuality(key) { selectedQualityKey = key; qualityOptions = qualityOptions.slice(); }
            function skipIntro() { skips += 1; skipIntroVisible = false; }
            function cancelCountdown() { countdownVisible = false; }
        }
    }

    Component {
        id: playerComponent
        PlayerScreen {
            property int leaves: 0
            property var episodes: []
            width: 1920
            height: 1080
            facts: ({ name: "A Light on Skerry Nine", line: "Harbour Watch · Season 1 · Episode 3", hasPrevious: true, hasNext: true, reading: false })
            onBackRequested: leaves += 1
            onEpisodeRequested: direction => episodes = episodes.concat([direction])
        }
    }

    HeldKey { id: held }

    property var engine: null
    property var session: null

    function open(properties, engineProperties) {
        testCase.engine = createTemporaryObject(engineComponent, testCase, engineProperties || {});
        testCase.session = createTemporaryObject(sessionComponent, testCase);
        const parts = Object.assign({ engine: testCase.engine, session: testCase.session }, properties || {});
        const screen = createTemporaryObject(playerComponent, testCase.Window.window.contentItem, parts);
        verify(screen !== null);
        wait(0);
        return screen;
    }

    function focusItem() {
        return testCase.Window.window.activeFocusItem;
    }

    function pressKey(key, modifiers) {
        keyClick(key, modifiers || Qt.NoModifier);
        wait(0);
    }

    function hold(key) {
        keyPress(key);
        for (let i = 0; i < 3; ++i) held.repeat(focusItem(), key);
        keyRelease(key);
        wait(0);
    }

    function test_a_film_that_plays_opens_without_controls() {
        const screen = open();
        verify(!screen.consoleBar.visible);
        verify(!screen.titleBar.visible);
        verify(!screen.waitingNotice.visible);
        verify(screen.activeFocus);
    }

    function test_the_title_and_the_wait_stand_there_until_a_film_plays() {
        const screen = open({}, { state: "negotiating", waiting: { cause: "start" } });
        verify(screen.titleBar.visible);
        compare(screen.titleText.text, "A Light on Skerry Nine");
        compare(screen.titleLineText.text, "Harbour Watch · Season 1 · Episode 3");
        verify(!screen.consoleBar.visible);
        tryVerify(() => screen.waitingNotice.visible);
        compare(screen.waitingText.text, "Loading…");
        engine.reconnecting = true;
        compare(screen.waitingText.text, "Reconnecting…");

        engine.waiting = ({});
        engine.state = "playing";
        tryVerify(() => !screen.titleBar.visible);
        verify(!screen.waitingNotice.visible);
    }

    function test_ok_pauses_and_shows_the_controls_with_the_focus_on_pause() {
        const screen = open();
        pressKey(Qt.Key_Return);
        verify(engine.paused);
        verify(screen.consoleBar.visible);
        verify(screen.titleBar.visible);
        verify(screen.pauseButton.activeFocus);
        compare(screen.pauseButton.text, "Play");
        pressKey(Qt.Key_Return);
        verify(!engine.paused);
        compare(screen.pauseButton.text, "Pause");
        compare(engine.toggles, 2);
    }

    function test_left_and_right_seek_and_bring_the_position() {
        const screen = open();
        pressKey(Qt.Key_Right);
        compare(engine.seeks, [836]);
        verify(screen.consoleBar.visible);
        verify(screen.seekBar.activeFocus);
        compare(screen.seekBar.positionText, "13:56");
        pressKey(Qt.Key_Left);
        compare(engine.seeks, [836, 826]);
        pressKey(Qt.Key_Return);
        verify(engine.paused);
        verify(screen.seekBar.activeFocus);
    }

    function test_up_and_down_only_bring_the_controls_data() {
        return [{ tag: "up", key: Qt.Key_Up }, { tag: "down", key: Qt.Key_Down }];
    }

    function test_up_and_down_only_bring_the_controls(data) {
        const screen = open();
        pressKey(data.key);
        verify(screen.consoleBar.visible);
        verify(screen.pauseButton.activeFocus);
        compare(engine.toggles, 0);
        compare(engine.seeks, []);
    }

    function test_subtitles_stand_above_the_controls_while_these_show() {
        const screen = open({ hideAfterMs: 60 });
        compare(engine.raised, 0);
        pressKey(Qt.Key_Down);
        verify(engine.raised > 0.1 && engine.raised < 0.5);
        tryVerify(() => Math.abs(screen.consoleBar.mapToItem(screen, 0, 0).y - screen.height * (1 - engine.raised)) < 1);
        tryVerify(() => !screen.controlsShown);
        compare(engine.raised, 0);

        pressKey(Qt.Key_Return);
        verify(engine.raised > 0);
        screen.visible = false;
        compare(engine.raised, 0);
    }

    function test_the_controls_go_by_themselves_only_while_the_film_plays() {
        const screen = open({ hideAfterMs: 60 });
        pressKey(Qt.Key_Down);
        verify(screen.controlsShown);
        tryVerify(() => !screen.controlsShown);
        tryVerify(() => !screen.consoleBar.visible);
        verify(screen.activeFocus);

        pressKey(Qt.Key_Return);
        verify(engine.paused);
        wait(150);
        verify(screen.controlsShown);
        pressKey(Qt.Key_Return);
        tryVerify(() => !screen.controlsShown);

        pressKey(Qt.Key_Down);
        engine.waiting = { cause: "stall" };
        wait(150);
        verify(screen.controlsShown);
        engine.waiting = ({});
        tryVerify(() => !screen.controlsShown);

        pressKey(Qt.Key_Down);
        screen.tracksButton.activated();
        wait(150);
        compare(screen.choices, "tracks");
    }

    function test_whoever_pauses_the_film_brings_the_controls() {
        const screen = open();
        engine.paused = true;
        verify(screen.controlsShown);
        verify(screen.pauseButton.activeFocus);
        pressKey(Qt.Key_Escape);
        verify(!screen.controlsShown);
        engine.paused = false;
        verify(!screen.controlsShown);
    }

    function test_back_takes_the_controls_away_before_it_leaves() {
        const screen = open();
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Escape);
        verify(!screen.controlsShown);
        compare(screen.leaves, 0);
        pressKey(Qt.Key_Escape);
        compare(screen.leaves, 1);
    }

    function test_the_arrows_go_to_what_lies_there() {
        const screen = open();
        pressKey(Qt.Key_Down);
        verify(screen.pauseButton.activeFocus);
        pressKey(Qt.Key_Left);
        verify(screen.pauseButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.previousButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.nextButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.volumeButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.tracksButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.qualityButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.qualityButton.activeFocus);
        pressKey(Qt.Key_Up);
        verify(screen.seekBar.activeFocus);
        pressKey(Qt.Key_Up);
        verify(screen.seekBar.activeFocus);
        pressKey(Qt.Key_Down);
        verify(screen.qualityButton.activeFocus);

        session.skipIntroVisible = true;
        verify(screen.qualityButton.activeFocus);
        pressKey(Qt.Key_Up);
        pressKey(Qt.Key_Up);
        verify(screen.skipIntroButton.activeFocus);
        pressKey(Qt.Key_Down);
        verify(screen.seekBar.activeFocus);
    }

    function test_a_held_arrow_moves_the_place_and_seeks_once() {
        const screen = open();
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Up);
        hold(Qt.Key_Right);
        compare(engine.seeks, [866]);
        engine.position = 5;
        pressKey(Qt.Key_Left);
        compare(engine.seeks, [866, 0]);
    }

    function test_the_pointer_seeks_where_it_presses() {
        const screen = open();
        pressKey(Qt.Key_Down);
        const slide = screen.seekBar.slide;
        tryVerify(() => screen.consoleBar.presence === 1);
        mouseClick(slide, slide.width / 2, slide.height / 2);
        compare(engine.seeks.length, 1);
        fuzzyCompare(engine.seeks[0], 1530, 5);
    }

    function test_the_episodes_beside_this_one() {
        const screen = open();
        pressKey(Qt.Key_Down);
        screen.nextButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        compare(screen.episodes, [1]);
        // The next title is read: whoever goes through the episodes stays at the button.
        screen.facts = { name: "", line: "", hasPrevious: false, hasNext: false, reading: true };
        wait(0);
        verify(screen.nextButton.activeFocus);
        screen.facts = { name: "Slack Water", line: "Harbour Watch · Season 1 · Episode 4", hasPrevious: true, hasNext: false, reading: false };
        verify(!screen.nextButton.visible);
        tryVerify(() => screen.pauseButton.activeFocus);
        pressKey(Qt.Key_MediaPrevious);
        compare(screen.episodes, [1, -1]);

        screen.facts = { name: "The Long Tide", line: "2019 · 1h 35m", hasPrevious: false, hasNext: false, reading: false };
        pressKey(Qt.Key_Right);
        verify(screen.volumeButton.activeFocus);
    }

    function test_sound_and_subtitles_are_one_list() {
        const screen = open();
        pressKey(Qt.Key_Down);
        screen.tracksButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        const panel = screen.choicesPanel;
        verify(panel.visible);
        verify(!screen.consoleBar.enabled);
        compare(panel.heading, "Sound and subtitles");
        verify(panel.rowAt(0).activeFocus);
        verify(panel.rowAt(0).isChosen);

        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Return);
        compare(session.selectedAudioKey, "a-en");
        verify(panel.visible);
        verify(panel.rowAt(1).activeFocus);
        verify(panel.rowAt(1).isChosen);
        verify(!panel.rowAt(0).isChosen);

        pressKey(Qt.Key_Down);
        verify(panel.rowAt(2).isChosen);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        verify(panel.rowAt(4).activeFocus);
        pressKey(Qt.Key_Return);
        compare(session.selectedSubtitleKey, "s-da");

        pressKey(Qt.Key_Escape);
        verify(!panel.visible);
        verify(screen.tracksButton.activeFocus);
        compare(screen.leaves, 0);
    }

    function test_the_qualities_say_how_the_film_comes() {
        const screen = open();
        session.qualityMessage = "Source needs more than this connection has.";
        pressKey(Qt.Key_Down);
        screen.qualityButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        const panel = screen.choicesPanel;
        compare(panel.heading, "Quality");
        verify(panel.rowAt(0).isChosen);
        compare(panel.rowAt(0).note, "Direct play · Source needs more than this connection has.");
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Return);
        compare(session.selectedQualityKey, "source");

        session.qualityOptions = [{ key: "auto", label: "Auto" }];
        pressKey(Qt.Key_Escape);
        verify(!screen.qualityButton.visible);
        verify(screen.pauseButton.activeFocus);
    }

    function test_skip_intro_has_the_focus_without_the_controls() {
        const screen = open();
        session.skipIntroVisible = true;
        verify(screen.skipIntroButton.visible);
        verify(screen.skipIntroButton.activeFocus);
        verify(!screen.controlsShown);
        pressKey(Qt.Key_Return);
        compare(session.skips, 1);
        compare(engine.toggles, 0);
        verify(!screen.skipIntroButton.visible);
        // OK pauses again once there is nothing to skip.
        pressKey(Qt.Key_Return);
        compare(engine.toggles, 1);
    }

    function test_the_countdown_takes_the_focus_also_from_the_controls() {
        const screen = open();
        pressKey(Qt.Key_Down);
        screen.tracksButton.activated();
        session.countdownVisible = true;
        compare(screen.choices, "");
        verify(screen.countdownCard.visible);
        verify(screen.countdownCancelButton.activeFocus);
        compare(screen.countdownTitleText.text, "Up next: Slack Water");
        compare(screen.countdownSecondsText.text, "Starts in 8 s");
        pressKey(Qt.Key_Return);
        verify(!session.countdownVisible);
        tryVerify(() => screen.pauseButton.activeFocus);
    }

    function test_the_volume_shows_for_a_moment_when_it_changes() {
        const screen = open();
        verify(!screen.volumeCard.visible);
        pressKey(Qt.Key_VolumeUp);
        fuzzyCompare(engine.volume, 0.55, 0.0001);
        verify(screen.volumeCard.visible);
        compare(screen.volumeText.text, "55%");
        verify(!screen.controlsShown);
        pressKey(Qt.Key_Down, Qt.ControlModifier);
        fuzzyCompare(engine.volume, 0.5, 0.0001);
        tryVerify(() => !screen.volumeCard.visible);
        engine.volume = 0.99;
        pressKey(Qt.Key_VolumeUp);
        compare(engine.volume, 1);
    }

    function test_the_arrows_change_the_volume_from_its_button() {
        const screen = open();
        pressKey(Qt.Key_Down);
        screen.volumeButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        verify(screen.volumeCard.activeFocus);
        pressKey(Qt.Key_Left);
        fuzzyCompare(engine.volume, 0.45, 0.0001);
        hold(Qt.Key_Right);
        fuzzyCompare(engine.volume, 0.65, 0.0001);
        pressKey(Qt.Key_Escape);
        verify(screen.volumeButton.activeFocus);
        verify(screen.controlsShown);
        compare(screen.leaves, 0);
    }

    function test_a_notice_stands_over_the_film_and_the_warning_below_the_title() {
        const screen = open({ creditWarning: "Grethe does not see this film, so her progress is not saved." });
        session.notice = "The subtitles cannot be shown.";
        verify(screen.noticeCard.visible);
        compare(screen.noticeText.text, "The subtitles cannot be shown.");
        verify(!screen.controlsShown);
        pressKey(Qt.Key_Down);
        compare(screen.creditWarningLabel.text, "Grethe does not see this film, so her progress is not saved.");
        verify(screen.creditWarningLabel.visible);
    }

    function test_no_technical_details_lie_over_the_film() {
        const screen = open();
        pressKey(Qt.Key_Down);
        const texts = [];
        const read = item => {
            if (item.visible && typeof item.text === "string") texts.push(item.text);
            for (const child of item.children) read(child);
        };
        read(screen);
        verify(texts.length > 0);
        verify(!texts.some(text => text.includes("decoder") || text.includes("dropped")));
    }

    function test_a_film_that_fails_offers_another_try() {
        const screen = open({ errorMessage: "" });
        pressKey(Qt.Key_Down);
        screen.errorMessage = "The server cannot be reached.";
        verify(screen.failure.visible);
        verify(!screen.controlsShown);
        verify(screen.failure.actionButton.activeFocus);
        compare(screen.failure.messageText.text, "The server cannot be reached.");
        let retries = 0;
        screen.retryRequested.connect(() => ++retries);
        pressKey(Qt.Key_Return);
        compare(retries, 1);
        pressKey(Qt.Key_Right);
        verify(screen.failure.backButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(screen.leaves, 1);
        pressKey(Qt.Key_Escape);
        compare(screen.leaves, 2);
        screen.errorMessage = "";
        tryVerify(() => !screen.failure.activeFocus);
        pressKey(Qt.Key_Return);
        compare(engine.toggles, 1);

        // A message of the server can be of any length.
        screen.errorMessage = "The encoder failed. ".repeat(400);
        const button = screen.failure.actionButton;
        tryVerify(() => button.mapToItem(screen, 0, button.height).y > 700);
        verify(button.mapToItem(screen, 0, button.height).y < screen.height);
    }

    function test_the_keys_of_mpvs_window_do_the_same() {
        const screen = open();
        engine.sendKey("right");
        compare(engine.seeks, [836]);
        verify(screen.seekBar.activeFocus);
        engine.sendKey("right");
        engine.sendKey("right");
        compare(engine.seeks, [836]);
        tryVerify(() => engine.seeks.length === 2);
        compare(engine.seeks[1], 856);
        engine.sendKey("down");
        verify(screen.pauseButton.activeFocus);
        engine.sendKey("enter");
        verify(engine.paused);
        engine.sendKey("space");
        verify(!engine.paused);
        screen.tracksButton.forceActiveFocus();
        engine.sendKey("enter");
        verify(screen.choicesPanel.visible);
        engine.sendKey("down");
        engine.sendKey("enter");
        compare(session.selectedAudioKey, "a-en");
        engine.sendKey("escape");
        verify(screen.tracksButton.activeFocus);
        engine.sendKey("escape");
        verify(!screen.controlsShown);
        engine.sendKey("pointer");
        verify(screen.controlsShown);
        verify(screen.pointerBackButton.visible);
        engine.sendKey("escape");
        engine.sendKey("escape");
        compare(screen.leaves, 1);
    }

    function test_the_pointer_brings_the_controls_and_a_way_out() {
        const screen = open();
        mouseMove(screen, 400, 500);
        verify(!screen.controlsShown);
        mouseMove(screen, 420, 520);
        verify(screen.controlsShown);
        verify(screen.pointerBackButton.visible);
        pressKey(Qt.Key_Up);
        pressKey(Qt.Key_Up);
        verify(!screen.pointerBackButton.activeFocus);
        mouseClick(screen.pointerBackButton);
        compare(screen.leaves, 1);
        mouseClick(screen, 900, 500);
        compare(engine.toggles, 1);
        mouseWheel(screen, 900, 500, 0, 40);
        compare(engine.volume, 0.5);
        mouseWheel(screen, 900, 500, 0, 80);
        fuzzyCompare(engine.volume, 0.55, 0.0001);
    }

    function test_a_held_ok_presses_once() {
        const screen = open();
        hold(Qt.Key_Return);
        compare(engine.toggles, 1);
        verify(screen.controlsShown);
        hold(Qt.Key_MediaTogglePlayPause);
        compare(engine.toggles, 2);
        compare(screen.leaves, 0);
    }

    function test_media_keys_say_what_they_want() {
        open();
        pressKey(Qt.Key_MediaPlay);
        compare(engine.toggles, 0);
        pressKey(Qt.Key_MediaPause);
        verify(engine.paused);
        pressKey(Qt.Key_MediaPause);
        compare(engine.toggles, 1);
        pressKey(Qt.Key_MediaPlay);
        verify(!engine.paused);
    }

    function test_the_picture_has_the_pixels_of_the_screen() {
        const screen = open();
        TvCanvas.factor = 2;
        const surface = screen.videoSurface;
        compare([surface.width, surface.height], [3840, 2160]);
        const corner = surface.mapToItem(screen, surface.width, surface.height);
        compare([corner.x, corner.y], [1920, 1080]);
        TvCanvas.factor = 1;
    }

    Component {
        id: pageComponent
        Item {
            readonly property alias tile: tile
            visible: false
            Item { id: tile }
        }
    }

    function test_the_page_below_does_not_get_the_focus_but_a_question_does() {
        const screen = open();
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem);
        pressKey(Qt.Key_Down);
        screen.nextButton.forceActiveFocus();
        // As when its rows are read anew.
        page.tile.forceActiveFocus();
        tryVerify(() => screen.nextButton.activeFocus);
        page.visible = true;
        page.tile.forceActiveFocus();
        wait(20);
        engine.paused = true;
        session.countdownVisible = true;
        wait(20);
        verify(page.tile.activeFocus);
        verify(screen.controlsShown);
    }

    function test_a_film_opens_anew_without_what_was_open_before() {
        const screen = open();
        pressKey(Qt.Key_Down);
        screen.tracksButton.activated();
        screen.visible = false;
        screen.visible = true;
        compare(screen.choices, "");
        verify(!screen.controlsShown);
        tryVerify(() => screen.activeFocus);
        screen.visible = false;
        engine.paused = true;
        screen.visible = true;
        tryVerify(() => screen.pauseButton.activeFocus);
    }
}
