import QtQuick
import QtQuick.Layouts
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

    property var series: []
    property var meta: ({})
    property bool loading: false
    property string errorMessage: ""
    property int page: 1
    property string queryText: ""
    property string library: ""
    property var libraries: []
    property bool viewingLoading: false
    property string viewingError: ""
    property var localContinueWatching: []
    property var localUpNext: []
    property int viewingPending: 0

    readonly property var continueItems: {
        const fromController = root.controller && Array.isArray(root.controller.tvContinueWatching)
            ? root.controller.tvContinueWatching : [];
        return fromController.length > 0 ? fromController : root.localContinueWatching;
    }
    readonly property var upNextItems: {
        const fromController = root.controller && Array.isArray(root.controller.upNext)
            ? root.controller.upNext : [];
        return fromController.length > 0 ? fromController : root.localUpNext;
    }
    readonly property int totalPages: Math.max(1, Number(root.meta && root.meta.last_page) || 1)
    readonly property int currentPage: Number(root.meta && root.meta.current_page) || root.page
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
    readonly property alias continueRepeater: continueRepeaterItem
    readonly property alias upNextRepeater: upNextRepeaterItem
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
        root.loadSeries();
        root.loadViewing();
        root.loadLibraries();
        if (root.controller && typeof root.controller.refreshTvHome === "function") {
            root.controller.refreshTvHome();
        }
    }

    function loadSeries() {
        if (!root.api || typeof root.api.getWithQuery !== "function") {
            root.loading = false;
            root.errorMessage = "";
            return;
        }
        root.loading = true;
        root.errorMessage = "";
        const query = { page: root.page, limit: 50 };
        if (root.queryText.length > 0) query.q = root.queryText;
        if (root.library.length > 0) query.library = root.library;
        const requested = root.page;
        root.api.getWithQuery("/api/tv/series", query, function(response) {
            if (root.page !== requested) return;
            root.loading = false;
            if (!response || response.ok !== true) {
                root.errorMessage = response && response.error ? String(response.error)
                    : "Unable to load shows. Try again.";
                root.series = [];
                return;
            }
            const body = response.data || {};
            root.series = Array.isArray(body.data) ? body.data : [];
            root.meta = body.meta && typeof body.meta === "object" ? body.meta : {};
            if (root.meta.current_page !== undefined) {
                root.page = Math.max(1, Number(root.meta.current_page) || root.page);
            }
            root.errorMessage = "";
        });
    }

    function loadLibraries() {
        if (!root.api || typeof root.api.getWithQuery !== "function") return;
        root.api.getWithQuery("/api/libraries", { type: "tv_show" }, function(response) {
            if (!response || response.ok !== true) return;
            const body = response.data || {};
            root.libraries = Array.isArray(body.data) ? body.data : [];
        });
    }

    function loadViewing() {
        if (!root.api || typeof root.api.getWithQuery !== "function") {
            root.viewingLoading = false;
            root.viewingError = "";
            return;
        }
        root.viewingPending = 2;
        root.viewingLoading = true;
        root.viewingError = "";
        root.api.getWithQuery("/api/user/continue-watching", { kind: "episode", offset: 0, limit: 20 }, function(response) {
            root.viewingPending -= 1;
            if (response && response.ok === true) {
                const body = response.data || {};
                root.localContinueWatching = Array.isArray(body.data && body.data.items) ? body.data.items : [];
            } else if (root.viewingError.length === 0) {
                root.viewingError = response && response.error ? String(response.error)
                    : "Unable to load Continue Watching.";
            }
            if (root.viewingPending <= 0) root.viewingLoading = false;
        });
        root.api.getWithQuery("/api/user/up-next", { offset: 0, limit: 20 }, function(response) {
            root.viewingPending -= 1;
            if (response && response.ok === true) {
                const body = response.data || {};
                root.localUpNext = Array.isArray(body.data && body.data.items) ? body.data.items : [];
            } else if (root.viewingError.length === 0) {
                root.viewingError = response && response.error ? String(response.error)
                    : "Unable to load Up Next.";
            }
            if (root.viewingPending <= 0) root.viewingLoading = false;
        });
    }

    function applySearch() {
        root.queryText = root.searchField.text.trim();
        root.page = 1;
        root.navigate(root.buildPath());
        root.loadSeries();
    }

    function selectLibrary(value) {
        root.library = String(value || "");
        root.page = 1;
        root.navigate(root.buildPath());
        root.loadSeries();
    }

    function setPage(nextPage) {
        const target = Math.max(1, Math.min(root.totalPages, Number(nextPage) || 1));
        if (target === root.currentPage && root.series.length > 0) return;
        root.page = target;
        root.navigate(root.buildPath());
        root.loadSeries();
    }

    function playViewingItem(item) {
        if (!item) return;
        if (root.controller && typeof root.controller.playViewingItem === "function") {
            root.controller.playViewingItem(item);
            return;
        }
        root.openViewingDetails(item);
    }

    function openViewingDetails(item) {
        if (!item) return;
        const kind = String(item.titleKind || "");
        const id = encode(item.titleId);
        root.navigate(kind === "movie" ? "/movies/" + id : "/tv/episodes/" + id);
    }

    function openSeries(entry) {
        if (!entry || !entry.publicId) return;
        root.navigate("/tv/series/" + root.encode(entry.publicId));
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

    DesktopScrollArea {
        anchors.fill: parent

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

            Column {
                width: parent.width
                spacing: 10
                visible: root.continueItems.length > 0 || root.viewingLoading || root.viewingError.length > 0

                DesktopText {
                    text: "Continue Watching"
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.foreground
                }

                Row {
                    spacing: 8
                    visible: root.viewingLoading

                    DesktopSpinner { width: 18; height: 18; running: root.viewingLoading }
                    DesktopText {
                        anchors.verticalCenter: parent.verticalCenter
                        text: "Loading Continue Watching…"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                }

                RowLayout {
                    width: parent.width
                    spacing: 8
                    visible: root.viewingError.length > 0 && root.continueItems.length === 0

                    DesktopText {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: "Unable to load Continue Watching. " + root.viewingError
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        Layout.alignment: Qt.AlignVCenter
                        text: "Retry Continue Watching"
                        size: "sm"
                        variant: "ghost"
                        onClicked: root.loadViewing()
                    }
                }

                Flow {
                    width: parent.width
                    spacing: 14

                    Repeater {
                        id: continueRepeaterItem
                        model: root.continueItems
                        delegate: DesktopViewingCard {
                            item: modelData
                            resume: true
                            onPlayRequested: function(item) { root.playViewingItem(item); }
                            onDetailsRequested: function(item) { root.openViewingDetails(item); }
                        }
                    }
                }
            }

            Column {
                width: parent.width
                spacing: 10
                visible: root.upNextItems.length > 0 || (root.viewingError.length > 0 && !root.viewingLoading)

                DesktopText {
                    text: "Up Next"
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.foreground
                }

                RowLayout {
                    width: parent.width
                    spacing: 8
                    visible: root.viewingError.length > 0 && root.upNextItems.length === 0

                    DesktopText {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: "Unable to load Up Next. " + root.viewingError
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        Layout.alignment: Qt.AlignVCenter
                        text: "Retry Up Next"
                        size: "sm"
                        variant: "ghost"
                        onClicked: root.loadViewing()
                    }
                }

                Flow {
                    width: parent.width
                    spacing: 14

                    Repeater {
                        id: upNextRepeaterItem
                        model: root.upNextItems
                        delegate: DesktopViewingCard {
                            item: modelData
                            resume: false
                            onPlayRequested: function(item) { root.playViewingItem(item); }
                            onDetailsRequested: function(item) { root.openViewingDetails(item); }
                        }
                    }
                }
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
                onRetryRequested: root.loadSeries()
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: !root.loading && root.errorMessage.length === 0

                Repeater {
                    id: gridRepeaterItem
                    model: root.series
                    delegate: DesktopSeriesCard {
                        series: modelData
                        router: root.router
                        onOpenRequested: root.openSeries(modelData)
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
