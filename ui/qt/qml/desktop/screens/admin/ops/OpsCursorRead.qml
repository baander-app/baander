import QtQuick
import Baander.Desktop.Components

/**
 * A list that the server gives in cursor pages, as `{ items, nextCursor, hasNextPage }`, kept current by the live
 * session: a change reads as many pages again as are shown, so the list neither shrinks nor loses its place. The
 * newest read drops the answers of older ones.
 *
 * Declare it as a direct child of the page, as `DesktopLiveReload` asks.
 */
Item {
    id: root
    property var api: null
    property string path: ""
    property var query: ({})
    property int limit: 50
    property string failure: "Could not load this list. Try again."

    property var families: []
    property bool held: false

    property var rows: []
    /** The first page, for what it says besides its rows. */
    property var first: null
    property int pages: 0
    property string cursor: ""
    readonly property bool hasMore: root.cursor.length > 0
    property bool loading: false
    property bool loadingMore: false
    property string errorMessage: ""
    property string moreError: ""
    /** The last refresh failed; the rows are those of the read before it. */
    property bool stale: false
    property int generation: 0

    function load() {
        root.rows = [];
        root.first = null;
        root.pages = 0;
        root.cursor = "";
        root.errorMessage = "";
        root.loading = true;
        root.refresh();
    }

    function refresh() { root.fetch(null); }

    function fetch(done) {
        root.moreError = "";
        root.loadingMore = false;
        root.read(++root.generation, "", Math.max(1, root.pages), [], null, done);
    }

    function loadMore() {
        if (root.loadingMore || !root.hasMore) return;
        root.loadingMore = true;
        root.moreError = "";
        root.read(++root.generation, root.cursor, 1, root.rows, root.first, null);
    }

    /** Appends up to `left` pages from `cursor` to `rows`, then shows them together. */
    function read(generation, cursor, left, rows, first, done) {
        const place = cursor.length > 0 ? { cursor: cursor } : {};
        helper.get(root.path, Object.assign({ limit: root.limit }, root.query, place), response => {
            if (generation !== root.generation) {
                if (done) done(false);
                return;
            }
            const page = helper.ok(response) ? helper.payload(response) : null;
            if (page === null) {
                if (root.loadingMore) root.moreError = helper.errorMessage(response, root.failure);
                else if (root.loading) root.errorMessage = helper.errorMessage(response, root.failure);
                else root.stale = true;
                root.loading = false;
                root.loadingMore = false;
                if (done) done(false);
                return;
            }
            const all = rows.concat(helper.arrayOf(page.items));
            const more = page.hasNextPage === true || page.has_next_page === true;
            const next = more ? String(page.nextCursor || page.next_cursor || "") : "";
            const top = first || page;
            if (next.length > 0 && left > 1) {
                root.read(generation, next, left - 1, all, top, done);
                return;
            }
            root.pages = Math.max(1, Math.ceil(all.length / root.limit));
            root.rows = all;
            root.first = top;
            root.cursor = next;
            root.stale = false;
            root.loading = false;
            root.loadingMore = false;
            if (done) done(true);
        });
    }

    MusicApi { id: helper; api: root.api }

    DesktopLiveReload {
        families: root.families
        held: root.held || root.loading || root.loadingMore
        reload: done => root.fetch(done)
    }
}
