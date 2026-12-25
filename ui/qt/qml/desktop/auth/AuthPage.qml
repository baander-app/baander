import QtQuick
import Baander.Desktop.Components
import QtQuick.Layouts
import Baander.DesktopTheme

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
        color: DesktopTheme.color.background
    }

    Flickable {
        id: flick
        anchors.fill: parent
        contentWidth: width
        contentHeight: Math.max(height, card.height + 64)
        clip: true

        FocusReveal {
            view: flick
            margin: 24
        }

        Rectangle {
            id: card
            width: Math.min(flick.width - 48, 460)
            height: Math.max(120, column.implicitHeight + 48)
            x: (flick.width - width) / 2
            y: Math.max(24, (flick.height - height) / 2)
            color: DesktopTheme.color.card
            radius: DesktopTheme.radius.xl
            border.color: DesktopTheme.color.border
            border.width: 1

            Column {
                id: column
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.top: parent.top
                anchors.margins: 24
                spacing: 12

                DesktopText {
                    width: parent.width
                    text: root.heading
                    typeRole: DesktopTheme.text.body
                    fontWeight: DesktopTheme.font.weightSemiBold
                    color: DesktopTheme.color.accentText
                    horizontalAlignment: Text.AlignHCenter
                }

                DesktopText {
                    width: parent.width
                    visible: root.title.length > 0
                    text: root.title
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.foreground
                    horizontalAlignment: Text.AlignHCenter
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    width: parent.width
                    visible: root.subtitle.length > 0
                    text: root.subtitle
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    horizontalAlignment: Text.AlignHCenter
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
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
