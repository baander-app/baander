import QtQuick
import Baander.DesktopTheme

/** On/off switch with an optional label; toggles on click, Space or Return. */
FocusScope {
    id: root
    property bool checked: false
    property string text: ""
    /** Names a switch whose label stands elsewhere. */
    property string accessibleName: ""
    readonly property alias label: labelText

    signal toggled(bool checked)

    implicitWidth: 36 + (labelText.visible ? 8 + labelText.implicitWidth : 0)
    implicitHeight: Math.max(20, labelText.visible ? labelText.implicitHeight : 0)
    activeFocusOnTab: true

    Accessible.role: Accessible.Switch
    Accessible.name: root.accessibleName.length > 0 ? root.accessibleName : root.text
    Accessible.checkable: true
    Accessible.checked: root.checked
    Accessible.onPressAction: root.toggle()
    Accessible.onToggleAction: root.toggle()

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
            Accessible.ignored: true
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

    DesktopFocusRing {}

    Keys.onPressed: function(event) {
        if (!DesktopKeys.activates(event)) return
        root.toggle()
        event.accepted = true
    }
}
