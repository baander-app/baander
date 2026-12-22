import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Shared TV browser rendered by /tv, /tv/shows and /tv/browse: Continue Watching, Up Next,
 * series search/library filter and paging from `GET /api/tv/series`.
 */
FocusScope {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property bool selfNavigating: false
    property string heading: "TV Shows"

    readonly property alias series: seriesRead.rows
    readonly property alias loading: seriesRead.loading
    readonly property alias errorMessage: seriesRead.errorMessage
    property alias page: seriesRead.page
    property string queryText: ""
    property string library: ""
    readonly property alias libraries: librariesRead.rows

    readonly property alias totalPages: seriesRead.lastPage
    readonly property alias currentPage: seriesRead.currentPage
    readonly property bool empty: !root.loading && root.errorMessage.length === 0 && root.series.length === 0
    readonly property string emptyText: root.queryText.length > 0 ? "No matching shows."
        : "No TV shows are available."
    readonly property var libraryOptions: {
        const options = [{ label: "All libraries", value: "" }];
        for (let i = 0; i < root.libraries.length; ++i) {
            const entry = root.libraries[i];
            if (!entry || !entry.publicId) continue;
            options.push({ label: String(entry.name || entry.publicId), value: String(entry.publicId) });
        }
        return options;
    }

    readonly property alias stateView: stateViewItem
    readonly property alias searchField: searchFieldItem
    readonly property alias libraryCombo: libraryComboItem
    readonly property alias gridRepeater: gridRepeaterItem
    readonly property alias continueRow: continueRowItem
    readonly property alias upNextRow: upNextRowItem
    readonly property alias previousButton: previousButtonItem
    readonly property alias nextButton: nextButtonItem

    focus: false
    activeFocusOnTab: true
    anchors.fill: parent

    function queryParam(name, fallback) {
        const source = root.router && root.router.query ? root.router.query : root.params;
        if (source && source[name] !== undefined && source[name] !== null) return String(source[name]);
        return fallback;
    }

    function focusInitial() { root.forceActiveFocus(); }

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

    function navigate(path) {
        if (!root.router || typeof root.router.navigate !== "function") return;
        root.selfNavigating = true;
        try { root.router.navigate(path); } finally { root.selfNavigating = false; }
    }

    function basePath() {
        if (root.router && root.router.path) return String(root.router.path);
        return "/tv";
    }

    function buildPath() {
        const parts = [];
        if (root.queryText.length > 0) parts.push("q=" + root.encode(root.queryText));
        if (root.library.length > 0) parts.push("library=" + root.encode(root.library));
        if (root.page > 1) parts.push("page=" + root.page);
        return root.basePath() + (parts.length > 0 ? "?" + parts.join("&") : "");
    }

    function load() {
        root.queryText = root.queryParam("q", "");
        root.library = root.queryParam("library", "");
        root.page = Math.max(1, Number(root.queryParam("page", "1")) || 1);
        if (root.searchField) root.searchField.text = root.queryText;
        seriesRead.load();
        continueRowItem.load();
        upNextRowItem.load();
        librariesRead.load();
    }

    function applySearch() {
        root.queryText = root.searchField.text.trim();
        root.page = 1;
        root.navigate(root.buildPath());
        seriesRead.load();
    }

    function selectLibrary(value) {
        root.library = String(value || "");
        root.page = 1;
        root.navigate(root.buildPath());
        seriesRead.load();
    }

    function setPage(nextPage) {
        const target = Math.max(1, Math.min(root.totalPages, Number(nextPage) || 1));
        if (target === root.currentPage && root.series.length > 0) return;
        root.page = target;
        root.navigate(root.buildPath());
        seriesRead.load();
    }

    function openSeries(entry) {
        if (!entry || !entry.publicId) return;
        root.navigate("/tv/series/" + root.encode(entry.publicId));
    }

    Component.onCompleted: root.load()

    DesktopLiveRead {
        id: seriesRead
        api: root.api
        path: "/api/tv/series"
        query: ({ q: root.queryText, library: root.library })
        limit: 50
        failure: "Unable to load shows. Try again."
        families: ["catalog"]
        sampleInterval: 30000
    }

    DesktopLiveRead {
        id: librariesRead
        api: root.api
        path: "/api/libraries"
        query: ({ type: "tv_show" })
        families: ["libraries"]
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
        ready: !root.loading && !continueRowItem.loading && !upNextRowItem.loading

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 18

            DesktopText {
                text: root.heading
                typeRole: DesktopTheme.text.hero
                color: DesktopTheme.color.foreground
            }

            Flow {
                width: parent.width
                spacing: 10

                DesktopTextField {
                    id: searchFieldItem
                    objectName: "tvSearchField"
                    width: Math.min(320, parent.width)
                    label: "Search TV shows"
                    placeholderText: "Show name"
                    onAccepted: root.applySearch()
                }

                DesktopButton {
                    objectName: "tvSearchButton"
                    text: "Search"
                    iconName: "search"
                    variant: "secondary"
                    size: "sm"
                    onClicked: root.applySearch()
                }

                DesktopComboBox {
                    id: libraryComboItem
                    objectName: "tvLibraryCombo"
                    width: Math.min(220, parent.width)
                    label: "Library"
                    options: root.libraryOptions
                    value: root.library
                    onOptionSelected: function(value) { root.selectLibrary(value); }
                }
            }

            DesktopViewingRow {
                id: continueRowItem
                width: parent.width
                api: root.api
                controller: root.controller
                auth: root.auth
                router: root.router
            }

            DesktopViewingRow {
                id: upNextRowItem
                width: parent.width
                upNext: true
                api: root.api
                controller: root.controller
                auth: root.auth
                router: root.router
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.empty
                emptyTitle: "TV Shows"
                emptyDescription: root.emptyText
                loadingText: "Loading TV shows…"
                onRetryRequested: seriesRead.load()
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: !root.loading && root.errorMessage.length === 0

                Repeater {
                    id: gridRepeaterItem
                    model: DesktopRowModel { items: root.series }
                    delegate: DesktopSeriesCard {
                        series: JSON.parse(model.json)
                        router: root.router
                        onOpenRequested: root.openSeries(series)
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
}
