import QtQuick
import QtTest
import Baander.Components

TestCase {
    id: testCase
    name: "SeekBar"
    when: windowShown
    width: 1200
    height: 200

    Component {
        id: barComponent
        SeekBar {
            property var asked: []
            width: 1000
            position: 100
            duration: 600
            onSeekRequested: seconds => asked = asked.concat([seconds])
        }
    }

    function create(properties) {
        const bar = createTemporaryObject(barComponent, testCase.Window.window.contentItem, properties || {});
        bar.forceActiveFocus();
        return bar;
    }

    function test_times_data() {
        return [
            { tag: "short", position: 9.9, duration: 65, texts: ["0:09", "1:05"] },
            { tag: "from an hour on", position: 3723, duration: 36000, texts: ["1:02:03", "10:00:00"] },
            { tag: "past the end", position: 70, duration: 65, texts: ["1:05", "1:05"] },
            { tag: "of unknown length", position: 70, duration: 0, texts: ["1:10", "–:––"] }
        ];
    }

    function test_times(data) {
        const bar = create({ position: data.position, duration: data.duration });
        compare([bar.positionText, bar.durationText], data.texts);
    }

    function test_an_arrow_seeks_when_it_is_let_go() {
        const bar = create();
        keyPress(Qt.Key_Right);
        verify(bar.steered);
        compare(bar.positionText, "1:50");
        compare(bar.asked, []);
        keyRelease(Qt.Key_Right);
        compare(bar.asked, [110]);
        verify(!bar.steered);
        bar.position = 5;
        keyClick(Qt.Key_Left);
        compare(bar.asked, [110, 0]);
    }

    function test_steps_from_elsewhere_seek_once_they_rest() {
        const bar = create();
        bar.step(1);
        bar.step(1);
        bar.step(-1);
        compare(bar.asked, []);
        tryCompare(bar, "asked", [110]);
    }

    function test_the_pointer_drags_the_place() {
        const bar = create();
        const slide = bar.slide;
        mousePress(slide, slide.width / 4, slide.height / 2);
        mouseMove(slide, slide.width / 2, slide.height / 2, -1, Qt.LeftButton);
        fuzzyCompare(bar.shown, 300, 1);
        compare(bar.asked, []);
        // What plays goes on meanwhile, and the handle stays with the pointer.
        bar.position = 101;
        fuzzyCompare(bar.shown, 300, 1);
        mouseRelease(slide, slide.width / 2, slide.height / 2);
        compare(bar.asked.length, 1);
        fuzzyCompare(bar.asked[0], 300, 1);
    }

    function test_without_a_length_nothing_moves() {
        const bar = create({ duration: 0 });
        keyClick(Qt.Key_Right);
        mouseClick(bar.slide);
        compare(bar.asked, []);
    }
}
