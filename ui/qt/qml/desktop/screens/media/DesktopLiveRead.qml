import QtQuick
import Baander.Desktop.Components

/**
 * One server read of a page, kept current by the live session. `load()` shows the loading state.
 * `refresh()` and a change in one of the `families` keep what is shown until the answer arrives,
 * and also when the read fails. The newest read drops the answers of older ones.
 *
 * Declare it as a direct child of the page, as `DesktopLiveReload` asks.
 */
Item {
    id: root
    property var api: null
    /** Empty while there is nothing to read. */
    property string path: ""
    /** Parameters besides the page. Assign them when they apply, so a draft stays out of later reads. */
    property var query: ({})
    /** Rows per page; 0 for an answer without pages. */
    property int limit: 0
    property int page: 1
    /** The rows of an answer that holds more than its rows. */
    property var rowsOf: value => value
    property string failure: "Could not load this view. Try again."

    property var families: []
    property int sampleInterval: 0
    /** Set during the page's own writes: it also drops the answer of a read that began before them. */
    property bool held: false
    /** The controller whose player leaves new positions behind in this data. */
    property var player: null

    property var value: null
    property var meta: ({})
    property bool loading: false
    property string errorMessage: ""
    /** The title is gone, or this account may not see it. */
    property bool notFound: false
    /** This account may not read it. */
    property bool denied: false
    property int generation: 0

    readonly property var rows: helper.arrayOf(root.rowsOf(root.value))
    readonly property int lastPage: root.lastPageOf(root.meta)
    readonly property int currentPage: Number(root.meta.current_page) || root.page

    /** There is another value, and every binding on it is up to date. */
    signal changed()

    function lastPageOf(meta) { return Math.max(1, Number(meta.last_page) || 1); }

    function load() {
        root.loading = true;
        root.errorMessage = "";
        root.notFound = false;
        root.denied = false;
        root.fetch(null);
    }

    function retry() { root.load(); }

    function refresh() { root.fetch(null); }

    /** Takes over an answer, also that of the page's own write. */
    function show(value, meta) {
        if (liveReload.differs(root.meta, meta)) root.meta = meta;
        if (!liveReload.differs(root.value, value)) return;
        root.value = value;
        root.changed();
    }

    /** Puts the new values of a saved item into its row of an answer that is a list. */
    function merge(item) {
        if (root.value !== null) root.show(helper.withSaved(root.value, item), root.meta);
    }

    function fetch(done) {
        const generation = ++root.generation;
        if (root.path.length === 0 || !helper.available) {
            root.show(null, {});
            root.loading = false;
            if (done) done(true);
            return;
        }
        const pages = root.limit > 0 ? { page: root.page, limit: root.limit } : {};
        helper.get(root.path, Object.assign(pages, root.query), function(response) {
            if (generation !== root.generation) {
                if (done) done(false);
                return;
            }
            const answered = helper.ok(response);
            const refused = liveReload.refused(response);
            if (!answered && !refused && !root.loading) {
                if (done) done(false);
                return;
            }
            const value = helper.payload(response);
            const meta = helper.meta(response);
            if (root.page > root.lastPageOf(meta) && answered && root.limit > 0
                    && helper.arrayOf(root.rowsOf(value)).length === 0) {
                // The last title of the shown page is gone, and with it the page.
                root.page = root.lastPageOf(meta);
                root.fetch(done);
                return;
            }
            root.show(value, meta);
            if (meta.current_page !== undefined) root.page = Number(meta.current_page);
            root.notFound = !!response && response.status === 404;
            root.denied = !!response && response.status === 403;
            root.errorMessage = answered ? "" : helper.errorMessage(response, root.failure);
            root.loading = false;
            if (done) done(answered || refused);
        });
    }

    onHeldChanged: if (root.held && !root.loading) ++root.generation

    MusicApi {
        id: helper
        api: root.api
    }

    DesktopLiveReload {
        id: liveReload
        families: root.families
        sampleInterval: root.sampleInterval
        held: root.held
        reload: done => root.fetch(done)
    }

    Connections {
        target: root.player
        ignoreUnknownSignals: true
        function onPlayerOpenChanged() {
            // A live session announces the last position once it is saved, which a read now could miss.
            if (root.player.playerOpen !== true && !(liveReload.live && liveReload.live.ready)) root.refresh();
        }
    }
}
