import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The full address of a party or of a party room, to select or to copy. */
Item {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string partyId: ""
    property string roomId: ""
    property string label: ""
    /** What the button is called for a screen reader where a page has several. */
    property string accessibleName: ""
    property string address: ""
    property string errorMessage: ""
    readonly property alias field: field
    readonly property alias copyButton: copyButton
    readonly property alias copied: copiedTimer.running

    implicitHeight: column.implicitHeight

    function read() {
        const target = root.roomId.length > 0 ? { roomId: root.roomId } : { publicId: root.partyId };
        root.address = "";
        if (!root.client || root.roomId.length === 0 && root.partyId.length === 0) return;
        actions.call("party.link", target, function(reply) {
            root.address = reply.ok ? reply.value.address : "";
            root.errorMessage = reply.error;
        });
    }

    function copy() {
        clipboard.text = root.address;
        clipboard.selectAll();
        clipboard.copy();
        copiedTimer.restart();
    }

    onPartyIdChanged: Qt.callLater(root.read)
    onRoomIdChanged: Qt.callLater(root.read)
    onClientChanged: Qt.callLater(root.read)
    Component.onCompleted: Qt.callLater(root.read)

    ClientActions {
        id: actions
        client: root.client
    }

    // The clipboard is reached through a text item.
    TextEdit {
        id: clipboard
        visible: false
        textFormat: TextEdit.PlainText
    }

    Timer {
        id: copiedTimer
        interval: 2000
    }

    Column {
        id: column
        width: parent.width
        spacing: 4

        DesktopText {
            width: parent.width
            visible: root.label.length > 0
            text: root.label
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        Row {
            width: parent.width
            spacing: 8

            DesktopTextField {
                id: field
                objectName: "partyLinkAddress"
                accessibleName: root.label.length > 0 ? root.label : "Link"
                width: Math.max(0, parent.width - copyButton.width - parent.spacing)
                readOnly: true
                text: root.address
                // Where the field is narrow, it shows the start.
                onTextChanged: field.input.cursorPosition = 0
            }

            DesktopButton {
                id: copyButton
                objectName: "partyLinkCopy"
                anchors.verticalCenter: parent.verticalCenter
                text: root.copied ? "Link copied" : "Copy link"
                Accessible.name: root.copied || root.accessibleName.length === 0 ? text : root.accessibleName
                size: "sm"
                variant: "outline"
                enabled: root.address.length > 0
                onClicked: root.copy()
            }
        }

        DesktopText {
            width: parent.width
            visible: root.errorMessage.length > 0
            text: root.errorMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }
}
