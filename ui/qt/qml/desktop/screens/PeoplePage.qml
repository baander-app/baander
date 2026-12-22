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

    property var people: []
    property var meta: ({})
    property bool loading: false
    property string errorMessage: ""
    property int page: 1
    property string queryText: ""

    readonly property int totalPages: Math.max(1, Number(root.meta && root.meta.last_page) || 1)
    readonly property int currentPage: Number(root.meta && root.meta.current_page) || root.page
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
        root.loadPage(root.page);
    }

    function loadPage(pageNumber) {
        if (!root.api || typeof root.api.getWithQuery !== "function") {
            root.loading = false;
            root.errorMessage = "";
            return;
        }
        root.loading = true;
        root.errorMessage = "";
        root.page = Math.max(1, Number(pageNumber) || 1);
        const requested = root.page;
        root.api.getWithQuery("/api/people", { page: requested, limit: 50, q: root.queryText },
                              function(response) {
            if (root.page !== requested) return;
            root.loading = false;
            if (!response || response.ok !== true) {
                root.errorMessage = response && response.error ? String(response.error)
                    : "Unable to load results. Try again.";
                root.people = [];
                return;
            }
            const body = response.data || {};
            root.people = Array.isArray(body.data) ? body.data : [];
            root.meta = body.meta && typeof body.meta === "object" ? body.meta : {};
            root.errorMessage = "";
        });
    }

    function applySearch() {
        root.queryText = root.searchField.text.trim();
        root.page = 1;
        root.navigate(root.buildPath());
        root.loadPage(1);
    }

    function setPage(nextPage) {
        const target = Math.max(1, Math.min(root.totalPages, Number(nextPage) || 1));
        root.page = target;
        root.navigate(root.buildPath());
        root.loadPage(target);
    }

    function openPerson(person) {
        if (!person || !person.publicId) return;
        root.navigate("/people/" + root.encode(person.publicId));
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
                onRetryRequested: root.loadPage(root.page)
            }

            Flow {
                width: parent.width
                spacing: 14

                Repeater {
                    id: gridRepeaterItem
                    model: root.people
                    delegate: DesktopPersonCard {
                        person: modelData
                        router: root.router
                        routePrefix: "/people/"
                        onOpenRequested: root.openPerson(modelData)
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
