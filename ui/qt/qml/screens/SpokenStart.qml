import QtQuick
import Baander.Desktop.Components

/** Starts a book or an episode for a page, which shows what of it is under way and why it failed. */
ClientActions {
    id: root
    /** The one that was asked for and does not play yet. */
    property string awaited: ""
    property string refusal: ""
    property int lastStart: 0
    property var lastAsked: []

    /** It plays, so the page can give way to what plays. */
    signal started()

    /** The same once more, after a refusal. */
    function retry() {
        root.start(...root.lastAsked);
    }

    /** Plays from this time, or without one from where the member stopped. */
    function start(publicId, seconds) {
        const start = ++root.lastStart;
        root.lastAsked = [publicId, seconds];
        root.awaited = publicId;
        root.refusal = "";
        const parameters = seconds === undefined ? { item: publicId } : { item: publicId, position: seconds };
        root.call("spoken.start", parameters, answer => {
            // Another press has taken its place.
            if (root.lastStart !== start) return;
            root.awaited = "";
            if (answer.ok) root.started();
            // Somebody has chosen something else meanwhile.
            else if (answer.code !== "overtaken") root.refusal = answer.error;
        });
    }
}
