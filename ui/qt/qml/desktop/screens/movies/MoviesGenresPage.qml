import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Movie genres browser with counts and paging from `GET /api/movies/genres`. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "movies.genres"
    property bool selfNavigating: false
    property string title: "Movie genres"

    readonly property alias genres: pageRead.rows
    readonly property alias loading: pageRead.loading
    readonly property alias errorMessage: pageRead.errorMessage
    property alias page: pageRead.page

    readonly property alias totalPages: pageRead.lastPage
    readonly property alias currentPage: pageRead.currentPage
    readonly property bool empty: !root.loading && root.errorMessage.length === 0 && root.genres.length === 0

    readonly property alias stateView: stateViewItem
    readonly property alias repeater: repeaterItem
    readonly property alias previousButton: previousButtonItem
    readonly property alias nextButton: nextButtonItem

    focus: false
    activeFocusOnTab: true
    anchors.fill: parent

    function param(name) {
        if (!root.params || root.params[name] === undefined) return "";
        return String(root.params[name]);
    }

    function focusInitial() { root.forceActiveFocus(); }

    function queryParam(name, fallback) {
        const source = root.router && root.router.query ? root.router.query : root.params;
        if (source && source[name] !== undefined && source[name] !== null) return String(source[name]);
        return fallback;
    }

    function navigate(path) {
        if (!root.router || typeof root.router.navigate !== "function") return;
        root.selfNavigating = true;
        try { root.router.navigate(path); } finally { root.selfNavigating = false; }
    }

    function load() {
        root.page = Math.max(1, Number(root.queryParam("page", "1")) || 1);
        pageRead.load();
    }

    function setPage(nextPage) {
        const target = Math.max(1, Math.min(root.totalPages, Number(nextPage) || 1));
        if (target === root.currentPage && root.genres.length > 0) return;
        const path = target > 1 ? "/movies/genres?page=" + target : "/movies/genres";
        root.page = target;
        root.navigate(path);
        pageRead.load();
    }

    function openGenre(genre) {
        if (!genre) return;
        root.navigate("/movies/browse?genre=" + encodeURIComponent(String(genre.slug || "")));
    }

    Component.onCompleted: root.load()

    DesktopLiveRead {
        id: pageRead
        api: root.api
        path: "/api/movies/genres"
        limit: 50
        failure: "Could not load movie genres. Try again."
        families: ["catalog"]
    }

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() { if (root.selfNavigating) return; root.load(); }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !root.loading

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 16

            DesktopText {
                text: "Movie genres"
                typeRole: DesktopTheme.text.hero
                color: DesktopTheme.color.foreground
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.empty
                emptyTitle: "No movie genres yet."
                loadingText: "Loading movie genres…"
                onRetryRequested: pageRead.load()
            }

            Flow {
                width: parent.width
                spacing: 14

                Repeater {
                    id: repeaterItem
                    model: DesktopRowModel { items: root.genres; keyField: "slug" }
                    delegate: DesktopTile {
                        id: genreTile
                        readonly property var genre: JSON.parse(model.json)
                        readonly property int movieCount: Number(genre.count) || 0
                        width: 210
                        height: 108
                        positionKey: genre.slug
                        onActivated: root.openGenre(genre)

                        Column {
                            anchors.fill: parent
                            anchors.margins: 16
                            spacing: 6

                            DesktopText {
                                width: parent.width
                                text: String(genreTile.genre.name || genreTile.genre.slug)
                                typeRole: DesktopTheme.text.title
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }

                            DesktopText {
                                width: parent.width
                                text: genreTile.movieCount + (genreTile.movieCount === 1 ? " movie" : " movies")
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }
                        }
                    }
                }
            }

            Row {
                width: parent.width
                spacing: 10
                visible: root.totalPages > 1 && !root.loading

                DesktopButton {
                    id: previousButtonItem
                    text: "Previous"
                    variant: "ghost"
                    size: "sm"
                    enabled: root.currentPage > 1
                    onClicked: root.setPage(root.currentPage - 1)
                }

                DesktopText {
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.currentPage + " / " + root.totalPages
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopButton {
                    id: nextButtonItem
                    text: "Next"
                    variant: "ghost"
                    size: "sm"
                    enabled: root.currentPage < root.totalPages
                    onClicked: root.setPage(root.currentPage + 1)
                }
            }

            Item { width: 1; height: 24 }
        }
    }
}
