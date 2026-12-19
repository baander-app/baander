import QtQuick
import QtQuick.Layouts
import Baander.Theme

/**
 * Shared desktop authentication card: brand, title, subtitle and a 460 px form card that
 * scrolls when the window is short. Screens assign their form to `contentItem`.
 */
Item {
    id: root
    property string heading: "Bånder"
    property string title: ""
    property string subtitle: ""
    property Item contentItem: null

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Flickable {
        id: flick
        anchors.fill: parent
        contentWidth: width
        contentHeight: Math.max(height, card.height + 64)
        clip: true

        Rectangle {
            id: card
            width: Math.min(flick.width - 48, 460)
            height: Math.max(120, column.implicitHeight + 48)
            x: (flick.width - width) / 2
            y: Math.max(24, (flick.height - height) / 2)
            color: Theme.color.card
            radius: 16
            border.color: Theme.color.border
            border.width: 1

            Column {
                id: column
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.top: parent.top
                anchors.margins: 24
                spacing: 12

                Text {
                    width: parent.width
                    text: root.heading
                    color: Theme.color.accentText
                    font.family: Theme.font.ui
                    font.pixelSize: 15
                    font.weight: Font.DemiBold
                    horizontalAlignment: Text.AlignHCenter
                }

                Text {
                    width: parent.width
                    visible: root.title.length > 0
                    text: root.title
                    color: Theme.color.foreground
                    font.family: Theme.font.ui
                    font.pixelSize: 24
                    font.weight: Font.DemiBold
                    horizontalAlignment: Text.AlignHCenter
                    wrapMode: Text.WordWrap
                }

                Text {
                    width: parent.width
                    visible: root.subtitle.length > 0
                    text: root.subtitle
                    color: Theme.color.mutedForeground
                    font.family: Theme.font.ui
                    font.pixelSize: 13
                    horizontalAlignment: Text.AlignHCenter
                    wrapMode: Text.WordWrap
                }

                Item {
                    id: slotHost
                    width: parent.width
                    height: root.contentItem ? root.contentItem.implicitHeight : 0

                    onWidthChanged: if (root.contentItem) root.contentItem.width = width

                    function adopt() {
                        if (!root.contentItem) return;
                        root.contentItem.parent = slotHost;
                        root.contentItem.width = Qt.binding(function() { return slotHost.width; });
                    }
                }
            }
        }
    }

    onContentItemChanged: {
        if (contentItem) {
            contentItem.parent = slotHost;
            contentItem.width = Qt.binding(function() { return slotHost.width; });
        }
    }
    Component.onCompleted: {
        if (contentItem) {
            contentItem.parent = slotHost;
            contentItem.width = Qt.binding(function() { return slotHost.width; });
        }
    }
}
