import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The bookmarks and highlights of the open issue or book in the order of its pages. */
FocusScope {
    id: root
    property var client: null
    property string issueId: ""
    /** The book whose marks they are, in the place of an issue. */
    property string bookId: ""
    /** The paper of the open issue. */
    property string paper: ""
    property real pixelRatio: 1
    /** The rows that the client core knows to be in sight. */
    property string told: ""

    readonly property alias read: marksRead
    readonly property alias list: list
    readonly property alias message: message
    readonly property alias stateView: stateView
    readonly property alias menu: markMenu.menu
    readonly property alias copyButton: copyButton

    /** `mark` as the client core describes it, which names the place to open. */
    signal chosen(var mark)

    /** All marks are asked for as one text. */
    signal copyRequested()

    /** Whether the first mark gets the keys as soon as it is there. */
    property bool awaited: false

    /** Gives the keys to the first mark. */
    function takeFocus() {
        const first = list.itemAtIndex(0);
        root.awaited = !first;
        if (first) first.forceActiveFocus(Qt.TabFocusReason);
        else root.forceActiveFocus();
    }

    /** Tells the client core which rows are in sight, whose pictures it loads. Those of a book have none. */
    function tellSight() {
        if (root.issueId.length === 0) return;
        const inSight = [];
        for (let at = 0; list.visible && at < list.count; ++at) {
            const row = list.itemAtIndex(at);
            if (row && row.y + row.height > list.contentY && row.y < list.contentY + list.height) inSight.push(at);
        }
        const sight = inSight.length > 0 ? { first: inSight[0], last: inSight[inSight.length - 1] } : {};
        const told = JSON.stringify([root.issueId, sight]);
        if (told === root.told) return;
        root.told = told;
        actions.call("reading.marksSight", sight);
    }

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: marksRead
        client: root.client
        name: root.bookId.length > 0 ? "books.marks" : root.issueId.length > 0 ? "reading.marks" : ""
        parameters: Object.assign({ keys: true }, root.bookId.length > 0 ? { bookId: root.bookId } : { issueId: root.issueId })
    }

    MediaStateView {
        id: stateView
        width: parent.width
        loading: marksRead.loading
        errorMessage: marksRead.errorMessage
        loadingText: "Loading the bookmarks…"
        onRetryRequested: marksRead.retry()
    }

    DesktopText {
        id: message
        objectName: "readerMarksMessage"
        x: 16
        y: 16
        width: parent.width - 32
        visible: text.length > 0 && !stateView.active
        text: marksRead.value ? marksRead.value.message || "" : ""
        color: DesktopTheme.color.mutedForeground
        fit: "wrap"

        DesktopAnnouncement {
            item: message
            text: message.text
            urgent: false
        }
    }

    DesktopButton {
        id: copyButton
        objectName: "readerCopyMarks"
        anchors.right: parent.right
        anchors.rightMargin: 8
        y: 4
        visible: !stateView.active && list.count > 0
        text: "Copy all"
        size: "sm"
        variant: "ghost"
        onClicked: root.copyRequested()
    }

    ListView {
        id: list
        anchors.fill: parent
        anchors.topMargin: copyButton.visible ? copyButton.y + copyButton.height : 0
        anchors.leftMargin: 8
        anchors.rightMargin: 8
        visible: !stateView.active
        topMargin: 8
        bottomMargin: 8
        clip: true
        spacing: 2
        boundsBehavior: Flickable.StopAtBounds
        Accessible.role: Accessible.List
        Accessible.name: "Bookmarks and highlights"
        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

        onCountChanged: {
            if (root.awaited && list.count > 0 && root.activeFocus) Qt.callLater(root.takeFocus);
            Qt.callLater(root.tellSight);
        }
        onContentYChanged: Qt.callLater(root.tellSight)
        onContentHeightChanged: Qt.callLater(root.tellSight)
        onHeightChanged: Qt.callLater(root.tellSight)

        ArrowGroup {}

        model: DesktopRowModel {
            items: marksRead.rows
            keyField: "key"
        }
        delegate: MarkRow {
            width: ListView.view.width
            mark: JSON.parse(model.json)
            paper: root.paper
            pixelRatio: root.pixelRatio
            onOpened: root.chosen(mark)
            onMenuRequested: (source, x, y) => markMenu.show(mark, source, x, y)
        }
    }

    FocusReveal {
        view: list
        margin: 8
    }

    MarkMenu {
        id: markMenu
        onOpened: mark => root.chosen(mark)
    }
}
