import QtQuick
import Baander.DesktopTheme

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

    default property alias content: contentArea.data

    signal activated()

    activeFocusOnTab: true

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
            root.activated();
            event.accepted = true;
        }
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

    Rectangle {
        objectName: "focusRing"
        anchors.fill: parent
        anchors.margins: -DesktopTheme.focus.ringOffset
        z: 100
        radius: root.radius + DesktopTheme.focus.ringOffset
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        visible: root.activeFocus
    }
}
