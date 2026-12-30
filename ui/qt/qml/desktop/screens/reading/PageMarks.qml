pragma Singleton
import QtQuick
import Baander.Desktop.Components

/**
 * What a member does with a bookmark, and the notices of it. It belongs to no page, so that a bookmark can still be brought
 * back when the reader has closed meanwhile.
 */
QtObject {
    id: root
    /** The client of the account in the shell. */
    property var client: null
    readonly property ClientActions actions: ClientActions { client: root.client }

    /** The last notice, which the next one replaces: its button is about a bookmark that has changed since. */
    property string notice: ""

    /** The shell opens the note of this bookmark, which has its `issueId`, `page` and `note`. */
    signal noteRequested(var mark)

    function tell(text, actionText, action) {
        DesktopToasts.dismiss(root.notice);
        root.notice = text;
        if (action) DesktopToasts.offer(text, actionText, action);
        else DesktopToasts.show(text, "info");
    }

    function set(issueId, page) {
        root.actions.call("reading.setBookmark", { issueId: issueId, page: page }, answer => {
            if (!answer.ok) return DesktopToasts.refused(answer);
            root.tell(answer.value.message, "Add a note", () => root.noteRequested({ issueId: issueId, page: page, note: "" }));
        });
    }

    /** `note` is what Undo brings back, which the client core knows itself only while the issue is open. */
    function remove(issueId, page, note) {
        root.actions.call("reading.removeMark", { issueId: issueId, page: page, note: note || "" }, answer => {
            if (!answer.ok) return DesktopToasts.refused(answer);
            const before = answer.value.restore;
            root.tell(answer.value.message, "Undo", () => root.bringBack(before));
        });
    }

    /** `before` is what the client core has answered to the removal. */
    function bringBack(before) {
        root.actions.call("reading.setBookmark", before, answer => {
            if (!answer.ok) DesktopToasts.refused(answer, "Try again", () => root.bringBack(before));
        });
    }

    /** Calls `answered` with the reason, which belongs beside what was written, or with an empty one. */
    function saveNote(mark, note, answered) {
        root.actions.call("reading.setBookmark", { issueId: mark.issueId, page: mark.page, note: note }, answer => {
            if (answer.ok) root.tell(answer.value.message);
            answered(answer.ok ? "" : answer.error);
        });
    }
}
