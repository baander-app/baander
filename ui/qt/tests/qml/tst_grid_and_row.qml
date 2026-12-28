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

        MediaTile {}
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
        verify(grid.tileAt(3).activeFocus);
        compare(grid.tileAt(3).title, "Miles Ahead");
        compare(grid.tileAt(2).activeFocus, false);
        compare(activeFocusLeaves(grid), 1);
        compare(visibleFocusRings(grid), 1);
    }

    function test_back_from_letter_strip_returns_to_current_grid_item() {
        const grid = create(gridComponent, { sourceModel: sampleItems() });
        verify(grid !== null);
        grid.focusIndex(6);
        wait(0);

        compare(grid.currentIndex, 6);
        verify(grid.tileAt(6).activeFocus);
        pressKey(Qt.Key_Left);

        verify(grid.letterStrip.activeFocus);
        compare(grid.letterStrip.currentIndex, 3);
        compare(grid.letterStrip.letters[3], "Z");

        pressKey(Qt.Key_Up);
        compare(grid.letterStrip.currentIndex, 2);
        compare(grid.letterStrip.letters[2], "M");

        pressKey(Qt.Key_Escape);

        compare(grid.currentIndex, 6);
        verify(grid.tileAt(6).activeFocus);
        verify(grid.tileAt(3).activeFocus === false);
        compare(grid.tileAt(6).title, "Ziggy Stardust");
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
        const tile = grid.tileAt(grid.currentIndex);
        const pos = tile.mapToItem(grid.viewport, 0, 0);
        verify(pos.y - grid.tileSize.reachY >= -0.5);
        verify(pos.y + tile.height + grid.tileSize.reachY <= grid.viewport.height + 0.5);
        verify(pos.x - grid.tileSize.reachX >= -0.5);
        verify(pos.x + tile.width + grid.tileSize.reachX <= grid.viewport.width + 0.5);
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
        const tile = row.tileAt(0);
        compare(tile.width, Theme.tile.squareWidth);
        compare(tile.artwork.height, Theme.tile.squareHeight);
        compare(tile.focusRing.visible, true);
        compare(activeFocusLeaves(row), 1);
        compare(visibleFocusRings(row), 1);

        for (let step = 0; step < 5; ++step) pressKey(Qt.Key_Right);

        compare(row.currentIndex, 5);
        verify(row.flickable.contentX > 0);
        const focusedTile = row.tileAt(5);
        const pos = focusedTile.mapToItem(row.viewport, 0, 0);
        verify(pos.x - row.tileSize.reachX >= -0.5);
        verify(pos.x + focusedTile.width + row.tileSize.reachX <= row.viewport.width + 0.5);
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
        const ring = item.focusRing.mapToItem(strip.flickable, 0, 0, item.focusRing.width, item.focusRing.height);
        verify(ring.x >= 0 && ring.y >= 0 && ring.x + ring.width <= strip.width && ring.y + ring.height <= strip.height, "nothing cuts the ring");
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
        compare(tile.artwork.width, Theme.tile.posterWidth);
        compare(tile.artwork.height, Theme.tile.posterHeight);

        tile.kind = "square";
        compare(tile.width, Theme.tile.squareWidth);
        compare(tile.artwork.width, Theme.tile.squareWidth);
        compare(tile.artwork.height, Theme.tile.squareHeight);

        tile.kind = "wide";
        compare(tile.width, Theme.tile.wideWidth);
        compare(tile.height, Theme.tile.wideHeight);
        compare(tile.artwork.height, Theme.tile.wideHeight);
        compare(tile.artwork.width / tile.artwork.height, Theme.tile.posterWidth / Theme.tile.posterHeight, "a whole poster");
    }

    function test_a_tile_shows_its_picture_or_its_colour_data() {
        return [
            { tag: "with a picture", url: "image://sized/cover", status: Image.Ready },
            { tag: "without one", url: "", status: Image.Null },
            { tag: "with one that fails", url: String(Qt.resolvedUrl("no-such-cover.png")), status: Image.Error }
        ];
    }

    function test_a_tile_shows_its_picture_or_its_colour(data) {
        if (data.status === Image.Error) ignoreWarning(/Cannot open/);
        const tile = create(tileComponent, { kind: "square", item: { title: "Arrival", subtitle: "ABBA", artworkUrl: data.url } });
        tryCompare(tile.artwork.image, "status", data.status);
        const picture = grabImage(tile);
        const seen = picture.pixel(tile.width / 2, tile.artwork.height / 2);
        verify(Qt.colorEqual(seen, data.status === Image.Ready ? "#ff0000" : Theme.color.muted), String(seen));
        // The name stands below the picture on the card's own surface, whatever became of the picture.
        const name = tile.caption.children[0];
        compare(name.text, "Arrival");
        verify(name.visible && !name.truncated);
        verify(name.mapToItem(tile, 0, 0).y >= tile.artwork.height);
        verify(tile.caption.y + tile.caption.height <= tile.height);
        verify(Qt.colorEqual(picture.pixel(tile.width - 4, tile.artwork.height + 4), Theme.color.card));
    }

    function test_the_covers_of_a_playlist_make_a_square() {
        const covers = ["image://sized/1", "image://sized/2", "image://sized/3", "image://sized/4"];
        const tile = create(tileComponent, { kind: "square", item: { title: "Night Driving", artworkUrl: covers[0], artworkUrls: covers } });
        compare(tile.artwork.quarters.count, 4);
        for (let i = 0; i < 4; ++i) {
            const quarter = tile.artwork.quarters.itemAt(i);
            tryVerify(() => quarter.ready);
            compare(quarter.width, tile.width / 2);
        }
        compare(tile.artwork.image.status, Image.Null, "the first cover alone is not asked for");
    }

    function test_a_wide_tile_names_everything_beside_the_poster() {
        const tile = create(tileComponent, { kind: "wide", item: { title: "Signal Street", subtitle: "S01 E02 · A Rather Long Name for One Episode", detail: "Resume at 12:20" } });
        waitForRendering(tile);
        for (const line of [0, 1, 2].map(i => tile.caption.children[i])) {
            verify(line.visible && !line.truncated, line.text);
            verify(line.mapToItem(tile, 0, 0).x > tile.artwork.width);
        }
        verify(tile.caption.y >= 0 && tile.caption.y + tile.caption.height <= tile.height);
    }

    function test_two_lines_of_every_script_stay_on_the_card_data() {
        return [
            { tag: "Latin", title: "Glass Harbour", subtitle: "Mira Solberg" },
            { tag: "Japanese", title: "ガラスの港", subtitle: "山田と海" },
            { tag: "Thai", title: "ท่าเรือที่นี่", subtitle: "ผู้ร้องเพลงนี้" },
            { tag: "Burmese", title: "မြန်မာသီချင်းကြီး", subtitle: "အဆိုတော်ကြီး" }
        ];
    }

    function test_two_lines_of_every_script_stay_on_the_card(data) {
        const tile = create(tileComponent, { kind: "square", item: { title: data.title, subtitle: data.subtitle } });
        waitForRendering(tile);
        verify(tile.caption.children[1].visible);
        verify(tile.caption.y >= tile.artwork.height, "the title begins below the picture");
        verify(tile.caption.y + tile.caption.height <= tile.height, "the second line ends on the card");
    }

    /** Where the tiles and the title are, without the growth of the focused one. */
    function places(view, count) {
        const list = [];
        for (let i = 0; i < count; ++i) {
            const tile = view.tileAt(i);
            list.push([tile.x, tile.y, tile.width, tile.height, tile.parent.mapToItem(view, tile.x, tile.y).x, tile.parent.mapToItem(view, tile.x, tile.y).y].join());
        }
        return list.join(" ");
    }

    function test_focus_moves_nothing_else_data() {
        return [
            { tag: "a row of covers", component: rowComponent, properties: { width: 1456, sourceKind: "square" }, others: [0, 2] },
            { tag: "a row of posters", component: rowComponent, properties: { width: 1456, sourceKind: "poster" }, others: [0, 2] },
            { tag: "a row of wide tiles", component: rowComponent, properties: { width: 1728, sourceKind: "wide" }, others: [0, 2] },
            { tag: "a grid", component: gridComponent, properties: { width: 1456 }, others: [0, 2, 6] }
        ];
    }

    function test_focus_moves_nothing_else(data) {
        const view = create(data.component, Object.assign({ sourceModel: sampleItems() }, data.properties));
        waitForRendering(view);
        const before = places(view, 3);
        view.currentIndex = 1;
        view.focusInitial();
        const tile = view.tileAt(1);
        verify(tile.activeFocus);
        fuzzyCompare(tile.scale, Theme.focus.scale, 0.0001);
        waitForRendering(view);
        compare(places(view, 3), before);

        // The ring stays free of the tile itself, of its neighbours and of the edge of what is seen.
        const ring = tile.focusRing;
        const ringBox = ring.mapToItem(view.viewport, 0, 0, ring.width, ring.height);
        const own = tile.mapToItem(view.viewport, 0, 0, tile.width, tile.height);
        verify(own.x - ringBox.x > ring.strokeWidth);
        for (const other of data.others) {
            const neighbour = view.tileAt(other);
            const box = neighbour.mapToItem(view.viewport, 0, 0, neighbour.width, neighbour.height);
            verify(box.x + box.width <= ringBox.x || box.x >= ringBox.x + ringBox.width
                || box.y + box.height <= ringBox.y || box.y >= ringBox.y + ringBox.height, "tile " + other);
        }
        view.currentIndex = 0;
        view.focusInitial();
        const first = view.tileAt(0).focusRing.mapToItem(view.viewport, 0, 0);
        verify(first.x >= 0 && first.y >= 0, "the ring of the first tile is not cut");
    }

    function manyItems(count) {
        return Array.from({ length: count }, (_, i) => ({ title: "Title " + i, artworkUrl: "image://sized/cover-" + i }));
    }

    function tilesOf(view, count) {
        const indices = [];
        for (let i = 0; i < count; ++i) if (view.tileAt(i)) indices.push(i);
        return indices;
    }

    function test_only_the_tiles_near_the_window_load_data() {
        return [
            // Five covers and a part of the sixth are seen, and two more are ready on each side.
            { tag: "a row", component: rowComponent, properties: { width: 1456 }, key: Qt.Key_Right, most: 10 },
            // Two rows of five are seen, and one more is ready above and below.
            { tag: "a grid", component: gridComponent, properties: { width: 1456, height: 972 }, key: Qt.Key_Down, most: 25 }
        ];
    }

    function test_only_the_tiles_near_the_window_load(data) {
        const count = 400;
        const view = create(data.component, Object.assign({ sourceModel: manyItems(count) }, data.properties));
        view.focusInitial();
        tryCompare(view.tileAt(0).artwork.image, "status", Image.Ready);
        wait(50);
        let near = tilesOf(view, count);
        verify(near.length <= data.most, near.length + " tiles");
        compare(near[0], 0);

        for (let i = 0; i < 30; ++i) keyClick(data.key);
        const reached = view.currentIndex;
        verify(reached >= 30);
        verify(view.tileAt(reached).activeFocus);
        tryCompare(view.tileAt(reached).artwork.image, "status", Image.Ready);
        wait(50);
        near = tilesOf(view, count);
        verify(near.length <= data.most + (data.key === Qt.Key_Down ? 5 : 2), near.length + " tiles");
        verify(near[0] > 0, "the first tiles and their pictures are gone");
    }
}
