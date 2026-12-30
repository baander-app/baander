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

    // Where something is after the focus has moved, not on its way there.
    function init() { Motion.reduced = true; }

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
        id: listComponent

        FocusList {
            id: list
            width: 800
            height: 700
            property var sourceModel: []
            model: sourceModel

            delegate: Focusable {
                required property int index
                required property var modelData
                width: ListView.view.width
                height: list.rowHeight
                grows: false
            }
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
        compare(tile.artwork.height, Theme.tile.squareHeight, "as high as a cover beside it");
        fuzzyCompare(tile.artwork.width / tile.artwork.height, 16 / 9, 0.01);
        compare(tile.width, tile.artwork.width);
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
        const seen = picture.pixel(tile.width / 2, tile.artwork.height / 8);
        verify(Qt.colorEqual(seen, data.status === Image.Ready ? "#ff0000" : Theme.color.muted), String(seen));
        const standIn = tile.artwork.standInText;
        compare(standIn.visible, data.status !== Image.Ready);
        compare(standIn.text, "A");
        // The name stands below the picture, whatever became of the picture.
        const name = tile.caption.children[0];
        compare(name.text, "Arrival");
        verify(name.visible && !name.truncated);
        verify(name.mapToItem(tile, 0, 0).y >= tile.artwork.height);
        verify(tile.caption.y + tile.caption.height <= tile.height);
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

    function test_a_wide_tile_names_everything_below_the_still() {
        const tile = create(tileComponent, { kind: "wide", item: { title: "Signal Street", subtitle: "S01 E02 · The Long Way Home", detail: "Resume at 12:20" } });
        waitForRendering(tile);
        for (const line of [0, 1, 2].map(i => tile.caption.children[i])) {
            verify(line.visible && !line.truncated, line.text);
            verify(line.mapToItem(tile, 0, 0).y >= tile.artwork.height);
        }
        verify(tile.caption.y >= 0 && tile.caption.y + tile.caption.height <= tile.height);
    }

    function test_a_long_second_line_takes_the_room_that_the_title_leaves() {
        const tile = create(tileComponent, { kind: "square", item: { title: "Sunday Engine", subtitle: "Vesterbros Store Harmoniorkester" } });
        waitForRendering(tile);
        const [title, subtitle] = tile.caption.children;
        compare(title.lineCount, 1);
        compare(subtitle.lineCount, 2);
        verify(!subtitle.truncated);
        verify(tile.caption.y + tile.caption.height <= tile.height);
    }

    function test_what_was_begun_shows_how_far() {
        const tile = create(tileComponent, { kind: "wide", item: { title: "Signal Street", progress: 0.5 } });
        const track = tile.children.find(item => item.visible && item.height === 6);
        verify(track);
        compare(track.children[0].width, Math.round(track.width / 2));
        tile.item = { title: "Signal Street" };
        verify(!track.visible);
    }

    function test_a_row_glides_to_where_it_has_scrolled() {
        const row = create(rowComponent, { width: 1456, sourceKind: "square", sourceModel: manyItems(20) });
        waitForRendering(row);
        row.focusItem(4);
        wait(0);
        Motion.reduced = false;
        const from = row.flickable.contentX;
        row.focusItem(5);
        verify(row.flickable.contentX > from, "the view is there at once");
        verify(row.tileAt(5).activeFocus);
        const glide = row.flickable.transform[0];
        verify(glide.x > 0, "and its drawing follows");
        tryCompare(glide, "x", 0);
        row.focusItem(19);
        compare(glide.x, 0, "a long way is a jump");
    }

    function test_two_lines_of_every_script_stay_on_the_card_data() {
        return [
            { tag: "Latin", title: "Glass Harbour", subtitle: "Lily Broberg" },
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

    function test_a_title_has_the_lines_it_needs_data() {
        return [
            { tag: "one", title: "Arrival", subtitle: "ABBA", lines: 1 },
            { tag: "two", title: "Salt on the Windowpane", subtitle: "Lily Broberg", lines: 2 },
            { tag: "more than there is room for", title: "The Extraordinarily Long and Slightly Damp Expedition", subtitle: "1998", lines: 2, cut: true },
            { tag: "tall ones", title: "မြန်မာသီချင်းကြီး မြန်မာသီချင်းကြီး", subtitle: "အဆိုတော်ကြီး", lines: 1, cut: true }
        ];
    }

    function test_a_title_has_the_lines_it_needs(data) {
        const tile = create(tileComponent, { kind: "square", item: { title: data.title, subtitle: data.subtitle } });
        waitForRendering(tile);
        const [title, subtitle] = tile.caption.children;
        compare(title.lineCount, data.lines);
        compare(title.truncated, data.cut === true);
        verify(subtitle.visible);
        verify(tile.caption.y >= tile.artwork.height && tile.caption.y + tile.caption.height <= tile.height, "all of it is on the card");
    }

    function test_two_rows_of_covers_are_whole_on_a_page_of_1080p() {
        const grid = create(gridComponent, { width: 1456, height: 972, title: "Albums A–Z", tileKind: "square", sourceModel: manyItems(40) });
        waitForRendering(grid);
        const tile = grid.tileAt(grid.effectiveColumns);
        verify(tile.mapToItem(grid, 0, 0).y + tile.height <= grid.height);
    }

    function test_a_name_stays_beside_its_picture_in_every_script_data() {
        return [{ tag: "square" }, { tag: "poster" }, { tag: "wide" }];
    }

    function test_a_name_stays_beside_its_picture_in_every_script(data) {
        const tile = create(tileComponent, { kind: data.tag, item: { title: "ليلة طويلة", subtitle: "الهيلاهيلا", detail: "ליל" } });
        for (let i = 0; i < 3; ++i) compare(tile.caption.children[i].effectiveHorizontalAlignment, Text.AlignLeft);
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

    function manyItems(count, name = "Title") {
        return Array.from({ length: count }, (_, i) => ({ title: name + " " + i, artworkUrl: "image://sized/cover-" + i }));
    }

    function test_other_contents_keep_the_place_and_the_focus_data() {
        return [
            { tag: "a row", component: rowComponent, offset: "contentX", index: 9, width: 1456 },
            { tag: "a grid", component: gridComponent, offset: "contentY", index: 45, width: 1456 },
            { tag: "a list", component: listComponent, offset: "contentY", index: 50, width: 800 }
        ];
    }

    function test_other_contents_keep_the_place_and_the_focus(data) {
        const view = create(data.component, { width: data.width, sourceModel: manyItems(200, "old") });
        const itemAt = index => view.rowAt ? view.rowAt(index) : view.tileAt(index);
        const titleOf = item => view.rowAt ? item.modelData.title : item.title;
        const focus = index => view.rowAt ? view.focusRow(index) : view.focusItem ? view.focusItem(index) : view.focusIndex(index);
        const start = view.flickable[data.offset];
        focus(data.index);
        const place = view.flickable[data.offset];
        verify(place > start);

        view.sourceModel = manyItems(201, "new");
        waitForRendering(view);
        verify(itemAt(data.index).activeFocus);
        compare(titleOf(itemAt(data.index)), "new " + data.index);
        compare(view.flickable[data.offset], place);
        compare(activeFocusLeaves(view), 1);

        // Of fewer the last is the nearest.
        view.sourceModel = manyItems(3, "few");
        waitForRendering(view);
        verify(itemAt(2).activeFocus);
        compare(view.flickable[data.offset], start);

        // Without the focus none is taken.
        const other = create(tileComponent);
        other.forceActiveFocus();
        view.sourceModel = manyItems(20, "last");
        waitForRendering(view);
        verify(other.activeFocus);
    }

    function test_a_change_before_the_focused_item_keeps_the_item_data() {
        return [
            { tag: "a row", component: rowComponent, offset: "contentX", index: 9, width: 1456 },
            { tag: "a grid", component: gridComponent, offset: "contentY", index: 45, width: 1456 },
            { tag: "a list", component: listComponent, offset: "contentY", index: 50, width: 800 }
        ];
    }

    function test_a_change_before_the_focused_item_keeps_the_item(data) {
        const items = manyItems(200, "old").map((item, i) => Object.assign({ publicId: "id-" + i }, item));
        const view = create(data.component, { width: data.width, sourceModel: items });
        const itemAt = index => view.rowAt ? view.rowAt(index) : view.tileAt(index);
        const titleOf = item => view.rowAt ? item.modelData.title : item.title;
        const focus = index => view.rowAt ? view.focusRow(index) : view.focusItem ? view.focusItem(index) : view.focusIndex(index);
        focus(data.index);

        const more = [{ publicId: "new", title: "new" }].concat(items);
        view.sourceModel = more;
        waitForRendering(view);
        verify(itemAt(data.index + 1).activeFocus);
        compare(titleOf(itemAt(data.index + 1)), "old " + data.index);
        compare(activeFocusLeaves(view), 1);

        // When it has gone, the next one is in its place.
        view.sourceModel = more.filter(item => item.title !== "old " + data.index);
        waitForRendering(view);
        verify(itemAt(data.index + 1).activeFocus);
        compare(titleOf(itemAt(data.index + 1)), "old " + (data.index + 1));
    }

    function test_another_list_in_a_row_begins_where_the_focus_is() {
        const items = manyItems(9, "old").map((item, i) => Object.assign({ publicId: "id-" + i }, item));
        const row = create(rowComponent, { width: 1456, sourceModel: items });
        row.focusItem(0);
        row.listId = "played";
        row.sourceModel = [{ publicId: "new", title: "new" }].concat(items);
        waitForRendering(row);
        verify(row.tileAt(0).activeFocus, "the first tile of the page, and not the one that was first before");
    }

    function test_the_tiles_of_a_grid_fill_its_width_data() {
        const rows = [];
        for (const width of [932, 1412, 1456, 2116, 2628, 3400]) {
            for (const kind of ["square", "poster", "wide"]) {
                for (const lettered of [true, false]) rows.push({ tag: [width, kind, lettered ? "letters" : "none"].join(", "), width: width, kind: kind, lettered: lettered });
            }
        }
        return rows;
    }

    function test_the_tiles_of_a_grid_fill_its_width(data) {
        const grid = create(gridComponent, { width: data.width, tileKind: data.kind, lettered: data.lettered, sourceModel: manyItems(40) });
        const columns = grid.effectiveColumns;
        const first = grid.tileAt(0), last = grid.tileAt(columns - 1), below = grid.tileAt(columns);
        const left = first.mapToItem(grid, 0, 0).x, right = last.mapToItem(grid, last.width, 0).x;
        if (!data.lettered) compare(left, Theme.space.md, "below the title");
        const end = data.width - Theme.space.md;
        verify(right <= end && right > end - columns, right + " of " + end);
        verify(columns === 1 || Math.abs(first.width / first.size.kindWidth - 1) < 0.25, first.width + " is about as wide as in a row");
        compare(first.artwork.width, first.width);
        fuzzyCompare(first.artwork.height / first.artwork.width, first.size.shape, 0.01);
        verify(below.y >= first.y + first.height + Theme.tile.gap, "no tile covers the one below it");
    }

    function test_the_way_down_leads_to_the_end_of_a_shorter_last_row() {
        const grid = create(gridComponent, { width: 1456, sourceModel: manyItems(12) });
        compare(grid.effectiveColumns, 5);
        grid.focusIndex(8);
        pressKey(Qt.Key_Down);
        compare(grid.currentIndex, 11);
        verify(grid.tileAt(11).activeFocus);
        pressKey(Qt.Key_Down);
        compare(grid.currentIndex, 11, "and no further");
        grid.focusIndex(5);
        pressKey(Qt.Key_Down);
        compare(grid.currentIndex, 10);
        compare(grid.tileAt(10).activeFocus, true);
        grid.focusIndex(11);
        pressKey(Qt.Key_Up);
        compare(grid.currentIndex, 6);
    }

    function test_a_letter_with_a_mark_is_under_the_letter() {
        const titles = ["1984", "Ærø", "Århus", "Bånder", "Łódź", "Øresund", "Þing", "Žižkov", "Якорь"];
        const grid = create(gridComponent, { sourceModel: titles.map(title => ({ title: title })) });
        compare(grid.letters.join(""), "ABLOZ#");
        grid.jumpToLetter("O");
        compare(grid.tileAt(grid.currentIndex).title, "Øresund");
        grid.openLetterStrip();
        compare(grid.letterStrip.letters[grid.letterStrip.currentIndex], "O");
        grid.jumpToLetter("#");
        compare(grid.currentIndex, 0);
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
