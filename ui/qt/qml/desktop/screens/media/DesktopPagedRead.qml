import QtQuick
import Baander.Desktop.Components

/**
 * A server list that a page shows part by part, kept current by the live session. `load()` shows the loading state
 * and reads the first page, `more()` appends the next one. `refresh()` and a change in one of the `families` read as
 * many pages again as are shown, and keep the rows until the last of them has arrived. The newest read drops the
 * answers of older ones.
 *
 * Declare it as a direct child of the page, as `DesktopLiveReload` asks.
 */
Item {
    id: root
    property var api: null
    property string path: ""
    property var query: ({})
    property int limit: 100
    /** How the endpoint names a page: `page`, `offset` or `cursor`. */
    property string paging: "page"
    /** Reads every page at once. */
    property bool whole: false
    property string failure: "Could not load this view. Try again."
    property string moreFailure: "Could not load more. Try again."

    property var families: []
    /** Set during the page's own writes: it also drops the answer of a read that began before them. */
    property bool held: false

    property var rows: []
    property int total: 0
    property bool loading: false
    property bool loadingMore: false
    property bool complete: true
    property string errorMessage: ""
    property string moreError: ""

    property int pagesShown: 0
    property var nextPosition: null
    property int generation: 0

    readonly property bool empty: !root.loading && root.errorMessage.length === 0 && root.rows.length === 0

    function load() {
        root.loading = true;
        root.errorMessage = "";
        root.rows = [];
        root.complete = true;
        root.fetch(null);
    }

    function retry() { root.load(); }

    function refresh() { root.fetch(null); }

    function more() {
        if (root.complete || root.loading || root.loadingMore) return;
        root.loadingMore = true;
        root.moreError = "";
        root.read({ generation: ++root.generation, rows: root.rows, pages: root.pagesShown,
                    wanted: root.pagesShown + 1, position: root.nextPosition, done: null });
    }

    function fetch(done) {
        const shown = Math.max(1, root.pagesShown + (root.loadingMore ? 1 : 0));
        const first = root.paging === "page" ? { page: 1 } : (root.paging === "offset" ? { offset: 0 } : {});
        root.moreError = "";
        root.read({ generation: ++root.generation, rows: [], pages: 0,
                    wanted: root.whole ? Infinity : (root.loading ? 1 : shown), position: first, done: done });
    }

    /** Puts the new values of a saved item into its row. */
    function merge(item) { helper.updateSaved(root, "rows", item); }

    function read(state) {
        const query = Object.assign({ limit: root.limit }, root.query, state.position);
        helper.get(root.path, query, function(response) {
            if (state.generation !== root.generation) {
                if (state.done) state.done(false);
                return;
            }
            if (!helper.ok(response)) {
                root.fail(response, state.done);
                return;
            }
            const added = helper.arrayOf(helper.payload(response));
            const meta = helper.meta(response);
            const next = Object.assign({}, state, {
                rows: state.rows.concat(added), pages: state.pages + 1,
                position: root.positionAfter(state.position, added.length, meta)
            });
            if (next.position !== null && next.pages < next.wanted) root.read(next);
            else root.show(next, Number(meta.total));
        });
    }

    /** Null after the last page. */
    function positionAfter(position, count, meta) {
        if (root.paging === "page") return position.page < Number(meta.last_page) ? { page: position.page + 1 } : null;
        if (root.paging === "offset") {
            const offset = position.offset + count;
            return count > 0 && offset < Number(meta.total) ? { offset: offset } : null;
        }
        const cursor = meta.next_cursor;
        return meta.has_next_page === true && cursor && cursor !== position.cursor ? { cursor: String(cursor) } : null;
    }

    function show(state, total) {
        if (liveReload.differs(root.rows, state.rows)) root.rows = state.rows;
        root.total = isFinite(total) ? total : state.rows.length;
        root.pagesShown = state.pages;
        root.nextPosition = state.position;
        root.complete = state.position === null;
        root.errorMessage = "";
        root.loading = false;
        root.loadingMore = false;
        if (state.done) state.done(true);
    }

    function fail(response, done) {
        const refused = liveReload.refused(response);
        if (root.loading || refused) {
            root.rows = [];
            root.complete = true;
            root.errorMessage = helper.errorMessage(response, root.failure);
        } else if (root.loadingMore) {
            root.moreError = helper.errorMessage(response, root.moreFailure);
        }
        root.loading = false;
        root.loadingMore = false;
        if (done) done(refused);
    }

    onHeldChanged: {
        if (!root.held || root.loading) return;
        ++root.generation;
        root.loadingMore = false;
    }

    MusicApi {
        id: helper
        api: root.api
    }

    DesktopLiveReload {
        id: liveReload
        families: root.families
        held: root.held
        reload: root.fetch
    }
}
