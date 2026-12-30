import QtQuick
import QtTest
import Baander.Theme
import Baander.Components
import Baander.Screens

TestCase {
    id: testCase
    name: "Search"
    when: windowShown
    width: 1920
    height: 1080

    Component {
        id: modelComponent
        QtObject {
            property var groups: []
            property string state: "idle"
            property string errorMessage: ""
            property var searched: []
            property int retries: 0
            /** What the next search ends with, without which it goes on. */
            property var answer: null

            function search(words) {
                searched = searched.concat([words]);
                groups = [];
                state = "loading";
                if (answer === null) return;
                groups = answer;
                state = answer.length > 0 ? "ready" : "noResults";
            }
            function clear() { groups = []; state = "idle"; }
            function retry() { retries += 1; }
        }
    }

    Component {
        id: searchComponent
        FocusScope {
            property alias screen: screen
            property alias model: screen.searchModel
            property var opened: []

            /** The page beside the rail of a canvas of 1920 by 1080. */
            SearchScreen {
                id: screen
                x: 412
                y: 54
                width: parent.width - 412 - 96
                height: parent.height - 108
                searchDelay: 0
                onItemActivated: (kind, publicId, item) => opened = opened.concat([kind + " " + publicId])
            }
        }
    }

    Component {
        id: stackComponent
        NavigationStack {}
    }

    Component {
        id: screenComponent
        SearchScreen { searchDelay: 0 }
    }

    Component {
        id: buttonComponent
        FocusButton { text: "Another page" }
    }

    function tiles(kind, count) {
        return Array.from({ length: count }, (_, i) => ({ kind: kind, publicId: kind + "-" + i, title: "Name " + i, subtitle: "Artist" }));
    }

    function group(id, kind, count, shape) {
        return { id: id, kind: id, title: id.charAt(0).toUpperCase() + id.slice(1), shape: shape ?? "square", items: tiles(kind, count) };
    }

    function open(properties) {
        const size = properties?.size ?? [1920, 1080];
        const page = createTemporaryObject(searchComponent, testCase.Window.window.contentItem, { width: size[0], height: size[1] });
        page.screen.recent = properties?.recent ?? [];
        page.model = createTemporaryObject(modelComponent, testCase, { answer: properties?.answer ?? null });
        page.screen.focusInitial();
        waitForRendering(page);
        return page;
    }

    function type(text) {
        for (const sign of text) keyClick(sign);
    }

    /** The focused element with its ring is on the page, below the title of its row. */
    function verifySeen(page, item) {
        verify(item.activeFocus);
        tryVerify(() => {
            const ring = item.focusRing.mapToItem(page, 0, 0, item.focusRing.width, item.focusRing.height);
            return ring.x >= 0 && ring.right <= page.width + 0.5 && ring.y >= 0 && ring.bottom <= page.height + 0.5;
        });
    }

    function test_the_words_of_a_real_keyboard_search_wherever_the_focus_is() {
        const page = open({ answer: [group("albums", "album", 3)] }), screen = page.screen;
        verify(screen.keyboard.keyRepeater.itemAt(0).activeFocus);
        type("abba");
        compare(screen.query, "abba");
        compare(page.model.searched, ["a", "ab", "abb", "abba"]);
        compare(screen.typedText.label.text, "abba");

        screen.focusResults(0);
        tryVerify(() => screen.groupAt(0)?.tileAt(0)?.activeFocus);
        keyClick(Qt.Key_Space);
        compare(page.opened, [], "a space belongs to the words");
        type("g");
        compare(screen.query, "abba g");
        verify(screen.keyboard.activeFocus);
        keyClick(Qt.Key_Backspace);
        keyClick(Qt.Key_Backspace);
        compare(screen.query, "abba");
        compare(page.model.searched[page.model.searched.length - 1], "abba");
    }

    function test_a_remote_finds_a_year_and_opens_what_it_found() {
        const page = open({ answer: [group("movies", "movie", 4, "poster")] }), screen = page.screen;
        for (const sign of "1999") {
            screen.keyboard.focusKey(screen.keyboard.keys.indexOf(sign));
            keyClick(Qt.Key_Return);
        }
        compare(screen.query, "1999");
        keyClick(Qt.Key_Right, Qt.NoModifier);
        for (let i = 0; i < 6 && screen.keyboard.activeFocus; ++i) keyClick(Qt.Key_Right);
        tryVerify(() => screen.groupAt(0).tileAt(0).activeFocus);
        keyClick(Qt.Key_Right);
        keyClick(Qt.Key_Return);
        compare(page.opened, ["movie movie-1"]);
    }

    function test_the_arrows_go_between_the_keys_and_the_results() {
        const page = open({ answer: ["albums", "artists", "songs"].map(id => group(id, "album", 9)) }), screen = page.screen;
        type("n");
        const keyboard = screen.keyboard;
        keyboard.focusKey(keyboard.keys.indexOf("f"));
        keyClick(Qt.Key_Right);
        tryVerify(() => screen.groupAt(0).tileAt(0)?.activeFocus);
        verifySeen(page, screen.groupAt(0).tileAt(0));
        keyClick(Qt.Key_Right);
        keyClick(Qt.Key_Left);
        verify(screen.groupAt(0).tileAt(0).activeFocus);
        keyClick(Qt.Key_Left);
        compare(keyboard.keys[keyboard.activeKeyIndex], "f", "back at the key that had the focus");

        // The row that lies beside the key is the one that gets it.
        keyboard.focusKey(keyboard.keys.indexOf("7"));
        keyClick(Qt.Key_Right);
        tryVerify(() => screen.groupAt(1).tileAt(0)?.activeFocus);
        keyClick(Qt.Key_Down);
        tryVerify(() => screen.groupAt(2).tileAt(0)?.activeFocus);
        verifySeen(page, screen.groupAt(2).tileAt(0));
        keyClick(Qt.Key_Down);
        verify(screen.groupAt(2).tileAt(0).activeFocus);
        for (let i = 0; i < 3; ++i) keyClick(Qt.Key_Up);
        verify(screen.groupAt(0).tileAt(0).activeFocus);
        compare(screen.resultsFlickable.contentY, 0);
    }

    function test_before_the_first_word_stands_what_was_played_last() {
        const page = open({ recent: tiles("album", 2), answer: [] }), screen = page.screen;
        compare(screen.groupRepeater.count, 1);
        compare(screen.groupAt(0).title, "Recently played");
        compare(page.model.searched, []);
        type("q");
        compare(screen.groupRepeater.count, 0);
        verify(screen.nothingText.visible);
        compare(screen.nothingText.text, "Nothing in your library matches “q”.");
        keyClick(Qt.Key_Right);
        verify(screen.keyboard.activeFocus);
        keyClick(Qt.Key_Backspace);
        compare(page.model.state, "idle");
        compare(screen.groupRepeater.count, 1);
        verify(!screen.nothingText.visible);
    }

    function test_an_empty_page_has_no_title_over_nothing() {
        const page = open(), screen = page.screen;
        verify(!screen.resultsFlickable.visible && !screen.nothingText.visible && !screen.loadingState.visible && !screen.failureState.visible);
        type("a");
        verify(screen.loadingState.visible);
    }

    function test_a_failure_says_why_and_is_tried_again() {
        const page = open(), screen = page.screen;
        type("a");
        page.model.errorMessage = "The server cannot be reached.";
        page.model.state = "serverUnreachable";
        verify(screen.failureState.visible);
        verify(screen.keyboard.activeFocus);
        for (let i = 0; i < 6; ++i) keyClick(Qt.Key_Right);
        verify(screen.failureState.retryButton.activeFocus);
        keyClick(Qt.Key_Return);
        compare(page.model.retries, 1);
        keyClick(Qt.Key_Left);
        verify(screen.keyboard.activeFocus);
        keyboardBack(page);
    }

    /** The focus never lies on something that has gone. */
    function keyboardBack(page) {
        for (let i = 0; i < 6; ++i) keyClick(Qt.Key_Right);
        page.model.state = "loading";
        tryVerify(() => page.screen.keyboard.activeFocus);
    }

    function test_the_results_that_go_give_the_focus_back_to_the_keys() {
        const page = open({ answer: [group("albums", "album", 3)] }), screen = page.screen;
        type("a");
        screen.focusResults(0);
        tryVerify(() => screen.groupAt(0).tileAt(0).activeFocus);
        page.model.answer = [];
        page.model.search("a");
        tryVerify(() => screen.keyboard.activeFocus);
    }

    function test_back_from_a_result_leads_to_it_and_to_the_words() {
        const stack = createTemporaryObject(stackComponent, testCase.Window.window.contentItem, { width: 1412, height: 972 });
        const model = createTemporaryObject(modelComponent, testCase, { answer: [group("albums", "album", 9)] });
        const screen = stack.push(screenComponent, { searchModel: model });
        type("abba");
        screen.focusResults(0, 4);
        tryVerify(() => screen.groupAt(0).tileAt(4)?.activeFocus);
        stack.push(buttonComponent);
        verify(!screen.visible);
        keyClick(Qt.Key_Escape);
        compare(stack.currentScreen, screen);
        verify(screen.groupAt(0).tileAt(4).activeFocus);
        compare(screen.query, "abba");
    }

    function test_long_words_and_many_results_stay_on_the_canvas_data() {
        return [{ tag: "16:9", size: [1920, 1080] }, { tag: "21:9", size: [2560, 1080] }, { tag: "16:10", size: [1920, 1200] }];
    }

    function test_long_words_and_many_results_stay_on_the_canvas(data) {
        const page = open({ size: data.size, answer: [group("albums", "album", 20)] }), screen = page.screen;
        screen.keyboard.text = "all of the words that somebody can type before the field is full ".repeat(3).slice(0, 120);
        waitForRendering(page);
        const last = screen.keyboard.keyRepeater.itemAt(screen.keyboard.keyCount - 1);
        verify(last.mapToItem(page, 0, last.height).y <= page.height - Theme.safeArea.vertical);
        screen.focusResults(0, 19);
        tryVerify(() => screen.groupAt(0).tileAt(19)?.activeFocus);
        verifySeen(page, screen.groupAt(0).tileAt(19));
    }
}
