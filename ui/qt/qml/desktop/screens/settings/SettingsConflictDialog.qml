import QtQuick
import Baander.Desktop.Components

/** Asks which side of a preferences save to keep that the server refused for a newer version. */
DesktopDialog {
    id: root

    /**
     * The refused save, or null: `{ response, keep(version), adopt() }`. `keep` saves the local side
     * again over the version it is given, `adopt` reads and applies the server's side.
     */
    property var conflict: null
    readonly property int serverVersion: root.conflict ? root.conflict.response.data.error.details.currentVersion : 0

    title: "Settings conflict"
    message: "These settings were updated on another device (version " + root.serverVersion
        + "). Which version do you want to keep?"
    confirmText: "Keep my changes"
    cancelText: "Use server version"

    onConflictChanged: {
        if (root.conflict) root.open()
        else root.close()
    }
    onAccepted: if (root.conflict) root.conflict.keep(root.serverVersion)
    onRejected: if (root.conflict) root.conflict.adopt()
}
