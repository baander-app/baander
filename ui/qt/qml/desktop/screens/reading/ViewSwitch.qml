import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** One line of the panel View that is on or off, with its switch at the end. A press anywhere on it counts. */
Item {
    id: root
    property string text: ""
    property bool on: false
    readonly property alias control: control

    signal switched(bool on)

    implicitHeight: Math.max(DesktopTheme.scaled(32), label.implicitHeight)

    DesktopText {
        id: label
        anchors.left: parent.left
        anchors.right: control.left
        anchors.rightMargin: 16
        anchors.verticalCenter: parent.verticalCenter
        text: root.text
        typeRole: DesktopTheme.text.bodySm
        Accessible.ignored: true
    }

    MouseArea {
        anchors.fill: parent
        cursorShape: Qt.PointingHandCursor
        onClicked: {
            control.forceActiveFocus();
            control.toggle();
        }
    }

    DesktopSwitch {
        id: control
        anchors.right: parent.right
        anchors.verticalCenter: parent.verticalCenter
        accessibleName: root.text
        onToggled: checked => root.switched(checked)

        Binding {
            target: control
            property: "checked"
            value: root.on
            restoreMode: Binding.RestoreNone
        }
    }
}
