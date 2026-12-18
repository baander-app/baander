import QtQuick
import QtTest
import Baander.Theme
import Baander.Components

TestCase {
    id: testCase
    name: "GridAndRow"
    when: windowShown
    width: 1728
    height: 972

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    Component {
        id: gridComponent

        MediaGrid {
            width: 1728
            height: 900
            property var sourceModel: []
            model: sourceModel
        }
    }

    Component {
        id: rowComponent

        MediaRow {
            width: 800
            property var sourceModel: []
            property string sourceKind: "square"
            model: sourceModel
            tileKind: sourceKind
        }
    }

    Component {
        id: letterStripComponent

        LetterStrip {
            width: 96
            height: 300
            property var sourceLetters: []
            letters: sourceLetters
        }
    }

    Component {
        id: tileComponent

        MediaTile {
            title: "Tile"
        }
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

    function sampleItems() {
        return [
            { title: "Abbey Road", subtitle: "The Beatles" },
            { title: "Arrival", subtitle: "ABBA" },
            { title: "Kind of Blue", subtitle: "Miles Davis" },
            { title: "Miles Ahead", subtitle: "Miles Davis" },
            { title: "Mingus Ah Um", subtitle: "Charles Mingus" },
            { title: "Zebra", subtitle: "Zebra" },
            { title: "Ziggy Stardust", subtitle: "David Bowie" }
        ];
    }

    function test_letter_strip_jumps_to_first_item_for_letter() {
        const grid = create(gridComponent, { sourceModel: sampleItems() });
        verify(grid !== null);
        grid.focusInitial();
        wait(0);

        compare(grid.currentIndex, 0);
        compare(activeFocusLeaves(grid), 1);
        compare(visibleFocusRings(grid), 1);
        verify(grid.letterStrip.visible);
        compare(Array.from(grid.letterStrip.letters).join(""), "AKMZ");

        pressKey(Qt.Key_Left);

        verify(grid.letterStrip.activeFocus);
        compare(grid.letterStrip.currentIndex, 0);
        verify(grid.letterStrip.repeater.itemAt(0).focusRing.visible);
        compare(activeFocusLeaves(grid), 1);
        compare(visibleFocusRings(grid), 1);

        pressKey(Qt.Key_Down);
        compare(grid.letterStrip.currentIndex, 1);
        compare(activeFocusLeaves(grid), 1);
        compare(visibleFocusRings(grid), 1);

        pressKey(Qt.Key_Down);
        compare(grid.letterStrip.currentIndex, 2);
        compare(grid.letterStrip.letters[2], "M");
        compare(activeFocusLeaves(grid), 1);
        compare(visibleFocusRings(grid), 1);

        pressKey(Qt.Key_Return);

        compare(grid.currentIndex, 3);
        verify(!grid.letterStrip.activeFocus);
        verify(grid.tileRepeater.itemAt(3).activeFocus);
        compare(grid.tileRepeater.itemAt(3).title, "Miles Ahead");
        compare(grid.tileRepeater.itemAt(2).activeFocus, false);
        compare(activeFocusLeaves(grid), 1);
        compare(visibleFocusRings(grid), 1);
    }

    function test_back_from_letter_strip_returns_to_current_grid_item() {
        const grid = create(gridComponent, { sourceModel: sampleItems() });
        verify(grid !== null);
        grid.focusIndex(6);
        wait(0);

        compare(grid.currentIndex, 6);
        verify(grid.tileRepeater.itemAt(6).activeFocus);
        pressKey(Qt.Key_Left);

        verify(grid.letterStrip.activeFocus);
        compare(grid.letterStrip.currentIndex, 3);
        compare(grid.letterStrip.letters[3], "Z");

        pressKey(Qt.Key_Up);
        compare(grid.letterStrip.currentIndex, 2);
        compare(grid.letterStrip.letters[2], "M");

        pressKey(Qt.Key_Escape);

        compare(grid.currentIndex, 6);
        verify(grid.tileRepeater.itemAt(6).activeFocus);
        verify(grid.tileRepeater.itemAt(3).activeFocus === false);
        compare(grid.tileRepeater.itemAt(6).title, "Ziggy Stardust");
        compare(activeFocusLeaves(grid), 1);
        compare(visibleFocusRings(grid), 1);
    }

    function test_grid_scrolls_focused_item_and_ring_into_view() {
        const items = [];
        for (let i = 0; i < 24; ++i) items.push({ title: "Title " + (i + 1), subtitle: "Subtitle" });
        const grid = create(gridComponent, { sourceModel: items });
        verify(grid !== null);
        grid.height = 700;
        wait(0);
        grid.focusInitial();
        wait(0);

        verify(grid.effectiveColumns >= 4);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Right);

        verify(grid.currentIndex > 0);
        verify(grid.flickable.contentY > 0);
        const tile = grid.tileRepeater.itemAt(grid.currentIndex);
        const pos = tile.mapToItem(grid.flickable, 0, 0);
        verify(pos.y - grid.focusMarginY >= -0.5);
        verify(pos.y + tile.height + grid.focusMarginY <= grid.flickable.height + 0.5);
        verify(pos.x - grid.focusMarginX >= -0.5);
        verify(pos.x + tile.width + grid.focusMarginX <= grid.flickable.width + 0.5);
        compare(activeFocusLeaves(grid), 1);
        compare(visibleFocusRings(grid), 1);
    }

    function test_row_scrolls_horizontally_to_keep_focus_visible() {
        const items = [];
        for (let i = 0; i < 8; ++i) items.push({ title: "Album " + (i + 1), subtitle: "Artist" });
        const row = create(rowComponent, { sourceModel: items, sourceKind: "square" });
        verify(row !== null);
        row.focusInitial();
        wait(0);

        verify(row.visible);
        compare(row.tileKind, "square");
        const tile = row.repeater.itemAt(0);
        compare(tile.width, Theme.tile.squareWidth);
        compare(tile.height, Theme.tile.squareHeight);
        compare(tile.focusRing.visible, true);
        compare(activeFocusLeaves(row), 1);
        compare(visibleFocusRings(row), 1);

        for (let step = 0; step < 5; ++step) pressKey(Qt.Key_Right);

        compare(row.currentIndex, 5);
        verify(row.flickable.contentX > 0);
        const focusedTile = row.repeater.itemAt(5);
        const pos = focusedTile.mapToItem(row.flickable, 0, 0);
        verify(pos.x - row.focusMarginX >= -0.5);
        verify(pos.x + focusedTile.width + row.focusMarginX <= row.flickable.width + 0.5);
        verify(focusedTile.activeFocus);
        compare(activeFocusLeaves(row), 1);
        compare(visibleFocusRings(row), 1);

        const savedX = row.flickable.contentX;
        const savedState = row.saveState();
        row.restoreState(savedState);
        wait(0);
        compare(row.currentIndex, 5);
        compare(row.flickable.contentX, savedX);
    }

    function test_empty_row_is_hidden() {
        const row = create(rowComponent, { sourceModel: [] });
        verify(row !== null);
        wait(0);
        verify(!row.visible);
        compare(row.implicitHeight, 0);
    }

    function test_letter_strip_scrolls_to_letter() {
        const letters = "ABCDEFGHIJKLMNOPQRSTUVWXYZ".split("");
        const strip = create(letterStripComponent, { letters: letters });
        verify(strip !== null);
        wait(0);
        strip.focusIndex(12);
        wait(0);

        compare(strip.currentIndex, 12);
        compare(strip.letters[12], "M");
        verify(strip.flickable.contentY > 0);
        const item = strip.repeater.itemAt(12);
        verify(item.activeFocus);
        const pos = item.mapToItem(strip.flickable, 0, 0);
        verify(pos.y >= -0.5);
        verify(pos.y + item.height <= strip.flickable.height + 0.5);
        compare(activeFocusLeaves(strip), 1);
        compare(visibleFocusRings(strip), 1);

        strip.focusIndex(25);
        wait(0);
        compare(strip.letters[strip.currentIndex], "Z");
        const last = strip.repeater.itemAt(25);
        const lastPos = last.mapToItem(strip.flickable, 0, 0);
        verify(lastPos.y + last.height <= strip.flickable.height + 0.5);
    }

    function test_tile_sizes_follow_theme_tokens() {
        const tile = create(tileComponent);
        verify(tile !== null);
        tile.forceActiveFocus();
        wait(0);
        verify(tile.activeFocus);
        verify(tile.focusRing.visible);
        fuzzyCompare(tile.scale, Theme.focus.scale, 0.0001);
        compare(tile.width, Theme.tile.posterWidth);
        compare(tile.height, Theme.tile.posterHeight);

        tile.kind = "square";
        compare(tile.width, Theme.tile.squareWidth);
        compare(tile.height, Theme.tile.squareHeight);

        tile.kind = "wide";
        compare(tile.width, Theme.tile.wideWidth);
        compare(tile.height, Theme.tile.wideHeight);
    }
}
