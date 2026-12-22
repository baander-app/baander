import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Director profile and filmography from the movie director endpoints. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "movies.director"
    property bool selfNavigating: false
    property string title: "Director"

    readonly property alias director: directorRead.value
    readonly property alias movies: moviesRead.rows
    readonly property alias loading: directorRead.loading
    readonly property alias moviesLoading: moviesRead.loading
    readonly property bool notFound: directorRead.notFound || moviesRead.notFound
    readonly property string errorMessage: root.notFound ? "" : directorRead.errorMessage || moviesRead.errorMessage
    property alias page: moviesRead.page
    property string queryText: ""

    readonly property string directorId: root.param("publicId")
    readonly property alias totalPages: moviesRead.lastPage
    readonly property alias currentPage: moviesRead.currentPage
    readonly property bool empty: !root.loading && !root.moviesLoading && root.errorMessage.length === 0
        && !root.notFound && root.movies.length === 0
    readonly property string displayTitle: root.notFound ? "Director not found"
        : (root.director && root.director.name ? String(root.director.name) : "Director")
    readonly property string countText: {
        if (!root.director || root.director.movieCount === undefined || root.director.movieCount === null) return "";
        const count = Number(root.director.movieCount) || 0;
        return count + (count === 1 ? " movie" : " movies");
    }
    readonly property string emptyText: root.notFound ? "This director is unavailable."
        : (root.queryText.length > 0 ? "No movies found." : "No movies available.")

    readonly property alias stateView: stateViewItem
    readonly property alias searchField: searchFieldItem
    readonly property alias gridRepeater: gridRepeaterItem
    readonly property alias previousButton: previousButtonItem
    readonly property alias nextButton: nextButtonItem
    readonly property alias profileLink: profileLinkItem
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

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

    function navigate(path) {
        if (!root.router || typeof root.router.navigate !== "function") return;
        root.selfNavigating = true;
        try { root.router.navigate(path); } finally { root.selfNavigating = false; }
    }

    function load() {
        root.queryText = root.queryParam("q", "");
        root.page = Math.max(1, Number(root.queryParam("page", "1")) || 1);
        if (root.searchField) root.searchField.text = root.queryText;
        root.reloadBoth();
    }

    function applySearch() {
        root.queryText = root.searchField.text.trim();
        root.page = 1;
        root.navigate(root.buildPath());
        moviesRead.load();
    }

    function buildPath() {
        const parts = [];
        if (root.queryText.length > 0) parts.push("q=" + root.encode(root.queryText));
        if (root.page > 1) parts.push("page=" + root.page);
        return "/movies/directors/" + root.encode(root.directorId) + (parts.length > 0 ? "?" + parts.join("&") : "");
    }

    function setPage(nextPage) {
        const target = Math.max(1, Math.min(root.totalPages, Number(nextPage) || 1));
        root.page = target;
        root.navigate(root.buildPath());
        moviesRead.load();
    }

    function reloadBoth() {
        directorRead.load();
        moviesRead.load();
    }

    Component.onCompleted: root.load()

    DesktopLiveRead {
        id: directorRead
        api: root.api
        path: root.directorId.length > 0 ? "/api/movies/directors/" + root.encode(root.directorId) : ""
        failure: "Unable to load results. Try again."
        families: ["catalog"]
        sampleInterval: 30000
    }

    DesktopLiveRead {
        id: moviesRead
        api: root.api
        path: directorRead.path.length > 0 ? directorRead.path + "/movies" : ""
        query: ({ q: root.queryText })
        limit: 50
        failure: "Unable to load results. Try again."
        families: ["catalog"]
        sampleInterval: 30000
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
        ready: !root.loading && !root.moviesLoading

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 16

            Flow {
                width: parent.width
                spacing: 10

                DesktopBackLink {
                    objectName: "directorBackLink"
                    text: "Back to Directors"
                    router: root.router
                    path: "/movies/directors"
                }

                DesktopButton {
                    id: profileLinkItem
                    objectName: "directorProfileLink"
                    visible: root.director !== null && !root.notFound
                    text: "Full profile and credits"
                    variant: "link"
                    size: "sm"
                    onClicked: root.navigate("/people/" + root.encode(root.directorId))
                }
            }

            RowLayout {
                width: parent.width
                spacing: 12

                DesktopText {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    Layout.alignment: Qt.AlignVCenter
                    text: root.displayTitle
                    typeRole: DesktopTheme.text.hero
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }

                DesktopText {
                    Layout.alignment: Qt.AlignVCenter
                    visible: text.length > 0
                    text: root.countText
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }
            }

            Flow {
                width: parent.width
                spacing: 10

                DesktopTextField {
                    id: searchFieldItem
                    objectName: "directorMoviesSearch"
                    width: Math.min(320, parent.width)
                    label: "Search this director’s movies"
                    placeholderText: "Movie title"
                    onAccepted: root.applySearch()
                }

                DesktopButton {
                    objectName: "directorMoviesSearchButton"
                    text: "Search"
                    iconName: "search"
                    variant: "secondary"
                    size: "sm"
                    onClicked: root.applySearch()
                }
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading || root.moviesLoading
                errorMessage: root.errorMessage
                empty: root.notFound || root.empty
                emptyTitle: root.displayTitle
                emptyDescription: root.emptyText
                loadingText: "Loading director…"
                onRetryRequested: root.reloadBoth()
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: !root.loading && !root.moviesLoading && root.errorMessage.length === 0
                    && !root.notFound

                Repeater {
                    id: gridRepeaterItem
                    model: DesktopRowModel { items: root.movies }
                    delegate: DesktopMovieCard {
                        movie: JSON.parse(model.json)
                        api: root.api
                        controller: root.controller
                        router: root.router
                        auth: root.auth
                        onChanged: moviesRead.refresh()
                        onAddToCollectionRequested: function(movie) {
                            addDialog.openFor(movie.publicId, movie.title);
                        }
                    }
                }
            }

            Row {
                width: parent.width
                spacing: 10
                visible: root.totalPages > 1 && !root.moviesLoading && !root.notFound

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

    DesktopAddToCollectionDialog {
        id: addDialogItem
        api: root.api
        onCreateCollectionRequested: root.navigate("/movies/collections")
    }
}
