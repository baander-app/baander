import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Global people index from `GET /api/people` with search and paging. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "people.list"
    property bool selfNavigating: false
    property string title: "People"

    readonly property alias people: pageRead.rows
    readonly property alias loading: pageRead.loading
    readonly property alias errorMessage: pageRead.errorMessage
    property alias page: pageRead.page
    property string queryText: ""

    readonly property alias totalPages: pageRead.lastPage
    readonly property alias currentPage: pageRead.currentPage
    readonly property bool empty: !root.loading && root.errorMessage.length === 0 && root.people.length === 0
    readonly property string emptyText: root.queryText.length > 0 ? "No people found."
        : "No people with available credits yet."

    readonly property alias stateView: stateViewItem
    readonly property alias searchField: searchFieldItem
    readonly property alias gridRepeater: gridRepeaterItem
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

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

    function navigate(path) {
        if (!root.router || typeof root.router.navigate !== "function") return;
        root.selfNavigating = true;
        try { root.router.navigate(path); } finally { root.selfNavigating = false; }
    }

    function buildPath() {
        const parts = [];
        if (root.queryText.length > 0) parts.push("q=" + root.encode(root.queryText));
        if (root.page > 1) parts.push("page=" + root.page);
        return "/people" + (parts.length > 0 ? "?" + parts.join("&") : "");
    }

    function load() {
        root.queryText = root.queryParam("q", "");
        root.page = Math.max(1, Number(root.queryParam("page", "1")) || 1);
        if (root.searchField) root.searchField.text = root.queryText;
        pageRead.load();
    }

    function applySearch() {
        root.queryText = root.searchField.text.trim();
        root.page = 1;
        root.navigate(root.buildPath());
        pageRead.load();
    }

    function setPage(nextPage) {
        const target = Math.max(1, Math.min(root.totalPages, Number(nextPage) || 1));
        root.page = target;
        root.navigate(root.buildPath());
        pageRead.load();
    }

    function openPerson(person) {
        if (!person || !person.publicId) return;
        root.navigate("/people/" + root.encode(person.publicId));
    }

    Component.onCompleted: root.load()

    DesktopLiveRead {
        id: pageRead
        api: root.api
        path: "/api/people"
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
        ready: !root.loading

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 16

            DesktopText {
                text: "People"
                typeRole: DesktopTheme.text.hero
                color: DesktopTheme.color.foreground
            }

            Row {
                width: parent.width
                spacing: 10

                DesktopTextField {
                    id: searchFieldItem
                    objectName: "peopleSearch"
                    width: 320
                    label: "Search people"
                    placeholderText: "Name"
                    onAccepted: root.applySearch()
                }

                DesktopButton {
                    objectName: "peopleSearchButton"
                    anchors.bottom: parent.bottom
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
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.empty
                emptyTitle: "People"
                emptyDescription: root.emptyText
                loadingText: "Loading people…"
                onRetryRequested: pageRead.load()
            }

            Flow {
                width: parent.width
                spacing: 14

                Repeater {
                    id: gridRepeaterItem
                    model: DesktopRowModel { items: root.people }
                    delegate: DesktopPersonCard {
                        person: JSON.parse(model.json)
                        router: root.router
                        routePrefix: "/people/"
                        onOpenRequested: root.openPerson(person)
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
