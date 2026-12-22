import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Personal movie collections and metadata franchises with search, create and paging. A route
 * with `section=franchises` opens scrolled to the franchises.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "movies.collections"
    property bool selfNavigating: false
    property string title: "Collections"

    property string queryText: ""
    property alias page: collectionsRead.page
    property alias franchisePage: franchisesRead.page
    readonly property alias collections: collectionsRead.rows
    readonly property alias collectionsLoading: collectionsRead.loading
    readonly property alias collectionsError: collectionsRead.errorMessage
    readonly property alias franchises: franchisesRead.rows
    readonly property alias franchisesLoading: franchisesRead.loading
    readonly property alias franchisesError: franchisesRead.errorMessage
    property string createName: ""
    property bool creating: false
    property string createError: ""
    /** Holds the view at the franchises until it is scrolled or another view of the page opens. */
    property bool showingFranchises: false
    readonly property real franchisesTop: root.scrollTopOfFranchises()

    readonly property alias collectionPages: collectionsRead.lastPage
    readonly property alias collectionCurrent: collectionsRead.currentPage
    readonly property alias franchisePages: franchisesRead.lastPage
    readonly property alias franchiseCurrent: franchisesRead.currentPage
    readonly property bool collectionsEmpty: !root.collectionsLoading && root.collectionsError.length === 0
        && root.collections.length === 0
    readonly property string collectionsEmptyText: root.queryText.length > 0
        ? "No personal collections match this search."
        : "Create your first collection, then add movies from their menus."
    readonly property bool franchisesEmpty: !root.franchisesLoading && root.franchisesError.length === 0
        && root.franchises.length === 0
    readonly property string franchisesEmptyText: root.queryText.length > 0
        ? "No franchises match this search."
        : "Franchises appear when your movie metadata connects related films."

    readonly property alias searchField: searchFieldItem
    readonly property alias nameField: nameFieldItem
    readonly property alias createButton: createButtonItem
    readonly property alias collectionsStateView: collectionsStateViewItem
    readonly property alias franchisesStateView: franchisesStateViewItem
    readonly property alias createErrorText: createErrorLabel
    readonly property alias collectionRepeater: collectionRepeaterItem
    readonly property alias franchiseRepeater: franchiseRepeaterItem
    readonly property alias collectionPrevious: collectionPreviousItem
    readonly property alias collectionNext: collectionNextItem
    readonly property alias franchisePrevious: franchisePreviousItem
    readonly property alias franchiseNext: franchiseNextItem
    readonly property alias franchisesHeading: franchisesHeadingItem
    readonly property alias scrollArea: scrollAreaItem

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
        root.showingFranchises = false;
        root.selfNavigating = true;
        try { root.router.navigate(path); } finally { root.selfNavigating = false; }
    }

    function buildPath() {
        const parts = [];
        if (root.queryText.length > 0) parts.push("q=" + root.encode(root.queryText));
        if (root.page > 1) parts.push("page=" + root.page);
        if (root.franchisePage > 1) parts.push("franchisePage=" + root.franchisePage);
        return "/movies/collections" + (parts.length > 0 ? "?" + parts.join("&") : "");
    }

    function load() {
        root.queryText = root.queryParam("q", "");
        root.page = Math.max(1, Number(root.queryParam("page", "1")) || 1);
        root.franchisePage = Math.max(1, Number(root.queryParam("franchisePage", "1")) || 1);
        if (root.searchField) root.searchField.text = root.queryText;
        root.showingFranchises = root.queryParam("section", "") === "franchises";
        root.readBoth();
        root.followFranchises();
    }

    function scrollTopOfFranchises() {
        const view = scrollAreaItem.flickableItem;
        const top = contentColumn.y + franchisesHeadingItem.y;
        return Math.max(0, Math.min(top, view.contentHeight - view.height));
    }

    /** The collections above the franchises move them while both lists load. */
    function followFranchises() {
        if (root.showingFranchises) scrollAreaItem.flickableItem.contentY = root.scrollTopOfFranchises();
    }

    onFranchisesTopChanged: root.followFranchises()

    Connections {
        target: scrollAreaItem.flickableItem
        function onContentYChanged() {
            const distance = scrollAreaItem.flickableItem.contentY - root.scrollTopOfFranchises();
            if (Math.abs(distance) > 1) root.showingFranchises = false;
        }
    }

    function applySearch() {
        root.queryText = root.searchField.text.trim();
        root.page = 1;
        root.franchisePage = 1;
        root.navigate(root.buildPath());
        root.readBoth();
    }

    function readBoth() {
        collectionsRead.load();
        franchisesRead.load();
    }

    function createCollection() {
        const name = root.nameField ? root.nameField.text.trim() : root.createName.trim();
        if (name.length === 0 || root.creating) return;
        if (!root.api || typeof root.api.post !== "function") {
            root.createError = "Could not create the collection. Try again.";
            return;
        }
        root.creating = true;
        root.createError = "";
        root.api.post("/api/movies/collections", { name: name }, function(response) {
            root.creating = false;
            if (!response || response.ok !== true) {
                root.createError = response && response.error ? String(response.error)
                    : "Could not create the collection. Try again.";
                return;
            }
            const data = response.data && response.data.data ? response.data.data : {};
            const publicId = data && data.publicId ? String(data.publicId) : "";
            root.nameField.text = "";
            root.createName = "";
            if (publicId.length > 0) root.navigate("/movies/collections/" + root.encode(publicId));
            else collectionsRead.load();
        });
    }

    function setCollectionPage(nextPage) {
        const target = Math.max(1, Math.min(root.collectionPages, Number(nextPage) || 1));
        root.page = target;
        root.navigate(root.buildPath());
        collectionsRead.load();
    }

    function setFranchisePage(nextPage) {
        const target = Math.max(1, Math.min(root.franchisePages, Number(nextPage) || 1));
        root.franchisePage = target;
        root.navigate(root.buildPath());
        franchisesRead.load();
    }

    Component.onCompleted: root.load()

    DesktopLiveRead {
        id: collectionsRead
        api: root.api
        path: "/api/movies/collections"
        query: ({ q: root.queryText })
        limit: 24
        families: ["catalog"]
    }

    DesktopLiveRead {
        id: franchisesRead
        api: root.api
        path: "/api/movies/franchises"
        query: ({ q: root.queryText })
        limit: 24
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
        id: scrollAreaItem
        anchors.fill: parent
        router: root.router
        ready: !root.collectionsLoading && !root.franchisesLoading

        Column {
            id: contentColumn
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 18

            DesktopText {
                text: "Collections"
                typeRole: DesktopTheme.text.hero
                color: DesktopTheme.color.foreground
            }

            Flow {
                width: parent.width
                spacing: 10

                DesktopTextField {
                    id: searchFieldItem
                    objectName: "collectionsSearch"
                    width: Math.min(320, parent.width)
                    placeholderText: "Search collections"
                    onAccepted: root.applySearch()
                }

                DesktopButton {
                    objectName: "collectionsSearchButton"
                    text: "Search"
                    iconName: "search"
                    variant: "outline"
                    size: "sm"
                    onClicked: root.applySearch()
                }
            }

            Column {
                width: parent.width
                spacing: 8

                DesktopText {
                    text: "Your collections"
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.foreground
                }

                DesktopText {
                    width: parent.width
                    text: "Keep movies together for a mood, a theme, or your next movie night."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Flow {
                    width: parent.width
                    spacing: 10

                    DesktopTextField {
                        id: nameFieldItem
                        objectName: "collectionNameField"
                        width: Math.min(320, parent.width)
                        placeholderText: "Collection name"
                        maximumLength: 255
                        onAccepted: root.createCollection()
                    }

                    DesktopButton {
                        id: createButtonItem
                        objectName: "collectionCreateButton"
                        text: root.creating ? "Creating…" : "Create collection"
                        variant: "primary"
                        size: "sm"
                        enabled: !root.creating && nameFieldItem.text.trim().length > 0
                        onClicked: root.createCollection()
                    }
                }

                DesktopText {
                    id: createErrorLabel
                    objectName: "collectionCreateError"
                    width: parent.width
                    visible: text.length > 0
                    text: root.createError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            MediaStateView {
                id: collectionsStateViewItem
                width: parent.width
                loading: root.collectionsLoading
                errorMessage: root.collectionsError
                empty: root.collectionsEmpty
                emptyTitle: "No collections"
                emptyDescription: root.collectionsEmptyText
                loadingText: "Loading collections…"
                onRetryRequested: collectionsRead.load()
            }

            Flow {
                width: parent.width
                spacing: 12
                visible: !root.collectionsLoading && root.collectionsError.length === 0

                Repeater {
                    id: collectionRepeaterItem
                    model: DesktopRowModel { items: root.collections }
                    delegate: DesktopMovieGroupTile {
                        group: JSON.parse(model.json)
                        iconName: "playlists"
                        positionKey: "collection:" + group.publicId
                        onActivated: root.navigate("/movies/collections/" + root.encode(group.publicId))
                    }
                }
            }

            Row {
                width: parent.width
                spacing: 10
                visible: root.collectionPages > 1 && !root.collectionsLoading

                DesktopButton {
                    id: collectionPreviousItem
                    text: "Previous"
                    variant: "outline"
                    size: "sm"
                    enabled: root.collectionCurrent > 1
                    onClicked: root.setCollectionPage(root.collectionCurrent - 1)
                }

                DesktopText {
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.collectionCurrent + " / " + root.collectionPages
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopButton {
                    id: collectionNextItem
                    text: "Next"
                    variant: "outline"
                    size: "sm"
                    enabled: root.collectionCurrent < root.collectionPages
                    onClicked: root.setCollectionPage(root.collectionCurrent + 1)
                }
            }

            Rectangle {
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            DesktopText {
                id: franchisesHeadingItem
                text: "Franchises"
                typeRole: DesktopTheme.text.subtitle
                color: DesktopTheme.color.foreground
            }

            MediaStateView {
                id: franchisesStateViewItem
                width: parent.width
                loading: root.franchisesLoading
                errorMessage: root.franchisesError
                empty: root.franchisesEmpty
                emptyTitle: "No franchises"
                emptyDescription: root.franchisesEmptyText
                loadingText: "Loading franchises…"
                onRetryRequested: franchisesRead.load()
            }

            Flow {
                width: parent.width
                spacing: 12
                visible: !root.franchisesLoading && root.franchisesError.length === 0

                Repeater {
                    id: franchiseRepeaterItem
                    model: DesktopRowModel { items: root.franchises; keyField: "collectionId" }
                    delegate: DesktopMovieGroupTile {
                        group: JSON.parse(model.json)
                        positionKey: "franchise:" + group.collectionId
                        onActivated: root.navigate("/movies/franchises/" + root.encode(group.collectionId))
                    }
                }
            }

            Row {
                width: parent.width
                spacing: 10
                visible: root.franchisePages > 1 && !root.franchisesLoading

                DesktopButton {
                    id: franchisePreviousItem
                    text: "Previous"
                    variant: "outline"
                    size: "sm"
                    enabled: root.franchiseCurrent > 1
                    onClicked: root.setFranchisePage(root.franchiseCurrent - 1)
                }

                DesktopText {
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.franchiseCurrent + " / " + root.franchisePages
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopButton {
                    id: franchiseNextItem
                    text: "Next"
                    variant: "outline"
                    size: "sm"
                    enabled: root.franchiseCurrent < root.franchisePages
                    onClicked: root.setFranchisePage(root.franchiseCurrent + 1)
                }
            }

            Item { width: 1; height: 24 }
        }
    }
}
