import QtQuick
import Baander.DesktopTheme

/** A panel with a header (title/subtitle) and a content area. */
Rectangle {
    id: root
    property string title: ""
    property string subtitle: ""
    property int padding: 16
    property alias header: headerItem
    property alias body: bodyItem
    default property alias contentData: bodyItem.data

    color: DesktopTheme.color.card
    border.color: DesktopTheme.color.border
    border.width: 1
    radius: DesktopTheme.radius.lg
    implicitWidth: 300
    implicitHeight: headerItem.height + 12 + bodyItem.height + 2 * padding

    Column {
        anchors.fill: parent
        anchors.margins: root.padding
        spacing: 12

        Item {
            id: headerItem
            width: parent.width
            height: headerColumn.implicitHeight
            visible: root.title.length > 0 || root.subtitle.length > 0

            Column {
                id: headerColumn
                width: parent.width
                spacing: 2

                DesktopText {
                    width: parent.width
                    visible: root.title.length > 0
                    text: root.title
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.cardForeground
                }

                DesktopText {
                    width: parent.width
                    visible: root.subtitle.length > 0
                    text: root.subtitle
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }
        }

        Item {
            id: bodyItem
            width: parent.width
            height: childrenRect.height
            implicitHeight: childrenRect.height
        }
    }
}
