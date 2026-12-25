import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Tile that opens something with a click, Return or Space. Declare its content as children. */
FocusScope {
    id: root
    /** Names the tile to `DesktopPageScrollArea`. */
    property string positionKey: ""
    property color surface: DesktopTheme.color.card
    property color hoveredSurface: root.surface
    property color outline: DesktopTheme.color.border
    property real radius: DesktopTheme.radius.lg
    readonly property bool hovered: pointer.containsMouse
    /** Names the tile to a screen reader. */
    property string accessibleName: ""

    default property alias content: contentArea.data

    signal activated()

    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: root.accessibleName
    Accessible.onPressAction: root.activated()

    Keys.onPressed: event => {
        if (!DesktopKeys.activates(event)) return;
        root.activated();
        event.accepted = true;
    }

    Rectangle {
        anchors.fill: parent
        radius: root.radius
        color: root.hovered ? root.hoveredSurface : root.surface
        border.color: root.outline
        border.width: 1
    }

    Item {
        id: contentArea
        anchors.fill: parent
    }

    MouseArea {
        id: pointer
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: {
            root.forceActiveFocus();
            root.activated();
        }
    }

    DesktopFocusRing { controlRadius: root.radius }
}
