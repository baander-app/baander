import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens

/** The duplicate notice of the album page and the dialog that merges two albums. */
TestCase {
    id: testCase
    name: "DesktopAlbumDuplicates"
    when: windowShown
    width: 1200
    height: 800

    Component {
        id: apiComponent
        QtObject {
            id: api
            property var routes: ({})
            property var requests: []
            function send(method, path, body, query, callback) {
                const key = method + " " + path;
                api.requests = api.requests.concat([{ key: key, body: body }]);
                callback(api.routes[key] || testCase.failure(404, "No route for " + key));
            }
            function sent(key) { return api.requests.filter(request => request.key === key); }
            function get(path, callback) { api.send("GET", path, null, {}, callback); }
            function getWithQuery(path, query, callback) { api.send("GET", path, null, query, callback); }
            function post(path, body, callback) { api.send("POST", path, body, {}, callback); }
        }
    }
    Component { id: authComponent; QtObject { property bool isAdmin: true } }
    Component { id: routerComponent; QtObject { property var replaced: []; function replace(path) { replaced = replaced.concat([path]); } } }
    Component { id: toastHostComponent; QtObject { property var shown: []; function notify(text, kind) { shown = shown.concat([[kind, text]]); } } }
    Component { id: pageComponent; MusicAlbumDetailPage {} }

    readonly property string merge: "POST /api/albums/merge"
    readonly property string duplicates: "GET /api/albums/album-1/duplicates"

    function ok(data) { return { ok: true, status: 200, data: { data: data }, error: "", errorCode: "" }; }
    function failure(status, error) { return { ok: false, status: status, data: null, error: error, errorCode: "" }; }
    function album(id, title, year) { return { publicId: id, title: title, year: year, label: "Polar", artists: [{ name: "ABBA" }], songs: [] }; }

    function openPage(options) {
        const extra = options || ({});
        const albums = [album("album-2", "Gold (Deluxe)", 2001), album("album-1", "Gold", 1992), album("album-3", "Gold (Live)", 2014)];
        const f = {
            api: createTemporaryObject(apiComponent, testCase),
            auth: createTemporaryObject(authComponent, testCase, { isAdmin: extra.isAdmin !== false }),
            router: createTemporaryObject(routerComponent, testCase),
            toasts: createTemporaryObject(toastHostComponent, testCase)
        };
        f.api.routes = Object.assign({
            "GET /api/albums/album-1": ok(albums[1]),
            "GET /api/user/albums/loved/state": ok({ "album-1": false }),
            [duplicates]: ok([{ albumIds: ["album-1", "album-2"], confidence: 0.9, albumCount: 2, albums: albums.slice(0, 2) },
                              { albumIds: ["album-1", "album-3"], confidence: 0.8, albumCount: 2, albums: albums.slice(1) }]),
            [merge]: ok({ publicId: "album-1" })
        }, extra.routes || {});
        DesktopToasts.host = f.toasts;
        f.page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem,
                                       { api: f.api, auth: f.auth, router: f.router, params: { publicId: "album-1" } });
        tryVerify(() => f.page.read.value !== null);
        f.notice = findChild(f.page, "musicDuplicateNotice");
        if (f.auth.isAdmin) tryVerify(() => f.notice.read.generation > 0 && !f.notice.read.loading);
        return f;
    }

    Component {
        id: liveComponent
        QtObject {
            property bool ready: true
            property var families: ["catalog"]
            signal changed(var families)
        }
    }

    function findReload(read) {
        return Array.from(read.children).find(child => child.newerAvailable !== undefined);
    }

    function openMerge(f) {
        findChild(f.notice, "musicDuplicateReview").activate();
        tryCompare(f.notice.mergeDialog, "opened", true);
        return f.notice.mergeDialog;
    }

    function cleanup() { DesktopToasts.host = null; }

    function test_the_notice_counts_the_other_albums_and_can_be_dismissed() {
        const f = openPage();
        verify(f.notice.shown);
        compare(f.notice.text, "2 potential duplicates found for this album. Review and merge if needed.");
        findChild(f.notice, "musicDuplicateDismiss").activate();
        verify(!f.notice.shown);
    }

    function test_the_notice_follows_the_library() {
        const f = openPage({ routes: { [duplicates]: ok([]) } });
        compare(f.notice.height, 0);
        const reload = findReload(f.notice.read);
        reload.live = createTemporaryObject(liveComponent, testCase);
        f.api.routes = Object.assign({}, f.api.routes, {
            [duplicates]: ok([{ albums: [{ publicId: "album-1", title: "Gold" }, { publicId: "album-2", title: "Gold" }] }])
        });
        reload.live.changed(["catalog"]);
        tryVerify(() => f.notice.shown);
        verify(f.notice.height > 0);
    }

    function test_nothing_shows_without_duplicates_or_when_the_read_fails_data() {
        return [{ tag: "none", answer: ok([]) }, { tag: "failed", answer: failure(500, "No") }];
    }

    function test_nothing_shows_without_duplicates_or_when_the_read_fails(data) {
        const f = openPage({ routes: { [duplicates]: data.answer } });
        verify(!f.notice.shown);
        compare(f.toasts.shown, []);
    }

    function test_a_member_neither_sees_nor_reads_duplicates() {
        const f = openPage({ isAdmin: false });
        verify(!f.notice.shown);
        compare(f.api.sent(duplicates).length, 0);
    }

    function test_keeping_this_album_merges_the_other_and_reads_the_page_again() {
        const f = openPage();
        const dialog = openMerge(f);
        verify(!dialog.confirmButton.enabled);
        const row = findChild(dialog.contentItem, "mergeAlbum-album-2");
        compare(row.subtitle, "2001 · ABBA · Polar");
        const height = dialog.height;
        findChild(dialog.contentItem, "mergeAlbum-album-1").activate();
        compare(dialog.targetId, "album-1");
        // The dialog grows with the line that names the outcome.
        tryVerify(() => dialog.height > height);
        compare(dialog.height, dialog.bodyColumn.implicitHeight + 40);
        compare(dialog.outcome, "“Gold (Deluxe)” is merged into “Gold” and then deleted. The other albums stay as they are.");
        dialog.confirmButton.activate();
        compare(f.api.sent(merge)[0].body, { targetPublicId: "album-1", sourcePublicId: "album-2" });
        compare(f.toasts.shown, [["success", "The albums have been merged."]]);
        compare(f.api.sent("GET /api/albums/album-1").length, 2);
        compare(f.api.sent(duplicates).length, 2);
        compare(f.router.replaced, []);
    }

    function test_keeping_the_other_album_opens_it() {
        const f = openPage();
        const dialog = openMerge(f);
        dialog.targetId = "album-3";
        dialog.confirmButton.activate();
        compare(f.api.sent(merge)[0].body, { targetPublicId: "album-3", sourcePublicId: "album-1" });
        compare(f.router.replaced, ["/music/albums/album-3"]);
    }

    function test_a_refused_merge_stays_open_with_the_reason() {
        const f = openPage({ routes: { [merge]: failure(409, "The albums changed meanwhile") } });
        const dialog = openMerge(f);
        dialog.targetId = "album-1";
        dialog.confirmButton.activate();
        tryCompare(dialog, "opened", true);
        compare(dialog.errorText, "The albums changed meanwhile");
        compare(dialog.targetId, "album-1");
        dialog.close();
    }
}
