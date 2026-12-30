import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A bookmark in a list: the page and the first two lines of its note, with the issue and its cover where the list has the
 * bookmarks of several. A click, Return, Enter or Space opens the page; right-click and the More button open its menu.
 */
FocusScope {
    id: root
    /** The bookmark as the client core describes it. */
    property var mark: ({})
    property bool namesIssue: false
    /** The name of this entry on its page, for `DesktopPageScrollArea`. */
    property string positionKey: ""

    readonly property bool selected: root.mark.shown === true
    readonly property alias noteText: note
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

    IssueCover {
        id: cover
        x: 8
        y: 8
        visible: root.namesIssue
        width: 40
        height: 60
        radius: DesktopTheme.radius.sm
        issue: root.mark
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
            visible: root.namesIssue
            text: root.mark.issueName || ""
            Accessible.ignored: true
        }

        DesktopText {
            width: parent.width
            text: root.mark.title || ""
            typeRole: DesktopTheme.text.monoSm
            color: !root.namesIssue ? DesktopTheme.color.foreground
                : words.stateFill ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
            Accessible.ignored: true
        }

        DesktopText {
            id: note
            width: parent.width
            visible: text.length > 0
            text: root.mark.text || ""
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
        tooltip: "Options for " + (root.namesIssue ? root.mark.issueName + ", " : "") + root.mark.title
        size: "iconSm"
        variant: "ghost"
        onClicked: root.menuRequested(menuButton, 0, menuButton.height + 4)
    }

    DesktopFocusRing { inset: true }
}
