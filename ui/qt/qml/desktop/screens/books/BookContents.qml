import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The chapters of a book. The list opens with the current one in the middle, unless Back leads to a page that was left elsewhere. */
Item {
    id: root
    property var router: null
    /** Whether the book is there, for the position that Back leads to. */
    property bool ready: true
    /** The rows of the client core, each with its `index` in the book. */
    property var chapters: []
    /** What the shares beside the chapters mean, or empty where no chapter has one. */
    property string sharesText: ""
    /** What stands in the place of the chapters of a book that has none. */
    property string message: ""
    readonly property int current: root.chapters.findIndex(chapter => chapter.current === true)
    /** The chapters have been shown, so that another answer leaves the list where it is. */
    property bool shown: false
    readonly property alias list: list
    readonly property alias heading: heading
    readonly property alias messageText: messageText

    /** `chapter` as the client core describes it, with its `place`. */
    signal chapterPressed(var chapter)

    function takeFocus() {
        const row = list.itemAtIndex(Math.max(0, root.current));
        if (row !== null) row.forceActiveFocus(Qt.TabFocusReason);
        else area.forceActiveFocus();
    }

    onChaptersChanged: Qt.callLater(root.open)
    Component.onCompleted: Qt.callLater(root.open)

    function open() {
        if (root.shown || list.count === 0 || list.height <= 0) return;
        root.shown = true;
        if (root.current < 0 || area.pending !== null) return;
        list.currentIndex = root.current;
        list.positionViewAtIndex(root.current, ListView.Center);
    }

    // Tab enters the list at its current row, which stays the member's own while they are in it.
    onCurrentChanged: if (!list.activeFocus && root.current >= 0) list.currentIndex = root.current

    DesktopText {
        id: heading
        objectName: "bookSharesHeading"
        anchors.right: parent.right
        anchors.rightMargin: 16
        y: 8
        visible: root.chapters.length > 0 && text.length > 0
        text: root.sharesText
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        Accessible.ignored: true
    }

    DesktopPageScrollArea {
        id: area
        y: heading.visible ? heading.y + heading.height : 0
        width: root.width
        height: root.height - y
        router: root.router
        ready: root.ready

        contentItem: ListView {
            id: list
            spacing: 2
            topMargin: 8
            bottomMargin: 8
            Accessible.role: Accessible.List
            Accessible.name: "Contents"
            boundsBehavior: Flickable.StopAtBounds
            highlightFollowsCurrentItem: false
            keyNavigationEnabled: false
            onHeightChanged: Qt.callLater(root.open)
            model: DesktopRowModel {
                items: root.chapters
                keyField: "index"
            }

            ArrowGroup { first: list.currentItem }

            /** For `DesktopPageScrollArea`: a view always has its current delegate. */
            function cardOf(key) {
                const index = root.chapters.findIndex(chapter => "chapter:" + chapter.index === key);
                if (index < 0 || index >= list.count) return null;
                list.currentIndex = index;
                return list.currentItem;
            }

            delegate: BookChapterRow {
                required property var model
                readonly property string positionKey: "chapter:" + chapter.index
                width: ListView.view.width
                chapter: JSON.parse(model.json)
                onPressed: root.chapterPressed(chapter)
            }

            DesktopText {
                id: messageText
                objectName: "bookNoChapters"
                x: 16
                y: 8
                width: list.width - 32
                visible: text.length > 0
                text: root.chapters.length === 0 ? root.message : ""
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }
        }
    }
}
