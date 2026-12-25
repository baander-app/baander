import QtQuick
import Baander.DesktopTheme

/** Checkbox with label, Return/Space activation and a focus ring. */
FocusScope {
    id: root
    property bool checked: false
    property string text: ""
    /** Names a box whose label stands elsewhere, or says more than the label does. */
    property string accessibleName: ""
    readonly property alias label: labelText

    signal toggled(bool checked)

    implicitWidth: 16 + 8 + labelText.implicitWidth
    implicitHeight: Math.max(20, labelText.implicitHeight)
    activeFocusOnTab: true

    Accessible.role: Accessible.CheckBox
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
            anchors.horizontalCenter: parent.horizontalCenter
            name: "check"
            size: 12
            visible: root.checked
            tone: "onPrimary"
        }
    }

    Item {
        id: row
        anchors.verticalCenter: parent.verticalCenter
        width: parent.width
        height: Math.max(20, labelText.implicitHeight)

        DesktopText {
            id: labelText
            anchors.left: parent.left
            anchors.leftMargin: 24
            anchors.right: parent.right
            anchors.verticalCenter: parent.verticalCenter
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

    DesktopFocusRing { controlRadius: DesktopTheme.radius.sm }

    Keys.onPressed: function(event) {
        if (!DesktopKeys.activates(event)) return
        root.toggle()
        event.accepted = true
    }
}
