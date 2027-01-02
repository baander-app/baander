import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Small pictures of all pages of the open issue. It opens with the shown page in the middle and follows a turn that leaves
 * what it shows, until the member scrolls it and from the page on that they choose then. The client core loads the pictures
 * of the part that is in sight. While the reader shows two pages, the two of a pair stand beside each other, and the client
 * core has a row without a page for the empty place beside one that stands alone.
 */
FocusScope {
    id: root
    property var client: null
    property string issueId: ""
    /** The paper that the pages are shown on. */
    property string paper: ""
    property real pixelRatio: 1

    readonly property var overview: watch.state || ({ loading: true, pages: [], current: 0 })
    readonly property int current: root.overview.current || 0
    readonly property alias grid: grid
    /** Whether the grid has shown the page that it opened with. */
    property bool placed: false
    property bool scrolled: false
    /** Where the page that the grid has followed stood in it. */
    property int followed: -1
    /** What the client core knows to be in sight. */
    property string told: ""

    signal pageChosen(int page)

    /** Whether the shown page gets the keys as soon as it is there. */
    property bool awaited: false

    /** Gives the keys to the shown page. */
    function takeFocus() {
        const cell = root.placed ? grid.itemAtIndex(root.indexOf(root.current)) : null;
        root.awaited = !cell;
        if (cell) cell.forceActiveFocus(Qt.TabFocusReason);
        else root.forceActiveFocus();
    }

    function choose(page) {
        root.scrolled = false;
        root.pageChosen(page);
    }

    function indexOf(page) { return root.overview.pages.findIndex(row => row.page === page); }

    function follow() {
        // A panel that has changed its tab keeps the grid until the end of the turn, without what it needs to go on.
        if (!root.visible) return;
        const index = root.indexOf(root.current);
        if (index < 0 || grid.count === 0 || grid.width <= 0 || grid.height <= 0) return;
        if (!root.placed) {
            grid.moveTo(index, GridView.Center);
            root.placed = true;
        } else if (!root.scrolled && root.followed !== index) {
            grid.moveTo(index, GridView.Contain);
        }
        root.followed = index;
        grid.laidOut = grid.size;
        if (root.awaited && root.activeFocus) root.takeFocus();
        root.tellSight();
    }

    function tellSight() {
        if (!root.visible || !root.placed || grid.count === 0) return;
        const first = Math.max(0, Math.floor(grid.contentY / grid.cellHeight)) * grid.columns;
        const last = Math.ceil((grid.contentY + grid.height) / grid.cellHeight) * grid.columns;
        const pages = root.overview.pages.slice(first, last).filter(row => row.page > 0);
        if (pages.length === 0) return;
        const sight = { first: pages[0].page, last: pages[pages.length - 1].page };
        const told = root.issueId + ":" + sight.first + "-" + sight.last;
        if (told === root.told) return;
        root.told = told;
        actions.call("reading.overviewSight", sight);
    }

    onIssueIdChanged: {
        root.placed = false;
        root.scrolled = false;
    }
    onOverviewChanged: Qt.callLater(root.follow)
    onVisibleChanged: Qt.callLater(root.follow)

    ClientWatch {
        id: watch
        client: root.client
        name: root.issueId.length > 0 ? "reading.overview" : ""
        parameters: ({ issueId: root.issueId })
    }

    ClientActions {
        id: actions
        client: root.client
    }

    GridView {
        id: grid
        readonly property int room: Math.max(2, Math.floor(grid.width / DesktopTheme.scaled(184)))
        readonly property int columns: root.overview.paired === true ? grid.room - grid.room % 2 : grid.room
        readonly property real pictureWidth: grid.cellWidth - 24
        /** The room of the pictures, which the tallest page fills. One that is much taller than a magazine gets narrower instead. */
        readonly property real pictureHeight: Math.round(grid.pictureWidth / Math.max(0.6, Math.min(1.5, ...root.overview.pages.filter(row => row.page > 0).map(row => row.aspect))))
        readonly property real numberHeight: DesktopTheme.scaled(24)
        /** The cell of the page that the reader stands at. */
        property Item shownCell: null
        property bool placing: false
        readonly property string size: [grid.width, grid.height, grid.contentHeight].join()
        /** The size for which the grid has its place. */
        property string laidOut: ""

        /** Moves the grid without counting that as the member's doing. */
        function moveTo(index, mode) {
            grid.placing = true;
            grid.positionViewAtIndex(index, mode);
            grid.placing = false;
        }

        anchors.fill: parent
        anchors.leftMargin: 8
        anchors.rightMargin: 8
        topMargin: 8
        bottomMargin: 8
        cellWidth: Math.max(1, Math.floor(grid.width / grid.columns))
        cellHeight: grid.pictureHeight + grid.numberHeight + 16
        layoutDirection: root.overview.rightToLeft === true ? Qt.RightToLeft : Qt.LeftToRight
        clip: true
        boundsBehavior: Flickable.StopAtBounds
        Accessible.role: Accessible.List
        Accessible.name: "Pages"
        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

        onContentYChanged: {
            // A new size of the grid moves its content as well.
            if (!grid.placing && root.placed && grid.size === grid.laidOut) root.scrolled = true;
            Qt.callLater(root.tellSight);
        }
        onSizeChanged: {
            if (!root.scrolled) root.placed = false;
            Qt.callLater(root.follow);
        }

        ArrowGroup { first: grid.shownCell }

        model: DesktopRowModel {
            items: root.overview.pages
            keyField: "key"
        }

        delegate: FocusScope {
            id: cell
            readonly property var row: JSON.parse(model.json)
            readonly property bool isCurrent: cell.row.page === root.current
            readonly property bool selected: cell.row.shown === true
            readonly property alias picture: sheet.picture
            readonly property alias sign: sign

            objectName: "overviewPage-" + cell.row.page
            visible: cell.row.page > 0
            width: grid.cellWidth
            height: grid.cellHeight
            activeFocusOnTab: true
            Accessible.role: Accessible.ListItem
            Accessible.name: cell.row.label || ""
            Accessible.selectable: true
            Accessible.selected: cell.selected
            Accessible.onPressAction: root.choose(cell.row.page)

            onIsCurrentChanged: if (cell.isCurrent) grid.shownCell = cell
            Component.onCompleted: if (cell.isCurrent) grid.shownCell = cell

            Keys.onPressed: event => {
                if (!DesktopKeys.presses(event)) return;
                root.choose(cell.row.page);
                event.accepted = true;
            }

            Rectangle {
                id: fill
                anchors.fill: parent
                anchors.margins: 4
                radius: DesktopTheme.radius.md
                color: cell.selected ? DesktopTheme.color.selected : pointer.containsMouse ? DesktopTheme.color.hover : "transparent"

                DesktopFocusRing {
                    control: cell
                    inset: true
                }
            }

            SmallPage {
                id: sheet
                anchors.horizontalCenter: parent.horizontalCenter
                y: 12 + grid.pictureHeight - height
                width: Math.round(Math.min(grid.pictureWidth, grid.pictureHeight * (cell.row.aspect || 1)))
                issueId: root.issueId
                row: cell.row
                paper: root.paper
                pixelRatio: root.pixelRatio

                BookmarkSign {
                    id: sign
                    anchors.right: parent.right
                    anchors.rightMargin: 8
                    visible: cell.row.bookmarked === true
                    noted: cell.row.hasNote === true
                    width: 14
                    height: 21
                }
            }

            DesktopText {
                anchors.horizontalCenter: parent.horizontalCenter
                y: 12 + grid.pictureHeight
                height: grid.numberHeight - 4
                text: cell.row.number || cell.row.page
                typeRole: DesktopTheme.text.monoSm
                fontWeight: cell.selected ? DesktopTheme.font.weightSemiBold : DesktopTheme.text.monoSm.weight
                color: cell.selected ? DesktopTheme.color.foreground
                    : pointer.containsMouse ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
                Accessible.ignored: true
            }

            MouseArea {
                id: pointer
                anchors.fill: parent
                hoverEnabled: true
                cursorShape: Qt.PointingHandCursor
                onClicked: {
                    cell.forceActiveFocus();
                    root.choose(cell.row.page);
                }
            }
        }
    }

    FocusReveal {
        view: grid
        margin: 8
    }
}
