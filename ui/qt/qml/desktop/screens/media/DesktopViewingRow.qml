import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Continue Watching or Up Next: the member's paged viewing list as cards that play. The number of
 * titles on show is kept with the router's history entry, so Back lists as many again.
 */
Column {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property bool upNext: false
    /** What Continue Watching lists, `movie` or `episode`; Up Next holds episodes only. */
    property string kind: "episode"

    property int wanted: root.rememberedCount()

    readonly property int pageSize: 20
    readonly property alias items: itemsRead.rows
    readonly property bool loading: itemsRead.loading || itemsRead.loadingMore
    readonly property string errorMessage: itemsRead.errorMessage || itemsRead.moreError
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

    function showMore() {
        root.wanted = root.items.length + root.pageSize;
        itemsRead.more();
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        function onLeaving() { root.router.remember(root.title, root.wanted); }
    }

    ClientRead {
        id: itemsRead
        // Beside the row, because a page hides the row while it is empty.
        parent: root.parent
        client: root.client
        name: root.upNext ? "viewing.upNext" : "viewing.continueWatching"
        parameters: root.upNext ? {} : { kind: root.kind }
        onChanged: if (!itemsRead.complete && itemsRead.rows.length < root.wanted) itemsRead.more()
    }

    Connections {
        target: root.controller
        ignoreUnknownSignals: true
        function onPlayerOpenChanged() { if (root.controller.playerOpen !== true) itemsRead.playerClosed(); }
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
                client: root.client
                api: root.api
                controller: root.controller
                auth: root.auth
                router: root.router
                onChanged: itemsRead.refresh()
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
        onClicked: itemsRead.retry()
    }

    DesktopButton {
        id: showMoreButtonItem
        visible: !itemsRead.complete
        text: root.loading ? "Loading…" : "Show more " + root.title
        size: "sm"
        variant: "ghost"
        enabled: !root.loading
        onClicked: root.showMore()
    }
}
