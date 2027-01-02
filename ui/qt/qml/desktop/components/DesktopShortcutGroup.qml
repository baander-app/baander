import QtQuick
import Baander.DesktopTheme

/** Some keyboard shortcuts under a title, with their keys as caps at the right. */
Column {
    id: group
    /** `title`, and `entries` of a `label` and its `keys`, such as `Shift+F10`. */
    property var content: ({})
    spacing: 6

    component KeyCaps: Row {
        id: caps
        property string combination: ""
        Accessible.role: Accessible.StaticText
        Accessible.name: caps.combination
        spacing: 3

        Repeater {
            // The plus key itself is one cap.
            model: caps.combination === "+" ? ["+"] : caps.combination.split("+")
            delegate: Rectangle {
                width: Math.max(height, cap.implicitWidth + 10)
                height: DesktopTheme.scaled(20)
                radius: DesktopTheme.radius.sm
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.border

                DesktopText {
                    id: cap
                    Accessible.ignored: true
                    anchors.centerIn: parent
                    text: modelData
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
            }
        }
    }

    DesktopText {
        text: group.content.title || ""
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.mutedForeground
    }

    Repeater {
        model: group.content.entries || []
        delegate: Item {
            id: shortcut
            readonly property var entry: modelData
            width: group.width
            height: Math.max(20, label.implicitHeight)

            DesktopText {
                id: label
                anchors.left: parent.left
                anchors.right: keys.left
                anchors.rightMargin: 8
                anchors.verticalCenter: parent.verticalCenter
                text: shortcut.entry.label
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.popoverForeground
            }

            Row {
                id: keys
                anchors.right: parent.right
                anchors.verticalCenter: parent.verticalCenter
                spacing: 6

                Repeater {
                    model: shortcut.entry.keys
                    delegate: Row {
                        spacing: 6

                        DesktopText {
                            visible: index > 0
                            anchors.verticalCenter: parent.verticalCenter
                            text: "or"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        KeyCaps { combination: modelData }
                    }
                }
            }
        }
    }
}
