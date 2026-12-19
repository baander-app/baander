import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Page heading shared by the music screens: optional back button, title, subtitle and a
 * right-aligned action row supplied as children.
 */
Item {
    id: root
    property string title: ""
    property string subtitle: ""
    property bool backVisible: false
    default property alias actions: actionRow.data

    signal backRequested()

    implicitHeight: Math.max(44, Math.max(titleColumn.implicitHeight, actionRow.implicitHeight))

    Row {
        id: titleRow
        anchors.left: parent.left
        anchors.verticalCenter: parent.verticalCenter
        spacing: 10

        DesktopIconButton {
            id: backButton
            objectName: "musicBackButton"
            visible: root.backVisible
            iconName: "chevron-left"
            tooltip: "Back"
            size: "iconSm"
            variant: "ghost"
            onClicked: root.backRequested()
        }

        Column {
            id: titleColumn
            anchors.verticalCenter: parent.verticalCenter
            spacing: 2

            DesktopText {
                id: titleText
                text: root.title
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.foreground
            }

            DesktopText {
                visible: root.subtitle.length > 0
                text: root.subtitle
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }
        }
    }

    Row {
        id: actionRow
        anchors.right: parent.right
        anchors.verticalCenter: parent.verticalCenter
        spacing: 8
    }
}
