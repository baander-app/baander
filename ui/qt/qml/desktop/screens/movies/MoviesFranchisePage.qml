import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Metadata franchise detail with release-ordered movies and paging. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "movies.franchise"
    property bool selfNavigating: false
    property string title: "Franchise"

    property var franchise: null
    property var movies: []
    property var meta: ({})
    property bool loading: false
    property string errorMessage: ""
    property int page: 1

    readonly property string collectionId: root.param("collectionId")
    readonly property int totalPages: Math.max(1, Number(root.meta && root.meta.last_page) || 1)
    readonly property int currentPage: Number(root.meta && root.meta.current_page) || root.page
    readonly property bool empty: !root.loading && root.errorMessage.length === 0 && root.movies.length === 0
    readonly property string displayTitle: root.franchise && root.franchise.name
        ? String(root.franchise.name) : "Franchise"
    readonly property string countText: {
        if (!root.franchise) return "";
        const count = Number(root.franchise.count) || root.movies.length;
        return count + (count === 1 ? " movie" : " movies");
    }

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

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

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
        root.loadPage(root.page);
    }

    function loadPage(pageNumber) {
        if (!root.api || typeof root.api.getWithQuery !== "function" || root.collectionId.length === 0) {
            root.loading = false;
            root.errorMessage = "";
            return;
        }
        root.loading = true;
        root.errorMessage = "";
        root.page = Math.max(1, Number(pageNumber) || 1);
        const path = "/api/movies/franchises/" + root.encode(root.collectionId);
        root.api.getWithQuery(path, { page: root.page, limit: 24 }, function(response) {
            root.loading = false;
            if (!response || response.ok !== true) {
                root.errorMessage = response && response.error ? String(response.error)
                    : "Could not load this franchise. Try again.";
                root.franchise = null;
                root.movies = [];
                return;
            }
            const body = response.data || {};
            const data = body.data && typeof body.data === "object" ? body.data : {};
            root.franchise = data;
            root.movies = Array.isArray(data.movies) ? data.movies : [];
            root.meta = body.meta && typeof body.meta === "object" ? body.meta : {};
            root.errorMessage = "";
        });
    }

    function setPage(nextPage) {
        const target = Math.max(1, Math.min(root.totalPages, Number(nextPage) || 1));
        root.page = target;
        root.navigate("/movies/franchises/" + root.encode(root.collectionId)
            + (target > 1 ? "?page=" + target : ""));
        root.loadPage(target);
    }

    Component.onCompleted: root.load()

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

                DesktopButton {
                    objectName: "franchiseCollectionsLink"
                    Layout.alignment: Qt.AlignVCenter
                    text: "All collections"
                    variant: "link"
                    size: "sm"
                    onClicked: root.navigate("/movies/collections")
                }
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.empty
                emptyTitle: "No movies in this franchise"
                emptyDescription: "No movies in this franchise are available in your libraries."
                loadingText: "Loading franchise…"
                onRetryRequested: root.loadPage(root.page)
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: !root.loading && root.errorMessage.length === 0

                Repeater {
                    id: gridRepeaterItem
                    model: root.movies
                    delegate: DesktopMovieCard {
                        movie: modelData
                        api: root.api
                        controller: root.controller
                        router: root.router
                        auth: root.auth
                        onChanged: root.loadPage(root.page)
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
