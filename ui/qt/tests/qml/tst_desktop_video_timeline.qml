import QtQuick
import QtTest
import Baander.Desktop.Screens

TestCase {
    id: testCase
    name: "DesktopVideoTimeline"
    when: windowShown
    visible: true
    width: 1000
    height: 400

    Component {
        id: timelineComponent
        DesktopVideoTimeline {
            x: 100
            y: 300
            width: 812
            duration: 800
            position: 100
            chapters: [
                { start: 0, end: 200, title: "Opening" },
                { start: 200, end: 900, title: "Contact" }
            ]
            formatTime: function(seconds) { return Math.floor(seconds) + "s"; }
        }
    }

    SignalSpy {
        id: seekSpy
        signalName: "seekRequested"
    }

    // Twelve frames in rows of five, one every 66 2/3 seconds, each a flat colour.
    Canvas {
        id: sheetPainter
        width: 800
        height: 270
        onPaint: {
            const context = getContext("2d");
            for (let i = 0; i < 12; ++i) {
                context.fillStyle = "rgb(" + (i * 20) + ", 40, 90)";
                context.fillRect((i % 5) * 160, Math.floor(i / 5) * 90, 160, 90);
            }
        }
    }

    // A new timeline that appears under the pointer of the test before counts as hovered.
    function init() { mouseMove(testCase, 0, 0); }

    function makeTimeline(properties) {
        const timeline = createTemporaryObject(timelineComponent, testCase, properties || {});
        verify(timeline !== null);
        waitForRendering(testCase);
        return timeline;
    }

    function hoverAt(timeline, seconds) {
        mouseMove(timeline, timeline.xAt(seconds), timeline.height / 2);
        tryVerify(function() { return Math.abs(timeline.previewTime - seconds) < 1.5; });
    }

    function sheet() {
        tryVerify(function() { return sheetPainter.available; });
        return { path: sheetPainter.toDataURL(), interval: 800 / 12, width: 160, height: 90, columns: 5, count: 12 };
    }

    function test_hovering_shows_the_frame_time_and_chapter_under_the_pointer() {
        const timeline = makeTimeline({ preview: sheet() });
        verify(!timeline.previewCard.visible);
        tryVerify(function() { return timeline.previewFrame.ready; });

        hoverAt(timeline, 0);
        verify(timeline.previewCard.visible);
        verify(timeline.previewFrame.visible);
        compare(timeline.previewFrame.frame, 0);
        compare(timeline.previewText.text, "0s · Opening");
        compare(timeline.previewCard.x, 0);

        hoverAt(timeline, 500);
        compare([timeline.previewFrame.frame, timeline.previewFrame.column, timeline.previewFrame.row], [7, 2, 1]);
        compare([timeline.previewFrame.sheet.x, timeline.previewFrame.sheet.y], [-320, -90]);
        verify(timeline.previewText.text.indexOf("Contact") > 0);

        hoverAt(timeline, 800);
        compare([timeline.previewFrame.frame, timeline.previewFrame.column, timeline.previewFrame.row], [11, 1, 2]);
        compare(timeline.previewCard.x + timeline.previewCard.width, timeline.width);

        mouseMove(testCase, 5, 5);
        tryVerify(function() { return !timeline.previewCard.visible; });
    }

    function test_without_a_preview_the_pointer_shows_the_time_only() {
        const timeline = makeTimeline({ chapters: [] });
        hoverAt(timeline, 400);
        verify(timeline.previewCard.visible);
        verify(!timeline.previewFrame.visible);
        verify(/^(399|400)s$/.test(timeline.previewText.text));

        const unknown = makeTimeline({ duration: 0, y: 200 });
        mouseMove(unknown, 400, 12);
        wait(20);
        verify(!unknown.previewCard.visible);
    }

    function test_a_drag_previews_its_target_and_seeks_when_it_ends() {
        const timeline = makeTimeline();
        seekSpy.target = timeline;
        seekSpy.clear();
        mousePress(timeline, timeline.xAt(300), 12);
        mouseMove(timeline, timeline.xAt(600), 12);
        fuzzyCompare(timeline.previewTime, 600, 1.5);
        compare(seekSpy.count, 0);
        mouseRelease(timeline, timeline.xAt(600), 12);
        compare(seekSpy.count, 1);
        fuzzyCompare(seekSpy.signalArguments[0][0], 600, 1.5);
    }

    function test_the_bar_shows_what_is_buffered_and_where_chapters_begin() {
        const timeline = makeTimeline();
        verify(!timeline.bufferedBar.visible);
        timeline.bufferedUntil = 400;
        verify(timeline.bufferedBar.visible);
        const bar = timeline.bufferedBar;
        const end = bar.mapToItem(timeline, bar.width, 0).x;
        fuzzyCompare(end, timeline.xAt(400), 1);
        timeline.position = 500;
        compare(bar.width, 0);

        // The first chapter begins with the title, so only the second one has a mark.
        compare(timeline.chapterMarks.count, 1);
        fuzzyCompare(timeline.chapterMarks.itemAt(0).x + 1, timeline.xAt(200), 1);
    }
}
