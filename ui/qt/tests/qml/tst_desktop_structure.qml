import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

/** What a reader finds in the parts of a page, and which texts can be copied. */
TestCase {
    id: testCase
    name: "DesktopStructure"
    when: windowShown
    width: 1024
    height: 768

    ScreenReader { id: reader }

    Component { id: toastHostComponent
        QtObject {
            property var shown: []
            function notify(text, kind) { shown = shown.concat([[kind, text]]); }
        }
    }
    Component { id: pasteComponent; TextEdit {} }
    Component { id: card; DesktopCard { width: 300; title: "Queue" } }
    Component { id: panel; DesktopPanel { width: 300; title: "Queue"; subtitle: "3 tracks" } }
    Component { id: header; DesktopPageHeader { width: 300; title: "Queue" } }
    Component { id: errorText; DesktopErrorText { width: 300; text: "The password is wrong." } }
    Component {
        id: folds
        Column {
            property alias details: details
            property alias timeline: timeline
            width: 600
            MovieDetailsSection { id: details; width: parent.width; movie: ({ originalLanguage: "en" }) }
            MusicBrowseTimeline { id: timeline; width: parent.width; height: 400 }
        }
    }
    Component { id: playlists; MusicPlaylistsPage {} }
    Component { id: playlist; MusicPlaylistDetailPage {} }
    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: seriesCard; DesktopSeriesCard { series: ({ publicId: "s1", name: "Night Signal" }) } }
    Component { id: watchedMenu; DesktopWatchedMenu { kind: "series"; publicId: ""; title: "Night Signal" } }
    Component { id: songMenu; Item { property alias menu: menu; width: 400; height: 400; DesktopItemContextMenu { id: menu } } }
    Component { id: movieMenu; Item { property alias menu: menu; width: 400; height: 400; DesktopVideoMenu { id: menu; item: ({ publicId: "m1", title: "Night Signal", watched: false }) } } }
    Component { id: lyricsDialog; MusicLyricsDialog {} }
    Component { id: listColumns; MusicListColumns { availableWidth: 900 } }
    Component { id: listHeader; MusicListHeader { width: 900 } }
    Component { id: listRow; MusicListRow { width: 900 } }
    Component { id: errorState; DesktopErrorState { width: 300; title: "Lyrics unavailable"; message: "No connection." } }

    property var toasts: null

    function init() {
        toasts = createTemporaryObject(toastHostComponent, testCase);
        DesktopToasts.host = toasts;
    }

    function cleanup() { DesktopToasts.host = null; }

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function focused() { return testCase.Window.window.activeFocusItem; }

    function pasted() {
        const target = createTemporaryObject(pasteComponent, testCase);
        target.paste();
        return target.text;
    }

    function headingsIn(item) {
        const heard = reader.read(item);
        const own = heard.role === "Heading" ? [heard.name] : [];
        return own.concat(...Array.from(item.children).map(child => testCase.headingsIn(child)));
    }

    function test_the_title_of_a_part_is_a_heading_data() {
        return [{ tag: "card", component: card }, { tag: "panel", component: panel }, { tag: "page", component: header }];
    }

    function test_the_title_of_a_part_is_a_heading(data) {
        compare(headingsIn(create(data.component)), ["Queue"]);
    }

    function test_a_right_click_copies_a_message_data() {
        return [
            { tag: "line", component: errorText, message: "The password is wrong." },
            { tag: "state", component: errorState, message: "Lyrics unavailable. No connection." }
        ];
    }

    function test_a_right_click_copies_a_message(data) {
        const item = create(data.component);
        mouseClick(item, 20, item.height / 2, Qt.RightButton);
        tryVerify(() => reader.read(focused()).name === "Copy message");
        keyClick(Qt.Key_Return);
        tryVerify(() => toasts.shown.length === 1);
        compare(toasts.shown[0], ["success", "Copied to the clipboard."]);
        compare(pasted(), data.message);
    }

    function test_a_line_that_is_no_error_has_no_menu() {
        const line = create(errorText, { failed: false, text: "Saving…" });
        mouseClick(line, 20, line.height / 2, Qt.RightButton);
        wait(50);
        verify(reader.read(focused()).name !== "Copy message");
    }

    function test_the_menu_key_copies_the_message_of_a_failed_read() {
        const state = create(errorState);
        state.retryButton.forceActiveFocus();
        keyClick(Qt.Key_Menu);
        tryVerify(() => reader.read(focused()).name === "Copy message");
        keyClick(Qt.Key_Return);
        tryVerify(() => pasted() === "Lyrics unavailable. No connection.");
        tryCompare(state.retryButton, "activeFocus", true);
    }

    function connect(routes) {
        const server = createTemporaryObject(serverComponent, testCase);
        server.routes = routes;
        const client = createTemporaryObject(clientComponent, testCase, { server: server });
        tryCompare(client, "current", true);
        return client;
    }

    function test_a_button_that_folds_a_part_out_says_whether_it_is_open() {
        const parts = create(folds);
        const toggle = parts.details.toggleButton;
        verify(reader.read(toggle).states.indexOf("expanded") >= 0);
        toggle.activate();
        const states = reader.read(toggle).states;
        verify(states.indexOf("expandable") >= 0 && states.indexOf("expanded") < 0, states);
    }

    // The menus with the title

    /** Moves to the last entries of the open menu until a reader hears `name`, and presses it. */
    function choose(name) {
        tryVerify(() => reader.read(focused()).role === "MenuItem");
        for (let i = 0; i < 20 && reader.read(focused()).name !== name; ++i) keyClick(Qt.Key_Up);
        compare(reader.read(focused()).name, name);
        keyClick(Qt.Key_Return);
    }

    function test_menus_copy_the_title_data() {
        return [
            { tag: "song", entry: "Copy Title", open: () => create(songMenu).menu.openFor(5, 5, "song", { publicId: "s", title: "Night Signal" }) },
            { tag: "album", entry: "Copy Title", open: () => create(songMenu).menu.openFor(5, 5, "album", { publicId: "a", title: "Night Signal" }) },
            { tag: "artist", entry: "Copy Title", open: () => create(songMenu).menu.openFor(5, 5, "artist", { publicId: "b", name: "Night Signal" }) },
            { tag: "movie", entry: "Copy title", open: () => { const item = create(movieMenu); item.menu.openAt(item, 5, 5); } },
            { tag: "series card", entry: "Copy title", open: () => { create(seriesCard).forceActiveFocus(); keyClick(Qt.Key_Menu); } },
            { tag: "series without episodes", entry: "Copy title", open: () => { const menu = create(watchedMenu); menu.openAt(menu, 5, 5); } }
        ];
    }

    function test_menus_copy_the_title(data) {
        data.open();
        choose(data.entry);
        tryVerify(() => toasts.shown.length > 0 && toasts.shown[toasts.shown.length - 1][1] === "Copied to the clipboard.");
        compare(pasted(), "Night Signal");
    }

    function test_a_right_click_on_a_series_card_does_not_open_the_series() {
        const card = create(seriesCard);
        let opened = 0;
        card.openRequested.connect(() => opened += 1);
        mouseClick(card, 40, 40, Qt.RightButton);
        tryVerify(() => reader.read(focused()).name === "Copy title");
        compare(opened, 0);
        keyClick(Qt.Key_Escape);
        tryVerify(() => reader.read(focused()).name !== "Copy title");
        mouseClick(card, 40, 40);
        compare(opened, 1);
    }

    function test_a_playlist_copies_its_name_from_the_list_and_from_its_page() {
        const client = connect({
            "/api/playlists/": [{ publicId: "p1", name: "Night Signal", ownerPublicId: "me", songCount: 0 }],
            "/api/playlists/p1": { publicId: "p1", name: "Night Signal", ownerPublicId: "me", songs: [] }
        });
        const list = create(playlists, { client: client });
        tryVerify(() => findChild(list, "musicPlaylistRow-0"));
        const row = findChild(list, "musicPlaylistRow-0");
        row.forceActiveFocus();
        keyClick(Qt.Key_Menu);
        choose("Copy title");
        tryVerify(() => pasted() === "Night Signal");
        list.visible = false;

        const page = create(playlist, { client: client, params: { publicId: "p1" } });
        tryCompare(page, "state", "ready");
        const title = findChild(page, "pageTitle");
        mouseClick(title, 5, 5, Qt.RightButton);
        choose("Copy title");
        tryVerify(() => toasts.shown.length === 2);
    }

    // The table of songs

    function test_a_song_row_and_the_header_tell_what_the_table_shows() {
        const columns = create(listColumns);
        const head = create(listHeader, { layout: columns, sortField: "title", sortDirection: "desc" });
        const cell = id => findChild(head, "musicListHeader-" + id);
        compare(reader.read(cell("title")).role, "ColumnHeader");
        compare(reader.read(cell("title")).description, "Sorted descending");
        compare(reader.read(cell("artist")).description, "");
        const song = create(listRow, { layout: columns, song: { publicId: "s", title: "Blue", artistName: "Ada", albumName: "Sky", year: 1971, lengthText: "3:41" } });
        compare(reader.read(song).name, "Blue, Ada, Sky, 1971, 3:41");
        columns.toggle("#");
        columns.toggle("year");
        compare(reader.read(song).name, "Blue, Ada, Sky, 3:41");
    }

    // Long texts

    function test_long_lyrics_are_a_tab_stop_that_scrolls() {
        const dialog = create(lyricsDialog, { client: connect({ "/api/songs/song-1/lyrics": { plainLyrics: Array(80).fill("You can dance").join("\n") } }) });
        dialog.openFor({ publicId: "song-1", title: "Blue" });
        tryCompare(dialog, "state", "ready");
        dialog.closeButton.forceActiveFocus();
        tryVerify(() => {
            dialog.closeButton.forceActiveFocus();
            keyClick(Qt.Key_Tab);
            return reader.read(focused()).name.startsWith("You can dance");
        });
        compare(reader.read(focused()).role, "StaticText");
        const area = focused();
        keyClick(Qt.Key_Down);
        verify(area.flickableItem.contentY > 0);
        verify(findChild(area, "focusRing").visible);
        dialog.close();
    }
}
