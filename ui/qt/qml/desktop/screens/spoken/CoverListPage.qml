import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A page of cards that the server lists in parts: all books, authors, series or shows, with a search, orders where there
 * are some, and pages. The route has all three.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: ""
    property bool selfNavigating: false
    property string title: ""

    /** The list by its name in the client core. */
    property string readName: root.routeName
    /** The cards in the words of a sentence, such as "authors". */
    property string things: ""
    /** `{ value, label }` of each order, of which the first needs no place in the route. */
    property var orders: []
    property string emptyTitle: "No " + root.things + " yet"
    property string emptyDescription: ""
    property string emptyActionText: ""
    /** A button at the top that adds to the list. */
    property string actionText: ""
    /** Another one before it. */
    property string sideActionText: ""
    /** What stands below the heading, such as how far something is. */
    property alias lines: lines.data
    /** The same after a search. */
    property string notFoundTitle: ""
    property string notFoundDescription: ""
    property alias keyField: rows.keyField
    property alias delegate: cards.delegate

    property string queryText: ""
    property string sort: root.orders.length > 0 ? root.orders[0].value : ""

    readonly property alias read: listRead
    readonly property alias cards: cards
    readonly property alias stateView: stateView
    readonly property alias searchField: searchField
    readonly property alias orderBox: orderBox
    readonly property alias pager: pager
    readonly property alias actionButton: actionButton
    readonly property alias sideActionButton: sideActionButton

    signal actionRequested()
    signal sideActionRequested()
    signal emptyActionRequested()

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    /** The button of an empty list goes with the first card, also while a dialog that it opened has the focus. */
    function leaveEmptyState() { if (!stateView.visible) DesktopKeys.leave(stateView, actionButton); }

    function readRoute() {
        const query = root.router ? root.router.query : {};
        root.queryText = query.q || "";
        if (root.orders.length > 0) root.sort = (root.orders.find(order => order.value === query.sort) || root.orders[0]).value;
        searchField.text = root.queryText;
        listRead.page = fill.open(Math.max(1, Math.floor(Number(query.page)) || 1));
    }

    /** Shows this page of what the field asks for. */
    function show(page) {
        root.queryText = searchField.text.trim();
        listRead.page = page;
        const parts = [];
        if (root.queryText.length > 0) parts.push("q=" + encodeURIComponent(root.queryText));
        if (root.orders.length > 0 && root.sort !== root.orders[0].value) parts.push("sort=" + root.sort);
        if (page > 1) parts.push("page=" + page);
        root.selfNavigating = true;
        try {
            root.router.navigate(root.router.path + (parts.length > 0 ? "?" + parts.join("&") : ""));
        } finally {
            root.selfNavigating = false;
        }
    }

    Component.onCompleted: root.readRoute()

    ClientRead {
        id: listRead
        client: root.client
        name: root.readName
        parameters: Object.assign({ limit: fill.limit, q: root.queryText }, root.sort.length > 0 ? { sort: root.sort } : {})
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
        read: listRead
        area: scroller
        router: root.router
    }

    DesktopPageScrollArea {
        id: scroller
        anchors.fill: parent
        router: root.router
        ready: !listRead.loading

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
                    objectName: "coverListSearch"
                    width: 240
                    placeholderText: "Search " + root.things + "…"
                    onAccepted: root.show(1)
                }

                DesktopButton {
                    objectName: "coverListSearchButton"
                    text: "Search"
                    onClicked: root.show(1)
                }

                DesktopComboBox {
                    id: orderBox
                    objectName: "coverListOrder"
                    accessibleName: "Sort by"
                    visible: root.orders.length > 0
                    width: 160
                    options: root.orders
                    value: root.sort
                    onOptionSelected: value => {
                        root.sort = value;
                        root.show(1);
                    }
                }

                DesktopButton {
                    id: sideActionButton
                    objectName: "coverListSideAction"
                    visible: root.sideActionText.length > 0
                    text: root.sideActionText
                    onClicked: root.sideActionRequested()
                }

                DesktopButton {
                    id: actionButton
                    objectName: "coverListAction"
                    visible: root.actionText.length > 0
                    text: root.actionText
                    variant: "primary"
                    onClicked: root.actionRequested()
                }
            }

            Column {
                id: lines
                width: parent.width
            }

            MediaStateView {
                id: stateView
                width: parent.width
                loading: listRead.loading
                errorMessage: listRead.errorMessage
                empty: listRead.empty
                emptyTitle: root.queryText.length > 0 ? root.notFoundTitle : root.emptyTitle
                emptyDescription: root.queryText.length > 0 ? root.notFoundDescription : root.emptyDescription
                emptyActionText: root.queryText.length > 0 ? "" : root.emptyActionText
                loadingText: "Loading " + root.things + "…"
                onVisibleChanged: root.leaveEmptyState()
                onRetryRequested: listRead.retry()
                onEmptyActionRequested: root.emptyActionRequested()
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: !stateView.active

                ArrowGroup {}

                Repeater {
                    id: cards
                    model: DesktopRowModel {
                        id: rows
                        items: listRead.rows
                    }
                }
            }

            MediaPager {
                id: pager
                anchors.horizontalCenter: parent.horizontalCenter
                read: listRead
                label: "Pages of " + root.things
                onPageRequested: page => root.show(page)
            }
        }
    }
}
