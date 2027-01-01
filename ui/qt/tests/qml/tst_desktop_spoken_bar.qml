import QtQuick
import QtQuick.Window
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Shell
import Baander.Test

/** The player bar while a book is open. */
TestCase {
    id: testCase
    name: "DesktopSpokenBar"
    when: windowShown
    visible: true
    width: 1280
    height: 720

    readonly property var chapters: Array.from({ length: 24 }, (_, index) => ({
        name: index === 0 ? "The Storm" : "Chapter " + (index + 1), start: index * 1500, length: 1500
    }))

    Component {
        id: controllerComponent
        QtObject {
            property var playbackQueue: QtObject {
                property var queue: [{ publicId: "song-1", title: "Track One" }, { publicId: "song-2", title: "Track Two" }]
                property int currentIndex: 1
                readonly property var currentTrack: queue[currentIndex]
                property string sourceTitle: "Gold"
            }
            property var musicEngine: QtObject {
                property string state: "playing"
                property string errorMessage: ""
                property bool recovering: false
                property real position: 12
                property real volume: 0.5
                property bool muted: false
                function togglePause() { testCase.fail("The book has its own controls."); }
                function toggleMute() { muted = !muted; }
                function setVolume(level) { volume = level; }
            }
            property var party: QtObject {
                property string sessionId: ""
                signal message(string text, string kind)
                signal refused(string reason, string message)
            }
            property var nowPlaying: ({
                kind: "spoken", id: "book-1", title: "The Lighthouse Keeper", subtitle: "Ellen Winther", album: "", artworkUrl: "",
                chapter: "Chapter 13", chapterIndex: 12, chapterStart: 18000, chapterLength: 1500, duration: 36000,
                remote: false, playing: true, preparing: false, rate: 1.25, canSeek: true, canSkip: true
            })
            property real playingPosition: 18090
            property var calls: []
            function note(call) { calls = calls.concat([call]); }
            function togglePlaying() { note("toggle"); }
            function playNext() { note("next"); }
            function playPrevious() { note("previous"); }
            function seekPlaying(seconds) { note("seek " + Math.round(seconds)); }
        }
    }

    Component {
        id: barComponent
        DesktopNowPlayingBar {
            y: testCase.height - height
        }
    }

    Component { id: spyComponent; SignalSpy {} }
    Component { id: clientComponent; ScriptedClient {} }
    ScreenReader { id: screenReader }

    function stateOf(changes) {
        return Object.assign({
            open: true, chapters: testCase.chapters, rate: 1.25, slowest: 0.5, fastest: 3, skipBack: 15, skipForward: 30,
            sleep: null, sleepMinutes: [15, 30, 45, 60], canReturnToMusic: true
        }, changes);
    }

    function barOf(width, item, state) {
        const controller = createTemporaryObject(controllerComponent, testCase);
        controller.nowPlaying = Object.assign({}, controller.nowPlaying, item);
        const bar = createTemporaryObject(barComponent, testCase, { width: width, controller: controller, spoken: stateOf(state) });
        waitForRendering(bar);
        return bar;
    }

    function spyOn(target, signalName) { return createTemporaryObject(spyComponent, testCase, { target: target, signalName: signalName }); }

    function press(item) { mouseClick(item, item.width / 2, item.height / 2); }

    /** What the panel of this tool holds. */
    function openPanel(bar, tool) {
        press(findChild(bar, "spokenTool-" + tool));
        const panel = bar.spokenTools.panel;
        tryVerify(() => panel.opened && panel.tool === tool);
        waitForRendering(panel.contentItem);
        return panel.contentItem;
    }

    function test_the_transport_has_chapters_and_skips() {
        const bar = barOf(1280);
        verify(!bar.previousButton.visible);
        verify(!bar.playPauseButton.visible);
        verify(!bar.titleText.visible);
        verify(!bar.lyricsButton.visible);
        verify(!bar.inviteButton.offered);
        const transport = bar.spokenTransport;
        const names = [];
        for (const button of transport.children) if (button.text) names.push(button.text);
        compare(names, ["Previous chapter", "Back 15 seconds", "Pause", "Forward 30 seconds", "Next chapter"]);
        const back = spyOn(transport, "skipBackRequested");
        const forward = spyOn(transport, "skipForwardRequested");
        press(findChild(bar, "spokenPreviousChapter"));
        press(findChild(bar, "spokenPlayPause"));
        press(findChild(bar, "spokenNextChapter"));
        compare(bar.controller.calls, ["previous", "toggle", "next"]);
        press(findChild(bar, "spokenSkipBack"));
        press(findChild(bar, "spokenSkipForward"));
        compare(back.count, 1);
        compare(forward.count, 1);

        const last = barOf(1280, { chapterStart: 34500, chapterIndex: 23 });
        verify(!findChild(last, "spokenNextChapter").enabled);
    }

    function test_the_slider_spans_the_chapter() {
        const bar = barOf(1280);
        compare(findChild(bar, "spokenTitle").text, "The Lighthouse Keeper");
        compare(findChild(bar, "spokenSubtitle").text, "Chapter 13 · Ellen Winther");
        compare(findChild(bar, "spokenPosition").text, "1:30");
        compare(findChild(bar, "spokenLength").text, "25:00");
        compare(findChild(bar, "spokenTimeBeside").text, "5:01:30 / 10:00:00");
        verify(findChild(bar, "spokenTimeBeside").visible);
        verify(!findChild(bar, "spokenTimeAbove").visible);
        const slider = bar.spokenDisplay.slider;
        compare(slider.to, 1500);
        fuzzyCompare(slider.value, 90, 5);

        // The label shows where a drag would go, and the chapter that was taken stays under it.
        mousePress(slider, slider.width / 2, slider.height / 2);
        mouseMove(slider, slider.width / 2 + 2, slider.height / 2);
        bar.controller.nowPlaying = Object.assign({}, bar.controller.nowPlaying, { chapterStart: 19500, chapterIndex: 13, chapter: "Chapter 14" });
        compare(bar.spokenDisplay.chapterStart, 18000);
        verify(findChild(bar, "spokenPosition").text !== "1:30");
        mouseRelease(slider, slider.width / 2 + 2, slider.height / 2);
        const target = Number(bar.controller.calls[0].split(" ")[1]);
        fuzzyCompare(target, 18750, 60);
        compare(bar.spokenDisplay.chapterStart, 19500);
    }

    function test_without_chapters_the_slider_spans_the_whole_item() {
        const bar = barOf(1280, { chapter: "", chapterIndex: 0, chapterStart: 0, chapterLength: 36000 }, { chapters: [], canReturnToMusic: false });
        compare(findChild(bar, "spokenSubtitle").text, "Ellen Winther");
        compare(findChild(bar, "spokenPosition").text, "5:01:30");
        compare(findChild(bar, "spokenLength").text, "10:00:00");
        verify(!findChild(bar, "spokenTimeBeside").visible);
        verify(!findChild(bar, "spokenTimeAbove").visible);
        verify(!findChild(bar, "spokenTool-chapters").visible);
        verify(!findChild(bar, "spokenBackToMusic").visible);
        const panel = openPanel(bar, "sleep");
        verify(findChild(panel, "spokenSleep-60"));
        compare(findChild(panel, "spokenSleep--1"), null);
    }

    function test_a_wait_and_an_error_are_said_in_words() {
        const bar = barOf(1280, { preparing: true });
        compare(findChild(bar, "spokenPosition").text, "Preparing…");
        bar.controller.nowPlaying = Object.assign({}, bar.controller.nowPlaying, { preparing: false });
        bar.controller.musicEngine.recovering = true;
        compare(findChild(bar, "spokenPosition").text, "Reconnecting…");
        bar.controller.musicEngine.recovering = false;
        bar.controller.musicEngine.state = "error";
        bar.controller.musicEngine.errorMessage = "The file could not be played.";
        compare(findChild(bar, "spokenSubtitle").text, "The file could not be played.");
    }

    // ---- An episode whose file the server gets ----

    readonly property var awaited: ({ id: "pier", title: "The Old Pier", subtitle: "Harbour Talk", episode: true, chapter: "", chapterIndex: 0, chapterStart: 0,
        chapterLength: 0, duration: 0, preparing: true, canSeek: false, canSkip: false })

    function getting(over) {
        return { open: false, chapters: [], getting: Object.assign({
            item: "pier", title: "The Old Pier", show: "Harbour Talk", coverUrl: "", percent: null, failed: false,
            message: "Getting the episode…", text: "Getting the episode…"
        }, over || {}) };
    }

    function test_the_wait_for_a_file_is_shown_in_place_of_the_position() {
        const bar = barOf(1280, testCase.awaited, getting({ percent: 42, text: "Getting the episode… 42\u00a0%" }));
        const wait = findChild(bar, "spokenGetting");
        verify(wait.visible);
        compare(wait.text, "Getting the episode… 42\u00a0%");
        verify(!wait.truncated);
        compare([findChild(bar, "spokenTitle").text, findChild(bar, "spokenSubtitle").text], ["The Old Pier", "Harbour Talk"]);
        verify(!findChild(bar, "spokenPosition").visible);
        for (const name of ["spokenPreviousChapter", "spokenSkipBack", "spokenSkipForward", "spokenNextChapter"]) {
            verify(!findChild(bar, name).enabled, name);
        }
        compare(bar.spokenTools, null);
        verify(!findChild(bar, "spokenBackToMusic").visible);
        press(findChild(bar, "spokenPlayPause"));
        compare(bar.controller.calls, ["toggle"]);
    }

    function test_a_failed_file_says_why_and_offers_another_try_data() {
        return [{ tag: "on a wide bar", width: 1280, cut: false }, { tag: "on a narrow bar, as a label of its own", width: 1000, cut: true }];
    }

    function test_a_failed_file_says_why_and_offers_another_try(data) {
        const client = createTemporaryObject(clientComponent, testCase);
        const called = [];
        for (const name of ["podcasts.tryAgain", "spoken.stopGetting"]) client.provide(name, () => { called.push(name); return {}; });
        const sentence = "There is no room for this episode. An administrator can raise the limit for podcasts.";
        const bar = barOf(data.width, testCase.awaited, getting());
        bar.client = client;
        bar.spoken = stateOf(getting());
        screenReader.spoken();
        press(findChild(bar, "spokenStopGetting"));
        compare(called, ["spoken.stopGetting"]);
        bar.controller.musicEngine.state = "error";
        bar.controller.musicEngine.errorMessage = "What played before has failed.";
        // Nothing of each percent is read out.
        bar.spoken = stateOf(getting({ percent: 50, text: "Getting the episode… 50\u00a0%" }));
        compare(findChild(bar, "spokenSubtitle").text, "Harbour Talk");
        bar.spoken = stateOf(getting({ failed: true, message: sentence, text: sentence }));
        tryVerify(() => findChild(bar, "spokenTryAgain").visible);
        waitForRendering(bar);
        const line = findChild(bar, "spokenSubtitle");
        compare(line.text, sentence);
        compare(line.truncated, data.cut);
        mouseMove(line, line.width / 2, line.height / 2);
        tryCompare(findChild(line, "spokenSubtitleTooltip"), "shown", data.cut);
        compare(screenReader.spoken(), [sentence]);
        press(findChild(bar, "spokenTryAgain"));
        press(findChild(bar, "spokenDismiss"));
        compare(called, ["spoken.stopGetting", "podcasts.tryAgain", "spoken.stopGetting"]);
    }

    function test_the_chapters_open_at_the_present_one() {
        const bar = barOf(1280);
        const tools = bar.spokenTools;
        const chosen = spyOn(tools, "chapterChosen");
        const button = findChild(bar, "spokenTool-chapters");
        const list = findChild(openPanel(bar, "chapters"), "spokenChapters");
        tryVerify(() => findChild(list, "spokenChapter-12") && findChild(list, "spokenChapter-12").activeFocus);
        verify(findChild(list, "spokenChapter-12").selected);
        const place = findChild(list, "spokenChapter-12").mapToItem(list, 0, 0).y;
        verify(place > list.height / 4 && place < list.height * 3 / 4, place);
        compare(findChild(list, "spokenChapter-12").trailingText, "5:00:00");
        verify(tools.panel.y + tools.panel.height < 0);
        keyClick(Qt.Key_Down);
        tryVerify(() => findChild(list, "spokenChapter-13").activeFocus);
        keyClick(Qt.Key_Return);
        compare(chosen.signalArguments[0][0], 13);
        tryVerify(() => !tools.panel.opened);
        tryVerify(() => button.activeFocus);
    }

    function test_the_speed_moves_by_single_steps_and_to_the_usual_ones() {
        const bar = barOf(1280);
        const tools = bar.spokenTools;
        const button = findChild(bar, "spokenTool-speed");
        verify(button.checked);
        compare(button.tooltip, "Speed: 1.25×");
        const chosen = spyOn(tools, "rateChosen");
        const panel = openPanel(bar, "speed");
        compare(findChild(panel, "speedValue").text, "1.25×");
        verify(findChild(panel, "speed-1.25").checked);
        press(findChild(panel, "speedFaster"));
        press(findChild(panel, "speedSlower"));
        press(findChild(panel, "speed-1.75"));
        press(findChild(panel, "speed-1.25"));
        compare(chosen.signalArguments.map(rate => rate[0]), [1.3, 1.2, 1.75]);
        bar.spoken = stateOf({ rate: 3 });
        verify(!findChild(panel, "speedFaster").enabled);
        bar.spoken = stateOf({ rate: 1 });
        verify(!button.checked);

        // Another button shows its panel in place of this one.
        const sleep = openPanel(bar, "sleep");
        verify(findChild(sleep, "spokenSleep-0"));
        tryVerify(() => findChild(sleep, "spokenSleep-0").activeFocus);
    }

    function test_the_sleep_timer_says_what_is_left() {
        const bar = barOf(1280, {}, { sleep: { minutes: 30, minutesLeft: 12 } });
        const tools = bar.spokenTools;
        const button = findChild(bar, "spokenTool-sleep");
        verify(button.checked);
        compare(button.tooltip, "Sleep timer: 12 minutes left");
        const chosen = spyOn(tools, "sleepChosen");
        const panel = openPanel(bar, "sleep");
        tryVerify(() => findChild(panel, "spokenSleep-30").activeFocus);
        press(findChild(panel, "spokenSleep--1"));
        tryVerify(() => !tools.panel.opened);
        press(findChild(openPanel(bar, "sleep"), "spokenSleep-0"));
        compare(chosen.signalArguments.map(minutes => minutes[0]), [-1, 0]);
        bar.spoken = stateOf({ sleep: { minutes: null, minutesLeft: null } });
        compare(button.tooltip, "Sleep timer: end of chapter");
        bar.spoken = stateOf({ sleep: { minutes: 15, minutesLeft: 1 } });
        compare(button.tooltip, "Sleep timer: 1 minute left");
    }

    function test_a_narrow_bar_keeps_room_for_the_slider_data() {
        return [{ tag: "smallest", width: 800, collapsed: true }, { tag: "narrow", width: 900, collapsed: false },
                { tag: "just wide", width: 960, collapsed: true }, { tag: "wide", width: 1100, collapsed: false },
                { tag: "large text", width: 1200, collapsed: true, scale: 1.25 }];
    }

    function test_a_narrow_bar_keeps_room_for_the_slider(data) {
        DesktopTheme.textScale = data.scale || 1;
        const bar = barOf(data.width);
        const tools = bar.spokenTools;
        compare(tools.collapsed, data.collapsed);
        compare(findChild(bar, "spokenMore").visible, data.collapsed);
        verify(bar.spokenDisplay.slider.width >= 100, bar.spokenDisplay.slider.width);
        const right = bar.fullscreenButton.mapToItem(bar, bar.fullscreenButton.width, 0).x;
        verify(right <= data.width, right);
        const above = findChild(bar, "spokenTimeAbove");
        verify(above.visible !== findChild(bar, "spokenTimeBeside").visible);
        compare(above.text, "5:01:30");
        const length = findChild(bar, "spokenLength");
        verify(length.implicitWidth <= length.width);
    }

    function test_the_menu_of_a_narrow_bar_leads_to_the_same_panels() {
        const bar = barOf(800);
        const tools = bar.spokenTools;
        const music = spyOn(tools, "musicRequested");
        press(findChild(bar, "spokenMore"));
        tryVerify(() => tools.menu.opened);
        compare(tools.menu.model.map(entry => entry.label || "-"), ["Speed: 1.25×", "Chapters", "Sleep timer", "-", "Back to music"]);
        tools.menu.triggered("chapters");
        tools.menu.close();
        tryVerify(() => tools.panel.opened);
        verify(findChild(tools.panel.contentItem, "spokenChapters"));
        const left = tools.panel.contentItem.mapToItem(null, 0, 0).x;
        verify(left >= 8 && left + tools.panel.width <= testCase.Window.window.width, left);
        tools.panel.close();
        tools.menu.triggered("music");
        compare(music.count, 1);
    }

    function cleanup() { DesktopTheme.textScale = 1; }
}
