import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Stands at the right of the open issue, or over it in a narrow window, with small pictures of all pages, the bookmarks and
 * the search. The keys that move and turn the pages rest while the focus is in it.
 */
FocusScope {
    id: root
    property var client: null
    property string issueId: ""
    /** What it shows: `pages`, `bookmarks` or `search`. */
    property string tab: "pages"
    /** The state `reading.readerSearch` of the client core. */
    required property var search
    /** The paper that the pages are shown on. */
    property string paper: ""
    property real pixelRatio: 1
    /** Whether the issue has a search. A comic has no words. */
    property bool offersSearch: true
    /** Whether it lies over the pages instead of beside them. */
    property bool covers: false

    readonly property alias tabs: tabs
    readonly property alias closeButton: closeButton
    /** The open tab: a `PageOverview`, a `MarkList` or a `ReaderSearch`. */
    readonly property alias content: content.item

    signal tabChosen(string tab)
    signal submitted(string words)
    signal pageChosen(int page)
    signal closeRequested()

    Accessible.role: Accessible.Pane
    Accessible.name: root.offersSearch ? "Pages, bookmarks and search" : "Pages and bookmarks"

    /** Gives the keys to the open tab. */
    function takeFocus() {
        content.focus = true;
        content.item.takeFocus();
    }

    onTabChanged: tabs.currentKey = root.tab

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.card

        // The pages below take no part in what is done here.
        MouseArea {
            anchors.fill: parent
            hoverEnabled: true
            onWheel: wheel => wheel.accepted = true
        }
    }

    Item {
        id: head
        width: parent.width
        height: Math.max(48, DesktopTheme.scaled(32) + 16)

        DesktopTabs {
            id: tabs
            anchors.left: parent.left
            anchors.leftMargin: 8
            anchors.right: closeButton.left
            anchors.rightMargin: 8
            anchors.verticalCenter: parent.verticalCenter
            Accessible.name: "What the panel shows"
            model: [{ key: "pages", label: "Pages" }, { key: "bookmarks", label: "Bookmarks" }]
                .concat(root.offersSearch ? [{ key: "search", label: "Search" }] : [])
            Component.onCompleted: tabs.currentKey = root.tab
            onTabSelected: key => root.tabChosen(key)
        }

        DesktopIconButton {
            id: closeButton
            objectName: "readerPanelClose"
            anchors.right: parent.right
            anchors.rightMargin: root.covers ? 8 : 16
            anchors.verticalCenter: parent.verticalCenter
            iconName: "close"
            tooltip: "Close the panel"
            variant: "ghost"
            onClicked: root.closeRequested()
        }

        Rectangle {
            anchors.bottom: parent.bottom
            width: parent.width
            height: 1
            color: DesktopTheme.color.border
        }
    }

    Loader {
        id: content
        anchors.top: head.bottom
        anchors.bottom: parent.bottom
        width: parent.width
        sourceComponent: root.tab === "search" ? searchTab : root.tab === "bookmarks" ? marksTab : pagesTab
    }

    Component {
        id: pagesTab
        PageOverview {
            client: root.client
            issueId: root.issueId
            paper: root.paper
            pixelRatio: root.pixelRatio
            onPageChosen: page => root.pageChosen(page)
        }
    }

    Component {
        id: marksTab
        MarkList {
            client: root.client
            issueId: root.issueId
            onPageChosen: page => root.pageChosen(page)
        }
    }

    Component {
        id: searchTab
        ReaderSearch {
            search: root.search
            onSubmitted: words => root.submitted(words)
            onPageChosen: page => root.pageChosen(page)
        }
    }

    Rectangle {
        visible: !root.covers
        width: 1
        height: parent.height
        color: DesktopTheme.color.border
    }
}
