pragma Singleton
import QtQuick
import Baander.Desktop.Components

/**
 * What a member does with a title as a whole, and the notices of it. It belongs to no page, so that all issues can still be
 * made unread again when the member has gone on to another one.
 */
QtObject {
    id: root
    /** The client of the account in the shell. */
    property var client: null
    readonly property ClientActions actions: ClientActions { client: root.client }
    readonly property bool busy: root.actions.busy

    /** The shell asks whether all issues of this title are to be marked as read. */
    signal readAllAsked(var publication)

    function setFavorite(publicationId, favorite) {
        root.actions.call("favorites.set", { kind: "publication", publicId: publicationId, favorite: favorite }, answer => {
            if (answer.ok) DesktopToasts.success(answer.value.message);
            else DesktopToasts.refused(answer);
        });
    }

    function markAllRead(publicationId) {
        root.actions.call("reading.markAllRead", { publicationId: publicationId }, answer => {
            if (!answer.ok) return DesktopToasts.refused(answer);
            const before = answer.value.restore;
            if (before) DesktopToasts.offer(answer.value.message, "Undo", () => root.undo(before));
            else DesktopToasts.show(answer.value.message, "info");
        });
    }

    /** `before` is what the client core has answered to `markAllRead`. */
    function undo(before) {
        root.actions.call("reading.undoAllRead", before, answer => {
            if (answer.ok) DesktopToasts.show(answer.value.message, "info");
            else DesktopToasts.refused(answer, "Try again", () => root.undo(before));
        });
    }
}
