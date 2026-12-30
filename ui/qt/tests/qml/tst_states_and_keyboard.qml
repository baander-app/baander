import QtQuick
import QtTest
import Baander.Theme
import Baander.Components

TestCase {
    id: testCase
    name: "StatesAndKeyboard"
    when: windowShown
    width: 1920
    height: 1080

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    Component {
        id: stateComponent

        ListState {
            width: 1280
            height: 720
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

    function test_loading_state_shows_placeholder_rows() {
        const view = create(stateComponent, { state: "loading" });
        verify(view !== null);
        wait(0);

        verify(view.loading);
        verify(view.loadingContent.visible);
        verify(!view.stateContent.visible);
        compare(view.placeholderRepeater.count, 4);
        const placeholder = view.placeholderRepeater.itemAt(0);
        verify(placeholder !== null);
        compare(placeholder.height, Theme.row.listHeight);
        compare(placeholder.width, view.width - 2 * Theme.space.md);
        verify(!view.retryButton.visible);
        verify(!view.actionButton.visible);
    }

    function test_an_empty_library_says_whom_to_ask_and_checks_again() {
        const view = create(stateComponent, { state: "emptyHome" });
        let checks = 0;
        view.retryRequested.connect(() => checks += 1);

        verify(!view.loading && view.stateContent.visible);
        verify(view.messageText.text.includes("Ask the person who runs it"));
        compare(view.retryButton.text, "Check again");
        verify(!view.actionButton.visible);

        view.focusInitial();
        verify(view.retryButton.activeFocus);
        compare(visibleFocusRings(view), 1);
        pressKey(Qt.Key_Return);
        compare(checks, 1);
        wait(50);
        compare(checks, 1, "it does not ask by itself");
    }

    function test_a_page_can_offer_an_action_of_its_own() {
        const view = create(stateComponent, { state: "noResults", actionText: "Countries" });
        let actions = 0;
        view.actionTriggered.connect(() => actions += 1);
        view.focusInitial();
        verify(view.actionButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(actions, 1);
    }

    function test_a_page_of_tiles_loads_with_tiles_in_their_size() {
        const view = create(stateComponent, { state: "loading", tileKind: "poster" });
        const first = view.placeholderRepeater.itemAt(0), second = view.placeholderRepeater.itemAt(1);
        compare(first.width, Theme.tile.posterWidth);
        compare(first.height, Theme.tile.posterHeight);
        compare(second.x - first.x, Theme.tile.posterWidth + Theme.tile.gap);
        compare(second.y, first.y);
    }

    function test_server_unreachable_retries_automatically_and_by_button() {
        const view = create(stateComponent, {
            state: "serverUnreachable",
            retryInterval: 40
        });
        verify(view !== null);
        let retries = 0;
        view.retryRequested.connect(function() { retries += 1; });
        wait(0);

        compare(view.headingText.text, "The server cannot be reached");
        compare(view.messageText.text, "Check the connection. This page tries again by itself.");
        verify(view.retryButton.visible);
        compare(view.retryButton.text, "Try again");
        verify(!view.actionButton.visible);

        wait(130);
        verify(view.retryCount >= 1);
        verify(retries >= 1);

        const before = retries;
        view.focusInitial();
        wait(0);
        verify(view.retryButton.activeFocus);
        compare(activeFocusLeaves(view), 1);
        compare(visibleFocusRings(view), 1);
        pressKey(Qt.Key_Return);
        verify(retries > before);
    }

    function test_row_error_shows_retry() {
        const view = create(stateComponent, { state: "rowError" });
        verify(view !== null);
        wait(0);

        verify(!view.loading);
        compare(view.messageText.text, "This could not be loaded.");
        verify(view.retryButton.visible);
        verify(!view.actionButton.visible);

        view.focusInitial();
        wait(0);
        verify(view.retryButton.activeFocus);
        compare(activeFocusLeaves(view), 1);
        compare(visibleFocusRings(view), 1);
    }

    function test_no_search_results_shows_query() {
        const view = create(stateComponent, {
            state: "noResults",
            query: "abba"
        });
        verify(view !== null);
        wait(0);

        compare(view.headingText.text, "No results found");
        compare(view.messageText.text, "No results for “abba”. Try another search.");
        verify(!view.retryButton.visible);
        verify(!view.actionButton.visible);
    }

    function test_playback_failure_shows_message() {
        const view = create(stateComponent, { state: "playbackFailure" });
        verify(view !== null);
        wait(0);

        compare(view.headingText.text, "This video could not be played");
        compare(view.messageText.text, "Try again, or choose something else.");
        verify(!view.retryButton.visible);
        verify(!view.actionButton.visible);
    }
}
