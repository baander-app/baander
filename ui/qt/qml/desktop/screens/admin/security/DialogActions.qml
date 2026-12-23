import QtQuick
import Baander.Desktop.Components

/**
 * The operations that the dialogs of a page run. `page` has a `<state>Busy` and a `<state>Error` for each of
 * them. An accepted dialog has closed already; it opens again to say why the operation was refused.
 */
ClientActions {
    id: root
    required property var page

    function run(dialog, state, name, parameters, done) {
        if (root.page[state + "Busy"]) return;
        root.page[state + "Busy"] = true;
        root.page[state + "Error"] = "";
        root.call(name, parameters, function(answer) {
            root.page[state + "Busy"] = false;
            if (answer.ok) return done(answer.value);
            root.page[state + "Error"] = answer.error;
            root.reopen(dialog);
        });
    }

    function reopen(dialog) {
        Qt.callLater(function() { if (!dialog.opened) dialog.open(); });
    }
}
