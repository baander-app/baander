import QtQuick
import QtQuick.Controls.Basic
import Baander.Desktop.Components

/**
 * Joins a party or starts one, and plays it on this device. An account that takes part in another party is
 * asked first, because entering leaves that one.
 */
Item {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    /** AppController, whose `party` plays the party here. */
    property var controller: null

    property string operation: ""
    property var parameters: ({})
    readonly property bool starts: root.operation === "party.start"
    readonly property alias busy: actions.busy
    /** Made when it first opens. */
    readonly property var switchDialog: switchLoader.item

    signal entered(string partyId)
    /** `answer` is that of the operation. */
    signal refused(var answer)
    /** The person stays in the other party. */
    signal cancelled()

    function join(partyId) { root.enter("party.join", { publicId: partyId }); }

    /** `parameters` are those of `party.start`. */
    function start(parameters) { root.enter("party.start", parameters); }

    function enter(operation, parameters) {
        root.operation = operation;
        root.parameters = parameters;
        root.send(parameters);
    }

    function send(parameters) {
        actions.call(root.operation, parameters, function(reply) {
            if (reply.ok) {
                if (root.controller && root.controller.party) root.controller.party.enter(reply.value.publicId);
                root.entered(reply.value.publicId);
            } else if (reply.reason === "party_in_another_party" && parameters.leaveOther !== true) {
                switchLoader.active = true;
                root.switchDialog.open();
            } else {
                root.refused(reply);
            }
        });
    }

    ClientActions {
        id: actions
        client: root.client
    }

    Loader {
        id: switchLoader
        active: false
        sourceComponent: DesktopDialog {
            objectName: "partySwitchDialog"
            parent: Overlay.overlay
            title: root.starts ? "Leave the party to start a new one?" : "Leave the party to join this one?"
            message: "You can be in one party at a time. Leaving it stops the party on all your devices."
            confirmText: root.starts ? "Leave and start" : "Leave and join"
            onAccepted: root.send(Object.assign({}, root.parameters, { leaveOther: true }))
            onRejected: root.cancelled()
        }
    }
}
