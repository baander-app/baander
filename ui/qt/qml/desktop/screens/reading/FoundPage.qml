import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A place that has the searched words, with its name and the text around them. A click, Return, Enter or Space opens it. */
FocusScope {
    id: root
    /** The page as the client core describes it. */
    property var found: ({ page: 0, pageText: "", line: [] })
    /** Whether the number stands above the text instead of before it. */
    property bool stacked: false
    /** The room above and below the text. */
    property real gap: 4
    /** The name of this entry on its page, for `DesktopPageScrollArea`. */
    property string positionKey: ""

    /** The page of an issue, or the chapter and the share of a book. */
    readonly property string name: root.found.title || root.found.pageText || ""
    readonly property bool selected: root.found.shown === true
    readonly property alias text: line

    signal opened()

    implicitHeight: line.y + line.height + root.gap
    height: implicitHeight
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: root.name + ", " + line.plainText
    Accessible.selectable: true
    Accessible.selected: root.selected
    Accessible.onPressAction: root.opened()

    Keys.onPressed: event => {
        if (!DesktopKeys.presses(event)) return;
        root.opened();
        event.accepted = true;
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.selected ? DesktopTheme.color.selected : pointer.containsMouse ? DesktopTheme.color.hover : "transparent"
    }

    PlaceName {
        id: number
        x: 8
        y: root.gap + (root.stacked ? 0 : (line.lineHeight - height) / 2)
        width: root.stacked ? root.width - 16 : implicitWidth
        title: root.name
        chapter: root.found.chapter || ""
    }

    MatchLine {
        id: line
        x: root.stacked ? 8 : 16 + DesktopTheme.scaled(72)
        y: root.stacked ? number.y + number.height : root.gap
        width: Math.max(0, root.width - x - 8)
        line: root.found.line
        color: root.selected || pointer.containsMouse ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
        Accessible.ignored: true
    }

    MouseArea {
        id: pointer
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: {
            root.forceActiveFocus();
            root.opened();
        }
    }

    DesktopFocusRing { inset: true }
}
