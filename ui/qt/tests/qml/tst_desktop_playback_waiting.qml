import QtQuick
import QtTest
import Baander.Desktop.Screens

TestCase {
    name: "DesktopPlaybackWaiting"
    when: windowShown
    visible: true
    width: 640
    height: 360

    Component {
        id: waitingComponent
        DesktopPlaybackWaiting {
            anchors.fill: parent
            formatTime: function(seconds) { return seconds + "s"; }
        }
    }

    function screenFor(waiting, elapsedMs) {
        const screen = createTemporaryObject(waitingComponent, this);
        verify(!screen.visible);
        screen.waiting = Object.assign({ startedAt: Date.now() - elapsedMs }, waiting);
        return screen;
    }

    function test_the_line_names_what_the_wait_is_for_data() {
        return [
            { tag: "slot", waiting: { cause: "start", target: 90, stage: "awaiting_video_slot" }, line: "Waiting for a free video slot…" },
            { tag: "subtitles", waiting: { cause: "start", target: 0, stage: "preparing_subtitles" }, line: "Preparing subtitles…" },
            { tag: "starting", waiting: { cause: "start", target: 0, stage: "starting" }, line: "Starting the video…" },
            { tag: "producing", waiting: { cause: "start", target: 90, stage: "producing" }, line: "Preparing the video from 90s…" },
            { tag: "start", waiting: { cause: "start", target: 90, stage: "" }, line: "Starting the video at 90s…" },
            { tag: "skip", waiting: { cause: "skip", target: 90, stage: "" }, line: "Preparing the video from 90s…" },
            { tag: "quality", waiting: { cause: "change", change: "quality", stage: "" }, line: "Switching quality…" },
            { tag: "audio", waiting: { cause: "change", change: "audio", stage: "" }, line: "Switching the audio track…" },
            { tag: "timing", waiting: { cause: "change", change: "subtitles", stage: "" }, line: "Preparing subtitles…" },
            { tag: "stall", waiting: { cause: "stall", stage: "" }, line: "Waiting for the server…" }
        ];
    }

    function test_the_line_names_what_the_wait_is_for(data) {
        const quick = screenFor(data.waiting, 700);
        verify(quick.progressCard.visible);
        compare(quick.line, "");
        compare(screenFor(data.waiting, 3100).line, data.line);
        compare(screenFor(data.waiting, 30100).line, "This is taking longer than usual…");
    }

    function test_the_card_stands_between_the_controls() {
        const screen = screenFor({ cause: "stall" }, 700);
        const middle = () => screen.progressCard.y + screen.progressCard.height / 2;
        fuzzyCompare(middle(), screen.height / 2, 1);
        screen.topInset = 40;
        screen.bottomInset = 140;
        fuzzyCompare(middle(), screen.height / 2 - 50, 1);
    }

    function test_a_short_wait_shows_no_spinner() {
        const screen = screenFor({ cause: "skip", target: 90 }, 0);
        verify(screen.visible);
        verify(!screen.progressCard.visible);
        tryVerify(function() { return screen.progressCard.visible; }, 2000);
        screen.waiting = {};
        verify(!screen.visible);
        compare(screen.elapsedMs, 0);
    }
}
