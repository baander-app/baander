import QtQuick
import Baander.Desktop.Components

/**
 * The chapters of a book or an episode, of which a press plays one. The list opens at the `current` one, unless Back leads
 * to a page that was left at another place.
 */
DesktopPageScrollArea {
    id: root
    property var chapters: []
    /** The chapter that plays or that the member stopped in, or -1. */
    property int current: -1
    /** The chapters have been shown, so that another answer leaves the list where it is. */
    property bool opened: false
    readonly property alias list: list

    /** `chapter` as the client core describes it, with its `start` in seconds. */
    signal chapterPressed(var chapter)

    /** To be called once the answer has come and every binding on it is up to date. */
    function open() {
        if (root.opened || root.chapters.length === 0) return;
        root.opened = true;
        if (root.current >= 0 && root.pending === null) Qt.callLater(root.showCurrent);
    }

    function showCurrent() {
        list.currentIndex = root.current;
        list.positionViewAtIndex(Math.max(0, root.current - 2), ListView.Beginning);
    }

    // Tab enters the list at its current row, which stays the member's own while they are in it.
    onCurrentChanged: if (!list.activeFocus && root.current >= 0) list.currentIndex = root.current

    contentItem: ListView {
        id: list
        Accessible.role: Accessible.List
        Accessible.name: "Chapters"
        boundsBehavior: Flickable.StopAtBounds
        highlightFollowsCurrentItem: false
        keyNavigationEnabled: false
        model: DesktopRowModel {
            items: root.chapters
            keyField: "number"
        }

        ArrowGroup { first: list.currentItem }

        /** For `DesktopPageScrollArea`: a view always has its current delegate. */
        function cardOf(key) {
            const index = root.chapters.findIndex(chapter => "chapter:" + chapter.number === key);
            if (index < 0 || index >= list.count) return null;
            list.currentIndex = index;
            return list.currentItem;
        }

        delegate: ChapterRow {
            required property int index
            required property var model
            readonly property string positionKey: "chapter:" + chapter.number
            width: ListView.view.width
            chapter: JSON.parse(model.json)
            current: index === root.current
            onPressed: root.chapterPressed(chapter)
        }
    }
}
