import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Continue Watching or Up Next: the member's paged viewing list as cards that play. The number of
 * titles on show is kept with the router's history entry, so Back lists as many again.
 */
Column {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property bool upNext: false
    /** What Continue Watching lists, `movie` or `episode`; Up Next holds episodes only. */
    property string kind: "episode"

    property var items: []
    property var nextOffset: null
    property bool loading: false
    property string errorMessage: ""
    property int wanted: root.rememberedCount()
    property int request: 0

    readonly property int pageSize: 20
    readonly property double firstExpiry: root.earliestExpiry()
    readonly property bool failed: root.errorMessage.length > 0
    readonly property string title: root.upNext ? "Up Next" : "Continue Watching"

    readonly property alias repeater: cardRepeater
    readonly property alias messageText: messageLabel
    readonly property alias retryButton: retryButtonItem
    readonly property alias showMoreButton: showMoreButtonItem

    signal addToCollectionRequested(var movie)

    spacing: 10

    function rememberedCount() {
        const count = root.router && typeof root.router.recall === "function" ? root.router.recall(root.title) : 0;
        return Math.max(root.pageSize, Number(count) || 0);
    }

    /** Reads the list from its start, as far as it is on show. */
    function load() {
        root.loading = true;
        root.fetch([], 0, null);
    }

    /** Reads as much again without a loading state. */
    function refresh() { root.fetch([], 0, null); }

    function showMore() {
        root.wanted = root.items.length + root.pageSize;
        root.loading = true;
        root.fetch(root.items, root.nextOffset, null);
    }

    /** Adds pages to `kept` up to the wanted number. A failed live read, which has a `done`, is silent. */
    function fetch(kept, offset, done) {
        const request = ++root.request;
        const query = { offset: offset, limit: root.pageSize };
        if (!root.upNext) query.kind = root.kind;
        helper.get(root.upNext ? "/api/user/up-next" : "/api/user/continue-watching", query, function(response) {
            if (request !== root.request) {
                if (done) done(false);
                return;
            }
            if (!helper.ok(response)) {
                const refused = liveReload.refused(response);
                if (refused) {
                    root.items = [];
                    root.nextOffset = null;
                }
                if (!done || root.loading || refused) root.errorMessage = helper.errorMessage(response, "Try again.");
                root.loading = false;
                if (done) done(refused);
                return;
            }
            const data = helper.payload(response) || {};
            const items = kept.concat(helper.arrayOf(data.items));
            const next = data.nextOffset !== undefined ? data.nextOffset : null;
            if (next !== null && items.length < root.wanted) {
                root.fetch(items, next, done);
                return;
            }
            root.loading = false;
            root.errorMessage = "";
            root.items = items;
            root.nextOffset = next;
            if (done) done(true);
        });
    }

    /** The first time at which one of the titles drops out of the list; 0 without one. */
    function earliestExpiry() {
        const times = root.items.map(item => Date.parse(item.expiresAt)).filter(time => time > 0);
        return times.length > 0 ? Math.min(...times) : 0;
    }

    MusicApi {
        id: helper
        api: root.api
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        function onLeaving() { root.router.remember(root.title, root.wanted); }
    }

    DesktopLiveReload {
        id: liveReload
        // Beside the row, because a page hides the row while it is empty.
        parent: root.parent
        families: ["activity"]
        sampleInterval: 5000
        reload: done => root.fetch([], 0, done)
        onShownChanged: expiryTimer.arm()
    }

    Connections {
        target: root.controller
        ignoreUnknownSignals: true
        function onPlayerOpenChanged() {
            // A live session announces the last position once it is saved, which a read now could miss.
            if (root.controller.playerOpen !== true && !(liveReload.live && liveReload.live.ready)) root.refresh();
        }
    }

    onFirstExpiryChanged: expiryTimer.arm()

    // Armed once per expiry: a clock ahead of the server's would otherwise read without a pause.
    Timer {
        id: expiryTimer
        readonly property int longestMs: 2147483647
        function arm() {
            stop();
            if (root.firstExpiry === 0 || !liveReload.shown) return;
            interval = Math.min(Math.max(root.firstExpiry - Date.now(), 1), longestMs);
            start();
        }
        onTriggered: root.refresh()
    }

    DesktopText {
        text: root.title
        typeRole: DesktopTheme.text.subtitle
        color: DesktopTheme.color.foreground
    }

    Row {
        spacing: 8
        visible: root.loading && root.items.length === 0

        DesktopSpinner { width: 18; height: 18; running: parent.visible }

        DesktopText {
            anchors.verticalCenter: parent.verticalCenter
            text: "Loading " + root.title + "…"
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }
    }

    Flow {
        width: parent.width
        spacing: 14
        visible: root.items.length > 0

        Repeater {
            id: cardRepeater
            model: DesktopRowModel { items: root.items; keyField: "titleId" }
            delegate: DesktopViewingCard {
                item: JSON.parse(model.json)
                resume: !root.upNext
                positionKey: root.title + ":" + item.titleId
                api: root.api
                controller: root.controller
                auth: root.auth
                router: root.router
                onChanged: root.refresh()
                onAddToCollectionRequested: function(movie) { root.addToCollectionRequested(movie); }
            }
        }
    }

    DesktopText {
        id: messageLabel
        width: parent.width
        visible: text.length > 0
        text: {
            if (root.failed) {
                return root.items.length > 0 ? "Unable to refresh " + root.title + ". " + root.errorMessage
                    : "Unable to load " + root.title + ". " + root.errorMessage;
            }
            if (root.loading || root.items.length > 0) return "";
            return root.upNext ? "No episodes up next." : "Nothing to continue yet.";
        }
        typeRole: DesktopTheme.text.bodySm
        color: root.failed ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }

    DesktopButton {
        id: retryButtonItem
        visible: root.failed && root.items.length === 0
        text: "Retry " + root.title
        size: "sm"
        variant: "secondary"
        enabled: !root.loading
        onClicked: root.load()
    }

    DesktopButton {
        id: showMoreButtonItem
        visible: root.nextOffset !== null
        text: root.loading ? "Loading…" : "Show more " + root.title
        size: "sm"
        variant: "ghost"
        enabled: !root.loading
        onClicked: root.showMore()
    }
}
