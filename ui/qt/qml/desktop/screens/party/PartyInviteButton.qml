import QtQuick
import Baander.Desktop.Components

/**
 * "Invite people" beside the controls of a player: turns what plays into a party from where it is, for an
 * account that may host one.
 */
Item {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: null
    /** Something plays here that a party could go on with. */
    property bool offered: false
    /** Returns the `playback` that `party.start` takes, at the moment the button is pressed. */
    property var readPlayback: function() { return null }
    property string size: "icon"
    readonly property alias button: button
    readonly property alias entry: entry

    signal entered(string partyId)
    signal refused(var answer)

    visible: root.offered
    width: button.visible ? button.width : 0
    height: button.height

    ClientRead {
        id: hostingRead
        client: root.client
        name: "party.hosting"
        active: root.offered
    }

    PartyEntry {
        id: entry
        client: root.client
        controller: root.controller
        onEntered: partyId => root.entered(partyId)
        onRefused: answer => root.refused(answer)
    }

    DesktopIconButton {
        id: button
        objectName: "partyInviteButton"
        visible: hostingRead.value !== null && hostingRead.value.mayHost
        enabled: !entry.busy
        iconName: "user-plus"
        tooltip: "Invite people"
        size: root.size
        variant: "ghost"
        onClicked: entry.start({ playback: root.readPlayback() })
    }
}
