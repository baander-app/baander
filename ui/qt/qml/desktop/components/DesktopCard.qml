import QtQuick
import Baander.DesktopTheme

/** A bordered card with optional title; children declare in `contentData`. */
Rectangle {
    id: root
    property string title: ""
    property int padding: 16
    property alias contentItem: body
    default property alias contentData: body.data

    color: DesktopTheme.color.card
    border.color: DesktopTheme.color.border
    border.width: 1
    radius: DesktopTheme.radius.lg
    implicitWidth: 280
    implicitHeight: (title.length > 0 ? titleText.implicitHeight + 10 : 0) + body.childrenRect.height + 2 * padding

    Column {
        anchors.fill: parent
        anchors.margins: root.padding
        spacing: 10

        DesktopText {
            id: titleText
            width: parent.width
            visible: root.title.length > 0
            text: root.title
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.cardForeground
            elide: Text.ElideRight
        }

        Item {
            id: body
            width: parent.width
            height: childrenRect.height
            implicitHeight: childrenRect.height
        }
    }
}
