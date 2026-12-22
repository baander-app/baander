import QtQuick
import Baander.Desktop.Components

/**
 * The stations that match a filter, read a page at a time, or those with the given public IDs. A new filter shows
 * the loading state; new IDs and a change on the server keep the shown rows until the answer arrives.
 *
 * Declare it as a direct child of the page, as `DesktopLiveReload` asks.
 */
Item {
    id: root
    property var api: null
    /** `country` and `q`, or null while there is nothing to read. */
    property var filter: null
    /** Public IDs in the order of the rows, in place of a filter; IDs the server does not know are left out. */
    property var ids: null

    property var rows: []
    property bool loading: false
    property bool loadingMore: false
    property bool complete: true
    property string errorMessage: ""
    property int generation: 0

    readonly property int pageLimit: 200
    readonly property int idsPerRequest: 100

    onFilterChanged: Qt.callLater(root.load)
    onIdsChanged: {
        if (root.ids === null) return;
        root.loading = root.rows.length === 0;
        Qt.callLater(root.fetch, null);
    }

    function load() {
        root.loading = true;
        root.errorMessage = "";
        root.complete = true;
        root.rows = [];
        root.fetch(null);
    }

    /** Reads the next page of the filter. */
    function more() {
        if (root.complete || root.loading || root.loadingMore) return;
        root.loadingMore = true;
        root.fetchPages(++root.generation, root.rows, root.rows.length + root.pageLimit, null);
    }

    /** Reads again as many stations as are shown. */
    function fetch(done) {
        const generation = ++root.generation;
        root.loadingMore = false;
        if (root.ids !== null) root.fetchIds(generation, root.ids, 0, [], done);
        else if (root.filter !== null) root.fetchPages(generation, [], Math.max(root.pageLimit, root.rows.length), done);
        else root.show([], true, done);
    }

    function fetchPages(generation, read, wanted, done) {
        const query = Object.assign({ limit: root.pageLimit, offset: read.length }, root.filter);
        root.request(generation, query, done, function(rows, meta) {
            const stations = read.concat(rows);
            const complete = rows.length === 0 || stations.length >= Number(meta.total);
            if (complete || stations.length >= wanted) root.show(stations, complete, done);
            else root.fetchPages(generation, stations, wanted, done);
        });
    }

    function fetchIds(generation, ids, start, read, done) {
        if (start >= ids.length) {
            root.show(ids.map(id => read.find(station => station.publicId === id)).filter(station => station), true, done);
            return;
        }
        const chunk = ids.slice(start, start + root.idsPerRequest);
        const query = { publicIds: chunk.join(","), limit: chunk.length, offset: 0 };
        root.request(generation, query, done, function(rows) {
            root.fetchIds(generation, ids, start + chunk.length, read.concat(rows), done);
        });
    }

    function request(generation, query, done, answered) {
        helper.get("/api/radio/stations", query, function(response) {
            if (generation !== root.generation) {
                if (done) done(false);
                return;
            }
            if (helper.ok(response)) {
                answered(helper.arrayOf(helper.payload(response)), helper.meta(response));
                return;
            }
            if (root.loading) root.errorMessage = helper.errorMessage(response, "The stations could not be loaded.");
            root.loading = false;
            root.loadingMore = false;
            if (done) done(false);
        });
    }

    function show(rows, complete, done) {
        if (liveReload.differs(root.rows, rows)) root.rows = rows;
        root.complete = complete;
        root.errorMessage = "";
        root.loading = false;
        root.loadingMore = false;
        if (done) done(true);
    }

    MusicApi {
        id: helper
        api: root.api
    }

    DesktopLiveReload {
        id: liveReload
        families: ["radio"]
        reload: root.fetch
    }
}
