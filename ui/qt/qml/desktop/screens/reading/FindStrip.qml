import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Leads through the finds of a search without its list: to the one before and after, and out of the search. */
Rectangle {
    id: root
    /** `findStrip` of the reader's state, or null. */
    property var strip: null
    /** Whether it lies on the pages, above the lower bar. */
    property bool raised: false

    readonly property alias previousButton: previousButton
    readonly property alias nextButton: nextButton
    readonly property alias endButton: endButton
    readonly property alias count: count

    signal stepped(int step)
    signal ended()
    /** It has gone while it had the keys. */
    signal vanished()

    onVisibleChanged: if (!root.visible && (previousButton.activeFocus || nextButton.activeFocus || endButton.activeFocus)) root.vanished()

    implicitWidth: row.width + (root.raised ? 8 : 0)
    implicitHeight: row.height + (root.raised ? 8 : 0)
    width: implicitWidth
    height: implicitHeight
    radius: DesktopTheme.radius.md
    color: root.raised ? DesktopTheme.color.card : "transparent"
    border.width: root.raised ? 1 : 0
    border.color: DesktopTheme.color.border
    Accessible.role: Accessible.Grouping
    Accessible.name: "Finds"

    Row {
        id: row
        anchors.centerIn: parent

        DesktopIconButton {
            id: previousButton
            objectName: "findPrevious"
            iconName: "chevron-up"
            tooltip: "Previous find"
            shortcut: "Shift+F3"
            variant: "ghost"
            enabled: root.strip !== null && root.strip.hasPrevious
            onClicked: root.stepped(-1)
        }

        DesktopText {
            id: count
            objectName: "findCount"
            anchors.verticalCenter: parent.verticalCenter
            width: Math.max(DesktopTheme.scaled(72), implicitWidth + 8)
            text: root.strip !== null ? root.strip.text : ""
            typeRole: DesktopTheme.text.bodySm
            font.features: ({ "tnum": 1 })
            horizontalAlignment: Text.AlignHCenter

            DesktopAnnouncement {
                item: count
                text: count.text
                urgent: false
            }
        }

        DesktopIconButton {
            id: nextButton
            objectName: "findNext"
            iconName: "chevron-down"
            tooltip: "Next find"
            shortcut: "F3"
            variant: "ghost"
            enabled: root.strip !== null && root.strip.hasNext
            onClicked: root.stepped(1)
        }

        DesktopIconButton {
            id: endButton
            objectName: "findEnd"
            iconName: "close"
            tooltip: "End the search"
            variant: "ghost"
            onClicked: root.ended()
        }
    }
}
