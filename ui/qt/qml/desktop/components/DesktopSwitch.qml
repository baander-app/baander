import QtQuick
import Baander.DesktopTheme

/** On/off switch with an optional label; toggles on click, Space or Return. */
FocusScope {
    id: root
    property bool checked: false
    property string text: ""
    readonly property alias label: labelText

    signal toggled(bool checked)

    implicitWidth: 36 + (labelText.visible ? 8 + labelText.implicitWidth : 0)
    implicitHeight: Math.max(20, labelText.visible ? labelText.implicitHeight : 0)
    activeFocusOnTab: true

    function toggle() {
        if (!root.enabled) return
        root.checked = !root.checked
        root.toggled(root.checked)
    }

    Item {
        id: row
        anchors.verticalCenter: parent.verticalCenter
        width: parent.width
        height: Math.max(20, labelText.visible ? labelText.implicitHeight : 0)

        Rectangle {
            id: track
            width: 36
            height: 20
            radius: 10
            anchors.verticalCenter: parent.verticalCenter
            color: root.checked ? DesktopTheme.color.primary : DesktopTheme.color.input
            border.width: 0

            Rectangle {
                id: thumb
                width: 14
                height: 14
                radius: 7
                y: 3
                x: root.checked ? track.width - width - 3 : 3
                color: root.checked ? DesktopTheme.color.primaryForeground : DesktopTheme.color.background
                Behavior on x { NumberAnimation { duration: DesktopTheme.duration.fast } }
            }
        }

        DesktopText {
            id: labelText
            anchors.left: track.right
            anchors.leftMargin: 8
            anchors.right: parent.right
            anchors.verticalCenter: parent.verticalCenter
            visible: root.text.length > 0
            text: root.text
            typeRole: DesktopTheme.text.bodySm
            color: root.enabled ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }
    }

    MouseArea {
        anchors.fill: parent
        hoverEnabled: true
        enabled: root.enabled
        cursorShape: Qt.PointingHandCursor
        onClicked: {
            root.forceActiveFocus()
            root.toggle()
        }
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: -DesktopTheme.focus.ringOffset
        z: 1000
        radius: DesktopTheme.radius.md
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        visible: root.activeFocus
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Space || event.key === Qt.Key_Return || event.key === Qt.Key_Enter) {
            root.toggle()
            event.accepted = true
        }
    }
}
