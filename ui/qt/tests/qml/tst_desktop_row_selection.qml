import QtQuick
import QtTest
import Baander.Desktop.Components

/** Selecting rows as in a file manager. */
TestCase {
    id: testCase
    name: "DesktopRowSelection"

    Component { id: selectionComponent; DesktopRowSelection {} }

    function rows(names) { return names.split("").map(name => ({ publicId: name, title: "Song " + name })) }
    function selection() { return createTemporaryObject(selectionComponent, testCase, { items: rows("abcdefg") }) }
    function chosen(of) { return of.chosen.map(item => item.publicId).join("") }

    function test_a_row_and_what_ctrl_and_shift_make_of_it() {
        const rows = selection()
        rows.select("c")
        compare(chosen(rows), "c")
        rows.toggle("f")
        rows.toggle("a")
        compare(chosen(rows), "acf")
        rows.toggle("f")
        compare(chosen(rows), "ac")
        rows.select("c")
        rows.extendTo("e")
        compare(chosen(rows), "cde")
        // It turns around where it began.
        rows.extendTo("a")
        compare(chosen(rows), "abc")
        rows.toggle("e")
        rows.extendTo("f", true)
        compare(chosen(rows), "abcef")
        rows.select("missing")
        compare(chosen(rows), "abcef")
        rows.clear()
        compare(rows.count, 0)
        rows.extendTo("d")
        compare(chosen(rows), "d")
    }

    function test_the_keyboard_moves_the_end_of_the_selection() {
        const rows = selection()
        compare(rows.extendBy(1, "c"), 3)
        compare(rows.extendBy(1, "d"), 4)
        compare(chosen(rows), "cde")
        compare([rows.extendBy(-1, "e"), rows.extendBy(-1, "d"), rows.extendBy(-1, "c")], [3, 2, 1])
        compare(chosen(rows), "bc")
        compare(rows.extendBy(-5, "b"), 0)
        compare(chosen(rows), "abc")
        // The focus has gone to another row since.
        compare(rows.extendBy(1, "f"), 6)
        compare(chosen(rows), "fg")
        // The focus goes back into the selection, which ends there from then on.
        rows.select("b")
        rows.extendTo("f")
        compare(rows.extendBy(1, "c"), 3)
        compare(chosen(rows), "bcd")
        rows.selectAll()
        compare(rows.count, 7)
        compare(rows.extendBy(-1, "c"), 1)
        compare(chosen(rows), "ab")
        compare(rows.extendBy(1, "missing"), -1)
    }

    function test_a_list_that_is_read_again_keeps_the_rows_it_still_has() {
        const rows = selection()
        rows.select("b")
        rows.extendTo("d")
        let changes = 0
        rows.changed.connect(() => ++changes)
        rows.items = testCase.rows("abcdefgh")
        compare(changes, 0)
        rows.items = testCase.rows("xdcf")
        compare(changes, 1)
        compare(chosen(rows), "dc")
        compare(rows.chosen[0].title, "Song d")
        verify(rows.holds("c") && !rows.holds("b"))
        rows.extendTo("f")
        compare(chosen(rows), "f", "the row it began at has gone")
        rows.items = []
        compare(rows.count, 0)
    }
}
