import QtQuick
import QtTest
import Baander.Theme
import Baander.Components

TestCase {
    id: testCase
    name: "StartPage"
    when: windowShown
    width: 1920
    height: 1080

    Component {
        id: pageComponent
        StartPage {
            width: 1412
            height: 972
            title: "Movies"
            ways: [{ id: "all", label: "All movies" }, { id: "genres", label: "Genres" }]
        }
    }

    SignalSpy { id: refreshes; signalName: "refreshRequested" }

    function create(properties) {
        return createTemporaryObject(pageComponent, testCase.Window.window.contentItem, properties);
    }

    function row(id, count, shape) {
        return { id: id, title: id, shape: shape || "poster", items: Array.from({ length: count }, (_, i) => ({ title: id + " " + i })) };
    }

    function focusedTitle() {
        const item = testCase.Window.window.activeFocusItem;
        return item ? item.title ?? item.text ?? "" : "";
    }

    function boxOf(item, page) {
        const at = item.mapToItem(page, 0, 0);
        return { left: at.x, top: at.y, right: at.x + item.width, bottom: at.y + item.height };
    }

    function test_the_first_tile_gets_the_focus_when_the_rows_come() {
        const page = create({ loading: true });
        page.focusInitial();
        compare(page.stateView.state, "loading");
        verify(!page.showsWays, "nothing takes the focus from the first tile");
        page.rows = [row("begun", 2, "wide"), row("added", 5)];
        page.loading = false;
        tryVerify(() => focusedTitle() === "begun 0");
        verify(page.showsWays);
    }

    function test_rows_that_come_do_not_take_the_focus_from_another_place() {
        const elsewhere = createTemporaryObject(buttonComponent, testCase.Window.window.contentItem);
        const page = create({ loading: true });
        elsewhere.forceActiveFocus();
        page.rows = [row("added", 5)];
        wait(20);
        verify(elsewhere.activeFocus);
    }

    Component {
        id: buttonComponent
        FocusButton { text: "Elsewhere" }
    }

    function test_the_arrows_go_to_what_lies_in_their_direction() {
        const page = create({ rows: [row("begun", 3, "wide"), row("added", 8), row("crime", 2)] });
        waitForRendering(page);
        page.focusInitial();
        keyClick(Qt.Key_Right);
        compare(focusedTitle(), "begun 1");
        // The second wide tile stands over the third poster.
        keyClick(Qt.Key_Down);
        compare(focusedTitle(), "added 2");
        keyClick(Qt.Key_Down);
        compare(focusedTitle(), "crime 1");
        keyClick(Qt.Key_Down);
        compare(focusedTitle(), "crime 1");
        keyClick(Qt.Key_Up);
        keyClick(Qt.Key_Up);
        keyClick(Qt.Key_Up);
        compare(focusedTitle(), "All movies");
        keyClick(Qt.Key_Right);
        compare(focusedTitle(), "Genres");
        const opened = [];
        page.wayOpened.connect(id => opened.push(id));
        keyClick(Qt.Key_Return);
        compare(opened, ["genres"]);
        keyClick(Qt.Key_Up);
        compare(focusedTitle(), "Genres");
        keyClick(Qt.Key_Down);
        verify(page.rowAt(0).activeFocus);
    }

    function test_the_focused_tile_is_whole_with_its_title_and_its_ring() {
        const page = create({ rows: [row("begun", 2, "wide"), row("added", 5), row("crime", 5), row("war", 5)] });
        waitForRendering(page);
        page.focusInitial();
        for (let i = 0; i < 4; ++i) {
            if (i > 0) keyClick(Qt.Key_Down);
            wait(Motion.move + 50);
            const line = page.rowAt(i);
            const ring = boxOf(line.tileAt(line.currentIndex).focusRing, page);
            verify(boxOf(line, page).top >= 0, "the title of row " + i);
            verify(ring.bottom <= page.height + Theme.safeArea.vertical, "the tile of row " + i + ": " + ring.bottom);
        }
        keyClick(Qt.Key_Up); keyClick(Qt.Key_Up); keyClick(Qt.Key_Up);
        wait(Motion.move + 50);
        compare(boxOf(page.titleText.parent, page).top, 0);
    }

    function test_what_could_not_be_read_is_said_once_above_the_rows_that_are_there() {
        const page = create({ rows: [row("added", 5)], errorMessage: "The library does not answer." });
        refreshes.target = page;
        refreshes.clear();
        page.focusInitial();
        verify(page.showsProblem && !page.showsState);
        compare(focusedTitle(), "added 0");
        keyClick(Qt.Key_Up);
        verify(page.retryButton.activeFocus);
        keyClick(Qt.Key_Return);
        compare(refreshes.count, 1);
        page.loading = true;
        page.errorMessage = "";
        tryVerify(() => page.rowAt(0).activeFocus, 1000, "the button is gone, and the first row has the focus");
        keyClick(Qt.Key_Up);
        compare(focusedTitle(), "All movies");
    }

    function test_a_page_without_rows_says_why_data() {
        return [
            { tag: "loads", properties: { loading: true }, state: "loading" },
            { tag: "nothing there", properties: { emptyHeading: "There are no movies yet" }, state: "emptyHome", heading: "There are no movies yet", button: "Check again" },
            { tag: "refused", properties: { errorMessage: "Children do not see this." }, state: "rowError", message: "Children do not see this.", button: "Try again" },
            { tag: "away", properties: { serverUnreachable: true, errorMessage: "No route" }, state: "serverUnreachable", heading: "The server cannot be reached", button: "Try again" }
        ];
    }

    function test_a_page_without_rows_says_why(data) {
        const page = create(data.properties);
        page.focusInitial();
        verify(page.showsState && !page.showsWays);
        compare(page.stateView.state, data.state);
        if (data.heading) compare(page.stateView.headingText.text, data.heading);
        if (data.message) compare(page.stateView.messageText.text, data.message);
        if (data.button) {
            verify(page.stateView.retryButton.activeFocus);
            compare(page.stateView.retryButton.text, data.button);
        }
    }

    function test_an_empty_page_can_lead_to_what_fills_it() {
        const page = create({ emptyHeading: "No stations yet", emptyWay: "genres" });
        const opened = [];
        page.wayOpened.connect(id => opened.push(id));
        page.focusInitial();
        compare(page.stateView.headingText.text, "No stations yet");
        compare(focusedTitle(), "Genres");
        keyClick(Qt.Key_Return);
        compare(opened, ["genres"]);
    }

    function test_a_row_that_is_read_again_keeps_the_focus_and_its_place() {
        const page = create({ rows: [row("begun", 2, "wide"), row("added", 30)] });
        waitForRendering(page);
        page.focusInitial();
        page.focusRow(1, 12);
        compare(focusedTitle(), "added 12");
        const x = page.rowAt(1).flickable.contentX;
        page.rows = [row("begun", 3, "wide"), row("added", 30)];
        wait(20);
        compare(focusedTitle(), "added 12");
        compare(page.rowAt(1).flickable.contentX, x);
        page.rows = [row("added", 30)];
        tryVerify(() => page.rowAt(0).activeFocus, 1000, "the row with the focus is gone");
    }

    function test_the_way_back_leads_to_the_same_tile_and_the_same_button() {
        const rows = [row("begun", 2, "wide"), row("added", 30), row("crime", 30)];
        const page = create({ rows: rows });
        waitForRendering(page);
        page.focusInitial();
        page.focusRow(1, 9);
        page.focusRow(2, 14);
        const state = page.saveState();
        const later = create({ rows: rows });
        waitForRendering(later);
        later.restoreState(state);
        compare(focusedTitle(), "crime 14");
        compare(later.flickable.contentY, page.flickable.contentY);
        compare(later.rowAt(1).currentIndex, 9);

        page.focusWay(1);
        later.restoreState(page.saveState());
        compare(focusedTitle(), "Genres");
    }

    function test_who_comes_back_from_the_rail_finds_the_tile_from_before() {
        const elsewhere = createTemporaryObject(buttonComponent, testCase.Window.window.contentItem);
        const page = create({ rows: [row("begun", 2, "wide"), row("added", 30)] });
        waitForRendering(page);
        page.focusRow(1, 4);
        elsewhere.forceActiveFocus();
        page.focusInitial();
        compare(focusedTitle(), "added 4");
    }

    function test_the_ways_stand_beside_a_short_title_and_below_a_long_one_data() {
        return [
            { tag: "short", title: "Movies", beside: true, width: 1412 },
            { tag: "long", title: "Everything that the household has recorded since the summer of 1998", beside: false, width: 1412 },
            { tag: "narrow", title: "Movies", beside: false, width: 560 }
        ];
    }

    function test_the_ways_stand_beside_a_short_title_and_below_a_long_one(data) {
        const page = create({ title: data.title, width: data.width, rows: [row("added", 3)] });
        waitForRendering(page);
        const title = boxOf(page.titleText, page);
        const last = boxOf(page.wayRepeater.itemAt(1), page);
        if (data.beside) {
            fuzzyCompare(last.right, data.width - Theme.space.md, 1);
            verify(boxOf(page.wayRepeater.itemAt(0), page).left > title.right);
        } else {
            verify(boxOf(page.wayRepeater.itemAt(0), page).top >= title.bottom);
        }
        verify(last.right <= data.width - Theme.space.md + 1);
        verify(boxOf(page.rowAt(0), page).top >= last.bottom);
    }
}
