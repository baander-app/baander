import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Member's favorite movies (`GET /api/user/movies/loved`) with paging and card actions. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "movies.favorites"
    property bool selfNavigating: false
    property string title: "Favorites"

    readonly property alias movies: pageRead.rows
    readonly property alias loading: pageRead.loading
    readonly property alias errorMessage: pageRead.errorMessage
    property alias page: pageRead.page

    readonly property alias totalPages: pageRead.lastPage
    readonly property alias currentPage: pageRead.currentPage
    readonly property bool empty: !root.loading && root.errorMessage.length === 0 && root.movies.length === 0

    readonly property alias stateView: stateViewItem
    readonly property alias gridRepeater: gridRepeaterItem
    readonly property alias previousButton: previousButtonItem
    readonly property alias nextButton: nextButtonItem
    readonly property alias addDialog: addDialogItem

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
        root.page = target;
        root.navigate("/movies/favorites" + (target > 1 ? "?page=" + target : ""));
        pageRead.load();
    }

    Component.onCompleted: root.load()

    DesktopLiveRead {
        id: pageRead
        api: root.api
        path: "/api/user/movies/loved"
        limit: 24
        families: ["activity"]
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

            RowLayout {
                width: parent.width
                spacing: 10

                DesktopText {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    Layout.alignment: Qt.AlignVCenter
                    text: "Favorites"
                    typeRole: DesktopTheme.text.hero
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }

                DesktopButton {
                    objectName: "moviesFavoritesBrowse"
                    Layout.alignment: Qt.AlignVCenter
                    text: "Browse all movies"
                    variant: "link"
                    size: "sm"
                    onClicked: root.navigate("/movies/browse")
                }
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.empty
                emptyTitle: "No favorites yet"
                emptyDescription: "Favorite a movie from its menu to find it here."
                loadingText: "Loading favorites…"
                onRetryRequested: pageRead.load()
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: !root.loading && root.errorMessage.length === 0

                Repeater {
                    id: gridRepeaterItem
                    model: DesktopRowModel { items: root.movies }
                    delegate: DesktopMovieCard {
                        movie: JSON.parse(model.json)
                        api: root.api
                        controller: root.controller
                        router: root.router
                        auth: root.auth
                        onChanged: pageRead.refresh()
                        onAddToCollectionRequested: function(movie) {
                            addDialog.openFor(movie.publicId, movie.title);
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
                    variant: "outline"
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
                    variant: "outline"
                    size: "sm"
                    enabled: root.currentPage < root.totalPages
                    onClicked: root.setPage(root.currentPage + 1)
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    DesktopAddToCollectionDialog {
        id: addDialogItem
        api: root.api
        onCreateCollectionRequested: root.navigate("/movies/collections")
    }
}
