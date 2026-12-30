import QtQuick
import Baander.Theme
import Baander.Components
import Baander.Desktop.Components

/** The chapters of a book or an episode with the times they begin at, of which a press plays one. */
FocusList {
    id: root
    /** Objects with `number`, `name`, `start` in seconds and `startText`. */
    property var chapters: []
    /** The chapter that plays or that the member stopped in, or -1. */
    property int current: -1
    /** The item is open in the player, so that the current chapter is what plays. */
    property bool playing: false

    signal chapterPressed(var chapter)
    /** An arrow leads out of the list. */
    signal exited(int key)

    rowHeight: 88
    model: DesktopRowModel {
        items: root.chapters
        keyField: "number"
    }

    /** The current chapter with two before it. */
    function showCurrent() {
        if (root.current >= 0) root.scrollTo((root.current - 2) * root.step - root.ringSpace);
    }

    function focusCurrent(): bool {
        return root.focusRow(Math.max(0, root.current));
    }

    delegate: ListRow {
        id: row
        required property int index
        required property string json
        readonly property var chapter: JSON.parse(row.json)
        readonly property bool isCurrent: row.index === root.current

        objectName: "chapter-" + row.index
        width: ListView.view.width
        height: root.rowHeight
        number: String(row.chapter.number)
        title: row.chapter.name || ""
        time: row.chapter.startText || ""
        playing: root.playing && row.isCurrent
        Accessible.selected: row.isCurrent

        onActivated: root.chapterPressed(row.chapter)

        Rectangle {
            z: -1
            anchors.fill: parent
            radius: row.radius
            color: Theme.color.selected
            visible: row.isCurrent
        }

        Keys.onPressed: event => {
            const step = event.key === Qt.Key_Down ? 1 : event.key === Qt.Key_Up ? -1 : 0;
            if (step === 0 && event.key !== Qt.Key_Left) return;
            event.accepted = true;
            if (step === 0 || row.index + step < 0) root.exited(event.key);
            else root.focusRow(row.index + step);
        }
    }
}
