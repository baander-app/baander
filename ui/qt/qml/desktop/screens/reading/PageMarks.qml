pragma Singleton
import QtQuick
import Baander.Desktop.Components

/**
 * What a member does with a bookmark or a highlight, and the notices of it. It belongs to no page, so that a mark can still
 * be brought back when the reader has closed meanwhile.
 *
 * A mark here has its `kind`, `bookmark` or `highlight`, with the `issueId`, the `page`, the `markId` of a highlight and the
 * `note`. One in a book has the `bookId`, its `key`, and its `markId` once the server has it. The kind `words` stands for the
 * selected words of the open issue or book, which become a highlight.
 */
QtObject {
    id: root
    /** The client of the account in the shell. */
    property var client: null
    readonly property ClientActions actions: ClientActions { client: root.client }

    /** The last notice, which the next one replaces: its button is about a mark that has changed since. */
    property string notice: ""

    /** Words that get a note become a highlight in this colour. */
    readonly property string colourOfNotes: "yellow"

    /** The shell opens the note of this mark. */
    signal noteRequested(var mark)

    /** A colour alone has no words to say. */
    function tell(text, actionText, action) {
        if (!text) return;
        DesktopToasts.dismiss(root.notice);
        root.notice = text;
        if (action) DesktopToasts.offer(text, actionText, action);
        else DesktopToasts.show(text, "info");
    }

    function setBookmark(issueId, page) {
        root.actions.call("reading.setBookmark", { issueId: issueId, page: page }, answer => {
            if (!answer.ok) return DesktopToasts.refused(answer);
            root.tell(answer.value.message, "Add a note", () => root.noteRequested({ kind: "bookmark", issueId: issueId, page: page, note: "" }));
        });
    }

    /** Sets a bookmark in the open book, or takes those in sight away. */
    function switchBookmark() {
        root.actions.call("books.switchBookmark", {}, answer => {
            if (!answer.ok) return DesktopToasts.refused(answer);
            const { message, mark, restore } = answer.value;
            if (mark) root.tell(message, mark.noteText, () => root.noteRequested(mark));
            else root.tell(message, "Undo", () => root.bringBack(restore));
        });
    }

    /** Colours the selected words, or changes the colour of a highlight. */
    function colour(mark, color) {
        const [name, parameters] = mark.kind === "words" ? [mark.bookId ? "books.highlight" : "reading.highlight", { color: color }]
            : mark.bookId ? ["books.changeMark", { bookId: mark.bookId, key: mark.key, markId: mark.markId || "", color: color }]
            : ["reading.changeMark", { issueId: mark.issueId, markId: mark.markId, color: color }];
        root.actions.call(name, parameters, answer => {
            if (answer.ok) root.tell(answer.value.message);
            else DesktopToasts.refused(answer);
        });
    }

    function remove(mark) {
        // The client core knows the note of a bookmark itself only while the issue is open.
        const which = mark.bookId ? { bookId: mark.bookId, key: mark.key, markId: mark.markId || "" }
            : mark.kind === "highlight" ? { issueId: mark.issueId, markId: mark.markId }
            : { issueId: mark.issueId, page: mark.page, note: mark.note || "" };
        root.actions.call(mark.bookId ? "books.removeMark" : "reading.removeMark", which, answer => {
            if (!answer.ok) return DesktopToasts.refused(answer);
            const before = answer.value.restore;
            root.tell(answer.value.message, "Undo", () => root.bringBack(before));
        });
    }

    /** `before` is what the client core has answered to the removal. */
    function bringBack(before) {
        root.actions.call(before.bookId ? "books.restoreMarks" : "reading.restoreMark", before, answer => {
            if (!answer.ok) DesktopToasts.refused(answer, "Try again", () => root.bringBack(before));
            else if (before.bookId) root.tell(answer.value.message);
        });
    }

    /** Calls `answered` with the reason, which belongs beside what was written, or with an empty one. */
    function saveNote(mark, note, answered) {
        const [name, parameters] = mark.kind === "words" ? [mark.bookId ? "books.highlight" : "reading.highlight", { color: root.colourOfNotes, note: note }]
            : mark.bookId ? ["books.changeMark", { bookId: mark.bookId, key: mark.key, markId: mark.markId || "", note: note }]
            : mark.kind === "highlight" ? ["reading.changeMark", { issueId: mark.issueId, markId: mark.markId, note: note }]
            : ["reading.setBookmark", { issueId: mark.issueId, page: mark.page, note: note }];
        root.actions.call(name, parameters, answer => {
            if (answer.ok) root.tell(answer.value.message);
            answered(answer.ok ? "" : answer.error);
        });
    }
}
