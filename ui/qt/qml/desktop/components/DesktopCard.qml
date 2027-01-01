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
    radius: DesktopTheme.radius.lg
    implicitWidth: 280
    implicitHeight: content.implicitHeight + 2 * padding

    Column {
        id: content
        anchors.fill: parent
        anchors.margins: root.padding
        spacing: DesktopTheme.space.md

        DesktopText {
            id: titleText
            width: parent.width
            visible: root.title.length > 0
            text: root.title
            heading: true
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
