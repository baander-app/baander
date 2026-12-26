import QtQuick
import QtTest
import Baander.Desktop.Components

/** A new list keeps the delegates of the items it still holds. */
TestCase {
    id: testCase
    name: "DesktopRowModel"

    Component {
        id: rowsComponent
        Column {
            property var list: []
            property alias repeater: repeaterItem
            property int built: 0
            Repeater {
                id: repeaterItem
                model: DesktopRowModel { items: list; keyField: "slug" }
                delegate: Item {
                    readonly property var entry: JSON.parse(model.json)
                    property int changes: 0
                    onEntryChanged: ++changes
                    Component.onCompleted: ++built
                }
            }
        }
    }

    function rows(slugs) { return slugs.map(slug => ({ slug: slug, name: "Name of " + slug })) }

    function shown(view) {
        const slugs = []
        for (let i = 0; i < view.repeater.count; ++i) slugs.push(view.repeater.itemAt(i).entry.slug)
        return slugs
    }

    function test_a_new_list_keeps_the_delegates_it_still_holds_data() {
        return [
            { tag: "the same", next: ["a", "b", "c", "d"], built: 0 },
            { tag: "removed", next: ["a", "d"], built: 0 },
            { tag: "added at both ends", next: ["x", "a", "b", "c", "d", "y"], built: 2 },
            { tag: "reversed", next: ["d", "c", "b", "a"], built: 0 },
            { tag: "all at once", next: ["d", "x", "b", "a"], built: 1 },
            { tag: "another list", next: ["x", "y"], built: 2 },
            { tag: "emptied", next: [], built: 0 }
        ]
    }

    function test_a_new_list_keeps_the_delegates_it_still_holds(row) {
        const view = createTemporaryObject(rowsComponent, testCase, { list: rows(["a", "b", "c", "d"]) })
        const before = {}
        for (let i = 0; i < 4; ++i) before[view.repeater.itemAt(i).entry.slug] = view.repeater.itemAt(i)
        view.built = 0
        view.list = rows(row.next)
        compare(shown(view), row.next)
        compare(view.built, row.built)
        for (let i = 0; i < row.next.length; ++i) {
            const kept = before[row.next[i]]
            if (kept) verify(view.repeater.itemAt(i) === kept, row.next[i] + " keeps its delegate")
        }
    }

    function test_only_the_delegate_of_a_changed_item_takes_a_new_one() {
        const list = rows(["a", "b"])
        const view = createTemporaryObject(rowsComponent, testCase)
        view.list = list
        const counts = [view.repeater.itemAt(0).changes, view.repeater.itemAt(1).changes]
        view.list = [list[0], { slug: "b", name: "Another name" }]
        compare(view.repeater.itemAt(0).changes, counts[0])
        compare(view.repeater.itemAt(1).changes, counts[1] + 1)
        compare(view.repeater.itemAt(1).entry.name, "Another name")
    }

    Component {
        id: longListComponent
        ListView {
            height: 200
            width: 100
            model: DesktopRowModel {}
            delegate: Item {
                height: 20
                readonly property var entry: JSON.parse(model.json)
            }
        }
    }

    function test_a_long_list_costs_only_what_is_shown() {
        let written = 0
        const entry = index => ({ publicId: "row" + index, toJSON: () => { ++written; return { publicId: "row" + index } } })
        const list = Array.from({ length: 2000 }, (_, index) => entry(index))
        const view = createTemporaryObject(longListComponent, testCase)
        view.model.items = list
        compare(view.count, 2000)
        tryVerify(() => view.itemAtIndex(5) !== null)
        verify(written > 5 && written < 100, String(written))
        written = 0
        view.model.items = list.concat([entry(2000), entry(2001)])
        compare(view.count, 2002)
        wait(20)
        verify(written <= 2, String(written))
        compare(view.model.get(2001).key, "row2001#1")
    }

    function test_items_that_share_a_key_all_have_a_delegate() {
        const view = createTemporaryObject(rowsComponent, testCase, { list: rows(["a", "a", "b"]) })
        const second = view.repeater.itemAt(1)
        view.list = rows(["c", "a", "a"])
        compare(shown(view), ["c", "a", "a"])
        verify(view.repeater.itemAt(2) === second)
    }
}
