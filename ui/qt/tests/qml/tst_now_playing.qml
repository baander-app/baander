import QtQuick
import QtTest
import Baander.Theme
import Baander.Components
import Baander.Screens
import "fake_now_playing.js" as FakeNowPlaying

/** The page of the song that plays, over stand-ins of the players and the lyrics. */
TestCase {
    id: testCase
    name: "NowPlaying"
    when: windowShown
    width: 1920
    height: 1080

    property var queue: null
    property var engine: null
    property var controls: null
    property var lyrics: null

    function tracks(count, name) {
        return Array.from({ length: count }, (_, i) => ({
            kind: "song", publicId: (name || "song") + "-" + i, title: "Track " + i, artistName: "Lily Broberg", albumName: "Glass Harbour",
            length: 243, lengthText: "4:03", artworkUrl: "image://sized/cover-" + i
        }));
    }

    Component {
        id: queueComponent
        QtObject {
            property var queue: []
            property int currentIndex: 0
            property bool playing: false
            property string sourceTitle: ""
            readonly property var currentTrack: queue[currentIndex] || ({})
            readonly property bool hasQueue: queue.length > 0
        }
    }

    Component {
        id: engineComponent
        QtObject {
            property var queue: null
            readonly property var currentTrack: queue.currentTrack
            readonly property int currentIndex: queue.currentIndex
            property bool paused: false
            property real position: 62
            property real duration: 243
            property real volume: 0.5
            property bool muted: false
            property var played: []
            function playAt(index) { played.push(index); queue.currentIndex = index; }
            function setVolume(value) { volume = value; }
            function toggleMute() { muted = !muted; }
        }
    }

    /** The commands of the AppController. */
    Component {
        id: stackComponent
        NavigationStack { width: 1412; height: 972 }
    }

    Component {
        id: belowComponent
        FocusScope {}
    }

    Component {
        id: overComponent
        NowPlayingPage {}
    }

    Component {
        id: controlsComponent
        QtObject {
            property var engine: null
            property var calls: []
            readonly property real playingPosition: engine.position
            function togglePlaying() { calls.push("toggle"); engine.paused = !engine.paused; }
            function playNext() { calls.push("next"); engine.queue.currentIndex += 1; }
            function playPrevious() { calls.push("previous"); engine.queue.currentIndex -= 1; }
            function seekPlaying(seconds) { calls.push("seek " + seconds); engine.position = seconds; }
        }
    }

    Component {
        id: lyricsComponent
        QtObject {
            property string songId: ""
            property string state: "idle"
            property string plainLyrics: ""
            property var lines: []
            property var loaded: []
            function load(id) { loaded.push(id); songId = id; }
            function lineIndexForPosition(seconds) { return lines.filter(line => line.timestamp <= seconds).length - 1; }
            function answer(state, plain, lines) {
                this.lines = lines || [];
                this.plainLyrics = plain || "";
                this.state = state;
            }
        }
    }

    Component {
        id: screenComponent
        NowPlayingScreen {
            id: screen
            property var more: ({})
            width: 1412
            height: 972
            controller: testCase.controls
            engine: testCase.engine
            playbackQueue: testCase.queue
            lyricsModel: testCase.lyrics
            nowPlaying: Object.assign(FakeNowPlaying.of({ playbackQueue: testCase.queue, musicEngine: testCase.engine }),
                                      { canSkip: true, canSeek: true }, screen.more)
        }
    }

    function init() {
        testCase.queue = createTemporaryObject(queueComponent, testCase, { queue: tracks(12) });
        testCase.engine = createTemporaryObject(engineComponent, testCase, { queue: testCase.queue });
        testCase.controls = createTemporaryObject(controlsComponent, testCase, { engine: testCase.engine });
        testCase.lyrics = createTemporaryObject(lyricsComponent, testCase);
    }

    function open(more) {
        const screen = createTemporaryObject(screenComponent, testCase.Window.window.contentItem, { more: more || {} });
        screen.focusInitial();
        waitForRendering(screen);
        return screen;
    }

    function press(key, times) {
        for (let i = 0; i < (times || 1); ++i) keyClick(key);
        wait(0);
    }

    function rings(item) {
        const own = item.focusRing !== undefined && item.focusRing && item.focusRing.visible ? 1 : 0;
        return Array.from(item.children || []).reduce((sum, child) => sum + rings(child), own);
    }

    readonly property var timed: Array.from({ length: 30 }, (_, i) => ({ timestamp: i * 10, content: "Line " + i }))

    function test_it_opens_with_the_names_and_the_focus_on_pause() {
        const screen = open();
        compare(screen.titleText.text, "Track 0");
        compare(screen.artistText.text, "Lily Broberg");
        compare(screen.albumText.text, "Glass Harbour");
        compare(screen.artwork.source, "image://sized/cover-0");
        compare(screen.artwork.width, 603);
        compare(screen.placeBar.positionText + " " + screen.placeBar.durationText, "1:02 4:03");
        compare(screen.toggleButton.text, "Pause");
        verify(screen.toggleButton.activeFocus);
        compare(rings(screen), 1);
        for (const button of [screen.previousButton, screen.nextButton, screen.queueButton, screen.volumeButton]) {
            verify(button.iconOnly && button.Accessible.name.length > 0, button);
        }
        verify(findChild(screen, "outputModeIndicator") === null, "technical details stand in the settings");
    }

    function test_the_arrows_lead_from_the_place_over_the_controls_to_the_queue() {
        testCase.lyrics.answer("empty");
        const screen = open();
        press(Qt.Key_Left);
        verify(screen.previousButton.activeFocus);
        press(Qt.Key_Right, 2);
        verify(screen.nextButton.activeFocus);
        press(Qt.Key_Up);
        verify(screen.placeBar.activeFocus);
        press(Qt.Key_Down);
        verify(screen.nextButton.activeFocus, "back to the control that had it");
        press(Qt.Key_Right, 3);
        verify(screen.volumeButton.activeFocus);
        press(Qt.Key_Down);
        verify(screen.queueList.rowAt(0).activeFocus);
        press(Qt.Key_Down);
        verify(screen.queueList.rowAt(1).activeFocus);
        press(Qt.Key_Up, 2);
        verify(screen.volumeButton.activeFocus);
        compare(rings(screen), 1);
    }

    function test_the_controls_reach_the_player() {
        const screen = open();
        press(Qt.Key_Return);
        compare(testCase.controls.calls, ["toggle"]);
        compare(screen.toggleButton.text, "Play");
        press(Qt.Key_Right);
        press(Qt.Key_Return);
        compare(screen.titleText.text, "Track 1");
        verify(screen.nextButton.activeFocus);
        press(Qt.Key_Left, 2);
        press(Qt.Key_Return);
        compare(screen.titleText.text, "Track 0");
        press(Qt.Key_Up);
        press(Qt.Key_Right);
        compare(testCase.controls.calls.slice(1), ["next", "previous", "seek 72"]);
        press(Qt.Key_Return);
        compare(testCase.controls.calls.length, 5);
        compare(testCase.controls.calls[4], "toggle");
    }

    function test_space_pauses_wherever_the_focus_is() {
        testCase.lyrics.answer("empty");
        const screen = open();
        press(Qt.Key_Space);
        press(Qt.Key_Down);
        verify(screen.queueList.hasFocus);
        press(Qt.Key_Space);
        compare(testCase.controls.calls, ["toggle", "toggle"]);
        compare(testCase.engine.played.length, 0);
    }

    function test_without_lyrics_the_queue_has_their_room() {
        const screen = open();
        compare(testCase.lyrics.loaded, ["song-0"]);
        verify(!screen.showsQueue && !screen.showsLyrics, "nothing stands there before the answer");
        testCase.lyrics.answer("empty");
        tryCompare(screen, "showsQueue", true);
        verify(screen.queueButton.checked);
        const row = screen.queueList.rowAt(0);
        compare([row.title, row.subtitle, row.time], ["Track 0", "Lily Broberg", "4:03"]);
        verify(row.playing);
        verify(!screen.queueList.rowAt(1).playing);

        press(Qt.Key_Right, 2);
        press(Qt.Key_Return);
        verify(screen.queueList.rowAt(0).activeFocus, "the button leads there, because there is nothing to change to");
        press(Qt.Key_Down, 2);
        press(Qt.Key_Return);
        compare(testCase.engine.played, [2]);
        compare(screen.titleText.text, "Track 2");
        verify(screen.queueList.rowAt(2).activeFocus);
        verify(screen.queueList.rowAt(2).playing);
    }

    function test_the_button_changes_between_the_lyrics_and_the_queue() {
        testCase.lyrics.answer("ready", "", timed);
        const screen = open();
        tryCompare(screen, "showsLyrics", true);
        verify(!screen.showsQueue && !screen.queueButton.checked);
        press(Qt.Key_Down);
        verify(screen.toggleButton.activeFocus, "lines that follow the song need no focus");
        press(Qt.Key_Right, 2);
        press(Qt.Key_Return);
        verify(screen.showsQueue && screen.queueButton.checked && !screen.showsLyrics);
        verify(screen.queueButton.activeFocus);
        press(Qt.Key_Return);
        verify(screen.showsLyrics);
    }

    function test_the_line_that_is_sung_is_followed() {
        testCase.lyrics.answer("ready", "", timed);
        const screen = open();
        tryCompare(screen, "showsLyrics", true);
        compare(screen.currentLine, 6);
        const colors = [5, 6].map(i => String(screen.lyricRepeater.itemAt(i).color));
        compare(colors, [String(Theme.color.mutedForeground), String(Theme.color.foreground)]);
        testCase.engine.position = 205;
        const line = screen.lyricRepeater.itemAt(20);
        verify(line.current);
        const inView = () => {
            const y = line.mapToItem(screen.timedLyrics, 0, 0).y;
            return y >= 0 && y + line.height <= screen.timedLyrics.height;
        };
        tryVerify(inView);
        testCase.engine.position = 0;
        tryCompare(screen.timedLyrics, "contentY", 0);
    }

    function test_no_edge_cuts_a_line_of_the_lyrics() {
        testCase.lyrics.answer("ready", "", timed);
        const screen = open();
        tryCompare(screen, "showsLyrics", true);
        const view = screen.timedLyrics;
        let cut = 0;
        for (const position of [0, 62, 114, 205, 243]) {
            testCase.engine.position = position;
            tryVerify(() => Math.abs(view.contentY - view.place) < 0.5);
            for (let i = 0; i < screen.lyricRepeater.count; ++i) {
                const line = screen.lyricRepeater.itemAt(i);
                const top = line.y + line.topPadding - view.contentY;
                const bottom = line.y + line.height - line.bottomPadding - view.contentY;
                if (bottom <= 0 || top >= view.height) continue;
                const isWhole = top >= -0.5 && bottom <= view.height + 0.5;
                tryCompare(line, "opacity", isWhole ? 1 : 0, 1000, line.text + " at " + position);
                if (!isWhole) cut += 1;
            }
            compare(screen.lyricRepeater.itemAt(screen.currentLine).opacity, 1);
        }
        verify(cut > 0, "an edge meets a line somewhere");

        testCase.lyrics.answer("ready", Array.from({ length: 60 }, (_, i) => "Line " + i).join("\n"));
        tryVerify(() => screen.plainView.scrolls);
        press(Qt.Key_Down);
        const lines = length => length / screen.plainView.lineStep;
        const isWhole = length => Math.abs(lines(length) - Math.round(lines(length))) < 0.01;
        verify(isWhole(screen.plainView.flickable.height));
        for (let i = 0; i < 20; ++i) {
            verify(isWhole(screen.plainView.place), "after " + i + " steps");
            press(Qt.Key_Down);
        }
    }

    function test_the_page_stays_as_it_is_while_the_next_lyrics_load() {
        testCase.lyrics.answer("empty");
        const screen = open();
        tryCompare(screen, "showsQueue", true);
        testCase.lyrics.answer("loading");
        testCase.queue.currentIndex = 1;
        wait(20);
        verify(screen.showsQueue);
        testCase.lyrics.answer("ready", "", timed);
        tryCompare(screen, "showsLyrics", true);
        testCase.lyrics.answer("loading");
        wait(20);
        verify(!screen.showsQueue, "the queue does not come and go between two songs with lyrics");
    }

    function test_the_focus_leaves_a_queue_that_goes() {
        testCase.lyrics.answer("empty");
        const screen = open();
        tryCompare(screen, "showsQueue", true);
        press(Qt.Key_Down);
        verify(screen.queueList.hasFocus);
        testCase.lyrics.answer("ready", "", timed);
        tryVerify(() => screen.toggleButton.activeFocus);
        compare(rings(screen), 1);
    }

    function test_long_lyrics_without_times_scroll_with_the_arrows() {
        testCase.lyrics.answer("ready", Array.from({ length: 60 }, (_, i) => "Line " + i).join("\n"));
        const screen = open();
        tryCompare(screen, "showsLyrics", true);
        verify(screen.plainView.visible);
        press(Qt.Key_Down);
        verify(screen.plainView.activeFocus);
        press(Qt.Key_Down, 40);
        const seen = screen.plainView.flickable;
        tryVerify(() => Math.abs(seen.contentY - (screen.plainView.text.height - seen.height)) < 1);
        press(Qt.Key_Up);
        verify(screen.plainView.activeFocus);
        for (let i = 0; i < 40 && screen.plainView.activeFocus; ++i) press(Qt.Key_Up);
        verify(screen.toggleButton.activeFocus);
        compare(screen.plainView.place, 0);

        testCase.lyrics.answer("ready", "Only a line");
        press(Qt.Key_Down);
        verify(screen.toggleButton.activeFocus, "short ones need no focus");
    }

    function test_another_queue_keeps_the_place_and_the_focus() {
        testCase.lyrics.answer("empty");
        testCase.queue.queue = tracks(60);
        const screen = open();
        tryCompare(screen, "showsQueue", true);
        press(Qt.Key_Down, 31);
        const list = screen.queueList;
        verify(list.rowAt(30).activeFocus);
        const place = list.flickable.contentY;
        verify(place > 0);

        // As after a song was added on another device.
        testCase.queue.queue = tracks(61);
        waitForRendering(screen);
        verify(list.rowAt(30).activeFocus);
        compare(list.flickable.contentY, place);

        // And one above what is seen.
        testCase.queue.queue = tracks(1, "first").concat(tracks(61));
        tryVerify(() => list.rowAt(31) !== null && list.rowAt(31).activeFocus, 1000, "the same song has it");
        press(Qt.Key_Down, 6);
        const inView = row => row.y >= list.flickable.contentY && row.y + row.height <= list.flickable.contentY + list.flickable.height;
        verify(list.rowAt(37).activeFocus && inView(list.rowAt(37)));
        press(Qt.Key_Up, 37);
        verify(list.rowAt(0).activeFocus && inView(list.rowAt(0)));
        press(Qt.Key_Down, 40);

        testCase.queue.queue = tracks(4, "few");
        tryVerify(() => list.rowAt(3) !== null && list.rowAt(3).activeFocus);
        testCase.queue.queue = [];
        tryVerify(() => rings(screen) <= 1 && !list.hasFocus, 1000, "the focus does not stay in an empty list");
    }

    function test_the_queue_begins_with_the_song_that_plays() {
        testCase.lyrics.answer("empty");
        testCase.queue.queue = tracks(60);
        testCase.queue.currentIndex = 20;
        const screen = open();
        tryCompare(screen, "showsQueue", true);
        const top = () => screen.queueList.rowAt(testCase.queue.currentIndex).mapToItem(screen.queueList, 0, 0).y;
        tryVerify(() => Math.abs(top() - screen.queueList.ringSpace) < 1);
        testCase.queue.currentIndex = 21;
        tryVerify(() => Math.abs(top() - screen.queueList.ringSpace) < 1);
        press(Qt.Key_Down);
        verify(screen.queueList.rowAt(21).activeFocus);
    }

    function test_the_volume_shows_when_it_changes() {
        const screen = open();
        verify(!screen.volumeLabel.visible);
        press(Qt.Key_VolumeDown);
        fuzzyCompare(testCase.engine.volume, 0.45, 0.0001);
        verify(screen.volumeLabel.visible);
        compare(screen.volumeLabel.text, "Volume 45%");
        press(Qt.Key_Plus);
        fuzzyCompare(testCase.engine.volume, 0.5, 0.0001);
        mouseWheel(screen.volumeButton, 10, 10, 0, 120);
        tryVerify(() => Math.abs(testCase.engine.volume - 0.55) < 0.001);
        tryCompare(screen.volumeLabel, "visible", false, 3000);

        mouseClick(screen.volumeButton);
        verify(testCase.engine.muted && screen.volumeButton.checked);
        compare(screen.volumeLabel.text, "Sound off");
        press(Qt.Key_VolumeUp);
        verify(!testCase.engine.muted, "louder also ends the silence");
    }

    function test_what_keeps_it_from_playing_stands_in_place_of_the_artist() {
        const screen = open({ waiting: true });
        compare(screen.artistText.text, "Lily Broberg");
        tryCompare(screen.artistText, "text", "Loading…", 3000);
        screen.more = { reconnecting: true };
        compare(screen.artistText.text, "Waiting for the network…");
        screen.more = { message: "This song could not be played." };
        compare(screen.artistText.text, "This song could not be played.");
        screen.more = {};
        compare(screen.artistText.text, "Lily Broberg");
    }

    function test_without_anything_to_play_it_says_so() {
        testCase.queue.queue = [];
        const screen = open();
        verify(screen.silent);
        compare(rings(screen), 0);
        press(Qt.Key_Return);
        testCase.queue.queue = tracks(2);
        tryVerify(() => screen.toggleButton.activeFocus);
    }

    function test_it_fits_other_screens_data() {
        return [{ tag: "64:27", width: 2052 }, { tag: "16:10", width: 1220 }, { tag: "4:3", width: 932 }];
    }

    function test_it_fits_other_screens(data) {
        testCase.lyrics.answer("empty");
        testCase.queue.queue = tracks(12).map(track => Object.assign(track, { title: "A song whose title is much longer than the room that is left beside its cover" }));
        const screen = open();
        screen.width = data.width;
        waitForRendering(screen);
        for (const button of [screen.previousButton, screen.toggleButton, screen.nextButton, screen.queueButton, screen.volumeButton]) {
            const right = button.mapToItem(screen, button.width, 0).x;
            verify(right <= data.width, button.objectName + " ends at " + right);
        }
        verify(screen.queueList.height >= 2 * screen.queueList.step, "there is room for the queue");
    }

    function test_the_page_opens_again_with_everything_in_place() {
        const stack = createTemporaryObject(stackComponent, testCase.Window.window.contentItem);
        const page = {
            controller: testCase.controls, playbackQueue: testCase.queue, engine: testCase.engine, lyricsModel: testCase.lyrics,
            nowPlaying: FakeNowPlaying.of({ playbackQueue: testCase.queue, musicEngine: testCase.engine })
        };
        const before = stack.push(belowComponent);
        stack.push(overComponent, page);
        compare(stack.currentScreen.objectName, "nowPlayingScreen");
        press(Qt.Key_Escape);
        compare(stack.currentScreen, before);
        compare(testCase.controls.calls.length, 0, "the music goes on");
        stack.push(overComponent, page);
        compare(stack.currentScreen.screen.titleText.text, "Track 0");
        compare(testCase.lyrics.loaded, ["song-0"], "the lyrics are there still");
    }
}
