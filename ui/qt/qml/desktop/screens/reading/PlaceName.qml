import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The name of a place in a list: the page of an issue, or the chapter and the share of a book. A long chapter is cut with its
 * comma, and the share stays.
 */
Item {
    id: root
    /** The place in full, such as `Page 40` or `The Road North, 38 %`. */
    property string title: ""
    /** The chapter that the title begins with, or empty. */
    property string chapter: ""
    property color color: DesktopTheme.color.foreground
    readonly property bool cut: chapterText.truncated
    readonly property string start: root.title.startsWith(root.chapter + ",") ? root.chapter + "," : root.chapter

    implicitWidth: chapterText.implicitWidth + rest.implicitWidth
    implicitHeight: rest.height
    height: implicitHeight

    DesktopText {
        id: chapterText
        width: Math.min(implicitWidth, Math.max(0, root.width - rest.width))
        visible: root.chapter.length > 0
        text: root.start
        typeRole: rest.typeRole
        color: root.color
        Accessible.ignored: true
    }

    DesktopText {
        id: rest
        x: chapterText.visible ? chapterText.lineEnd : 0
        width: chapterText.visible ? implicitWidth : Math.min(implicitWidth, root.width)
        text: root.title.slice(root.start.length)
        typeRole: root.chapter.length > 0 ? DesktopTheme.text.caption : DesktopTheme.text.monoSm
        color: root.color
        Accessible.ignored: true
    }
}
