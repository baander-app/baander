import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The authors or the series of the member's audiobooks, as the route says, with a search and pages. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    readonly property string routeName: root.isAuthors ? "audiobooks.authors" : "audiobooks.series"
    property bool selfNavigating: false
    readonly property bool isAuthors: root.route.startsWith(AudiobookRoutes.authors)
    /** The groups in the words of a sentence. */
    readonly property string things: root.isAuthors ? "authors" : "series"
    readonly property string title: root.isAuthors ? "Authors" : "Series"
    property string queryText: ""

    readonly property alias groups: groupsRead
    readonly property alias cards: cards
    readonly property alias stateView: stateView
    readonly property alias searchField: searchField
    readonly property alias pager: pager

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function readRoute() {
        const query = root.router ? root.router.query : {};
        root.queryText = query.q || "";
        searchField.text = root.queryText;
        groupsRead.page = fill.open(Math.max(1, Math.floor(Number(query.page)) || 1));
    }

    /** Shows this page of what the field asks for. */
    function show(page) {
        root.queryText = searchField.text.trim();
        groupsRead.page = page;
        const parts = (root.queryText.length > 0 ? ["q=" + encodeURIComponent(root.queryText)] : []).concat(page > 1 ? ["page=" + page] : []);
        root.selfNavigating = true;
        try {
            root.router.navigate(root.router.path + (parts.length > 0 ? "?" + parts.join("&") : ""));
        } finally {
            root.selfNavigating = false;
        }
    }

    Component.onCompleted: root.readRoute()

    ClientRead {
        id: groupsRead
        client: root.client
        name: root.routeName
        parameters: ({ limit: fill.limit, q: root.queryText })
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        function onRouteChanged() { if (!root.selfNavigating) root.readRoute(); }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageFill {
        id: fill
        read: groupsRead
        area: scroller
        router: root.router
    }

    DesktopPageScrollArea {
        id: scroller
        anchors.fill: parent
        router: root.router
        ready: !groupsRead.loading

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: 24

            DesktopPageHeader {
                width: parent.width
                title: root.title

                DesktopTextField {
                    id: searchField
                    objectName: "audiobookGroupsSearch"
                    width: 240
                    placeholderText: "Search " + root.things + "…"
                    onAccepted: root.show(1)
                }

                DesktopButton {
                    objectName: "audiobookGroupsSearchButton"
                    text: "Search"
                    onClicked: root.show(1)
                }
            }

            MediaStateView {
                id: stateView
                width: parent.width
                loading: groupsRead.loading
                errorMessage: groupsRead.errorMessage
                empty: groupsRead.empty
                emptyTitle: root.queryText.length > 0 ? "No " + root.things + " have this name" : "No " + root.things + " yet"
                emptyDescription: root.queryText.length > 0 ? ""
                    : root.isAuthors ? "They appear here with their audiobooks after a library scan."
                    : "A book belongs to one when its files or folders name it."
                loadingText: "Loading " + root.things + "…"
                onRetryRequested: groupsRead.retry()
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: !stateView.active

                ArrowGroup {}

                Repeater {
                    id: cards
                    model: DesktopRowModel {
                        items: groupsRead.rows
                        keyField: "name"
                    }
                    delegate: AudiobookGroupCard {
                        group: JSON.parse(model.json)
                        isAuthor: root.isAuthors
                        router: root.router
                    }
                }
            }

            MediaPager {
                id: pager
                anchors.horizontalCenter: parent.horizontalCenter
                read: groupsRead
                label: "Pages of " + root.things
                onPageRequested: page => root.show(page)
            }
        }
    }
}
