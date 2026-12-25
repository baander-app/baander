import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What a party that has just ended played, over the page that the person is on. */
DesktopPopup {
    id: root
    accessibleName: "Party recap"
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string partyId: ""
    property bool endedByAdministrator: false
    readonly property alias panel: panel

    function show(partyId, endedByAdministrator) {
        root.partyId = partyId;
        root.endedByAdministrator = endedByAdministrator;
        root.open();
    }

    objectName: "partyRecapDialog"
    parent: Overlay.overlay
    anchors.centerIn: parent
    width: parent ? Math.min(560, parent.width - 48) : 560
    height: Math.min(panel.contentHeight + 10, 640, parent ? parent.height - 48 : 640)
    padding: 1
    modal: true
    focus: true
    closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutside

    background: Rectangle {
        color: DesktopTheme.color.background
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.xl
    }

    contentItem: Item {
        PartyRecapPanel {
            id: panel
            // The panel's own background would cover the round corners.
            anchors.margins: 4
            client: root.client
            sessionId: root.partyId
            endedByAdministrator: root.endedByAdministrator
            onCloseRequested: root.close()
        }
    }

    onOpened: panel.focusInitial()
}
