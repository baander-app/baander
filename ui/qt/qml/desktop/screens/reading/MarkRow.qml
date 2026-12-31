import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A bookmark or a highlight in a list: its place, the first two lines of the passage and of the note, with the issue or the
 * book and its cover where the list has the marks of several. A highlight has its colour beside the place. A click, Return,
 * Enter or Space opens the place; right-click and the More button open its menu.
 */
FocusScope {
    id: root
    /** The mark as the client core describes it. */
    property var mark: ({})
    property bool namesSource: false
    /** The name of this entry on its page, for `DesktopPageScrollArea`. */
    property string positionKey: ""

    /** The issue or the book that it is in. */
    readonly property string sourceName: root.mark.issueName || root.mark.bookName || ""
    readonly property bool selected: root.mark.shown === true
    readonly property bool isHighlight: root.mark.kind === "highlight"
    /** The passage of a highlight. */
    readonly property alias passageText: passage
    readonly property alias noteText: note
    readonly property alias colorSign: colorSign
    readonly property alias menuButton: menuButton

    signal opened()
    /** At a point of `source`. */
    signal menuRequested(Item source, real x, real y)

    implicitHeight: Math.max(words.height, cover.visible ? cover.height : 0) + 16
    height: implicitHeight
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: root.mark.label || ""
    Accessible.selectable: true
    Accessible.selected: root.selected
    Accessible.onPressAction: root.opened()

    Keys.onPressed: event => {
        if (DesktopKeys.presses(event)) root.opened();
        else if (DesktopKeys.opensMenu(event)) root.menuRequested(root, 0, root.height);
        else return;
        event.accepted = true;
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.selected ? DesktopTheme.color.selected : pointer.containsMouse ? DesktopTheme.color.hover : "transparent"
    }

    MouseArea {
        id: pointer
        anchors.fill: parent
        acceptedButtons: Qt.LeftButton | Qt.RightButton
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onPressed: mouse => {
            root.forceActiveFocus();
            if (mouse.button === Qt.RightButton) root.menuRequested(root, mouse.x, mouse.y);
        }
        onClicked: mouse => { if (mouse.button === Qt.LeftButton) root.opened(); }
    }

    PrintedCover {
        id: cover
        x: 8
        y: 8
        visible: root.namesSource
        width: 40
        height: 60
        radius: DesktopTheme.radius.sm
        picture: root.mark.coverUrl || ""
        iconSize: 16
    }

    Column {
        id: words
        readonly property bool stateFill: root.selected || pointer.containsMouse
        anchors.left: cover.visible ? cover.right : parent.left
        anchors.leftMargin: cover.visible ? 16 : 8
        anchors.right: menuButton.left
        anchors.rightMargin: 8
        y: 8

        DesktopText {
            width: parent.width
            visible: root.namesSource
            text: root.sourceName
            Accessible.ignored: true
        }

        Item {
            width: parent.width
            height: pageName.height

            ColorSign {
                id: colorSign
                anchors.verticalCenter: parent.verticalCenter
                visible: root.isHighlight
                width: 12
                ink: root.isHighlight ? PagePaper.inkOf("")[root.mark.color] : null
            }

            PlaceName {
                id: pageName
                anchors.left: colorSign.visible ? colorSign.right : parent.left
                anchors.leftMargin: colorSign.visible ? 8 : 0
                anchors.right: parent.right
                title: root.mark.title || ""
                chapter: root.mark.chapter || ""
                color: !root.namesSource ? DesktopTheme.color.foreground
                    : words.stateFill ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
            }
        }

        DesktopText {
            id: passage
            width: parent.width
            visible: root.isHighlight
            text: root.isHighlight ? root.mark.text : ""
            typeRole: DesktopTheme.text.bodySm
            fit: "wrap"
            maxLines: 2
            Accessible.ignored: true
        }

        DesktopText {
            id: note
            width: parent.width
            visible: text.length > 0
            text: root.mark.note || ""
            typeRole: DesktopTheme.text.bodySm
            color: words.stateFill ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
            fit: "wrap"
            maxLines: 2
            Accessible.ignored: true
        }
    }

    DesktopIconButton {
        id: menuButton
        objectName: "markMenuButton"
        anchors.right: parent.right
        anchors.rightMargin: 8
        anchors.verticalCenter: parent.verticalCenter
        iconName: "more"
        tooltip: "Options for " + (root.namesSource ? root.sourceName + ", " : "") + root.mark.title
        size: "iconSm"
        variant: "ghost"
        onClicked: root.menuRequested(menuButton, 0, menuButton.height + 4)
    }

    DesktopFocusRing { inset: true }
}
