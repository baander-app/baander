import QtQuick
import Baander.Desktop.Components

/** Opens the party again while something else is on screen: how many take part, and for its host how many ask to. */
DesktopButton {
    id: root
    /** The party as `party.current` describes it, or null. */
    property var party: null

    objectName: "partyChip"
    visible: root.party !== null
    iconName: "users"
    text: root.party !== null ? String(root.party.members) : ""
    Accessible.name: root.party !== null ? root.party.label : ""
    size: "sm"
    variant: "outline"
    alignment: Text.AlignLeft
    width: implicitWidth + (requests.visible ? requests.width + 6 : 0)

    DesktopBadge {
        id: requests
        objectName: "partyChipRequests"
        anchors.right: parent.right
        anchors.rightMargin: 6
        anchors.verticalCenter: parent.verticalCenter
        visible: root.party !== null && root.party.requests > 0
        text: root.party !== null ? String(root.party.requests) : ""
        variant: "primary"
    }

    DesktopTooltip {
        target: root
        shown: root.hovered
        text: root.party !== null ? root.party.label : ""
    }
}
