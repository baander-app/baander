import QtQuick
import QtQuick.Controls.Basic
import Baander.Desktop.Components

/** The question before a subscription ends, which takes the show from everybody who can open its library. */
Item {
    id: root
    property var client: null
    property string showId: ""
    /** What the client core asks: `question`, `text` and the words of both buttons. */
    property var words: ({})

    readonly property alias dialog: dialog
    readonly property alias busy: actions.busy

    signal ended()

    /** `show` as `podcasts.show` has it. */
    function start(show) {
        root.showId = show.publicId;
        // The name of the library is among those that take podcasts.
        actions.call("podcasts.subscriptions", {}, answer => {
            actions.call("podcasts.endQuestion", { show: show, libraries: answer.ok ? answer.value.value.libraries : [] }, asked => {
                root.words = asked.value;
                dialog.open();
            });
        });
    }

    function end() {
        actions.call("podcasts.endSubscription", { showId: root.showId }, answer => {
            if (answer.ok) root.ended();
            else DesktopToasts.refused(answer);
        });
    }

    ClientActions { id: actions; client: root.client }

    DesktopDialog {
        id: dialog
        objectName: "endSubscriptionDialog"
        parent: Overlay.overlay
        title: String(root.words.question || "")
        message: String(root.words.text || "")
        confirmText: String(root.words.confirmText || "")
        cancelText: String(root.words.cancelText || "")
        danger: true
        onAccepted: root.end()
    }
}
