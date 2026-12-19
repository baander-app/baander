import QtQuick
import Baander.DesktopTheme

/** Checkbox with label, Return/Space activation and a focus ring. */
FocusScope {
    id: root
    property bool checked: false
    property string text: ""
    property string accessibleName: ""

    signal toggled(bool checked)

    implicitWidth: row.implicitWidth
    implicitHeight: Math.max(20, row.implicitHeight)
    activeFocusOnTab: true

    function toggle() {
        if (!root.enabled) return
        root.checked = !root.checked
        root.toggled(root.checked)
    }

    Rectangle {
        id: indicator
        width: 16
        height: 16
        radius: 4
        x: 0
        anchors.verticalCenter: parent.verticalCenter
        color: root.checked ? DesktopTheme.color.primary : "transparent"
        border.width: 1
        border.color: root.checked ? DesktopTheme.color.primary : DesktopTheme.color.inputBoundary

        DesktopIcon {
            anchors.centerIn: parent
            name: "check"
            size: 12
            visible: root.checked
            color: DesktopTheme.color.primaryForeground
        }
    }

    Row {
        id: row
        anchors.verticalCenter: parent.verticalCenter
        x: 0
        spacing: 8
        Item { width: 16; height: 16 }
        DesktopText {
            anchors.verticalCenter: parent.verticalCenter
            text: root.text
            typeRole: DesktopTheme.text.bodySm
            color: root.enabled ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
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
        radius: DesktopTheme.radius.sm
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
