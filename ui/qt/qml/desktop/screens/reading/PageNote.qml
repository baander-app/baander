import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Writes the note of a bookmark or a highlight, or of selected words, which become a highlight with it. The passage stands above
 * the field, and the pages behind stay as they are. What was typed and not saved is there again the next time, as long as no
 * other issue or book was written in and the note itself is still the same.
 */
CorrectionDialog {
    id: root
    property var mark: ({})
    /** The note as it was when the dialog opened. */
    property string before: ""
    /** What the field begins with. */
    property string beginning: ""
    /** The issue or book of `drafts`, and for each of its marks the note `before` and the `text` that was typed. */
    property string draftsOf: ""
    property var drafts: ({})
    /** The words that the note belongs to. A bookmark has none. */
    readonly property string passage: root.mark.kind === "bookmark" ? "" : String(root.mark.text || "")

    objectName: "pageNote"
    title: root.mark.title || "Page " + root.mark.page
    saveText: "Save"
    ready: true
    leavesPages: true
    form: Column {
        property alias text: note.text
        readonly property alias area: note.area
        readonly property alias passageText: passage
        spacing: 16

        DesktopText {
            id: passage
            objectName: "pageNotePassage"
            width: parent.width
            visible: text.length > 0
            text: root.passage
            fit: "wrap"
            maxLines: 4
            color: DesktopTheme.color.mutedForeground
        }

        DesktopTextArea {
            id: note
            objectName: "pageNoteText"
            width: parent.width
            label: "Note"
            text: root.beginning
            readOnly: root.saving
            onSubmitted: root.save()
            area.Accessible.description: root.passage
            Component.onCompleted: area.cursorPosition = area.length
        }
    }

    function keyOf(mark) { return [mark.kind || "bookmark", mark.markId || mark.key || mark.page, mark.kind === "words" ? mark.text : ""].join(" "); }

    function write(mark) {
        const item = String(mark.issueId || mark.bookId || "");
        if (item !== root.draftsOf) root.drafts = ({});
        root.draftsOf = item;
        root.mark = mark;
        root.before = String(mark.note || "");
        const draft = root.drafts[root.keyOf(mark)];
        root.beginning = draft && draft.before === root.before ? draft.text : root.before;
        root.refusal = "";
        root.saving = false;
        root.open();
    }

    onSaveRequested: {
        root.saving = true;
        root.refusal = "";
        PageMarks.saveNote(root.mark, root.formItem.text, refusal => {
            root.saving = false;
            root.refusal = refusal;
            if (refusal.length > 0) return;
            root.before = root.formItem.text;
            root.close();
        });
    }
    onCancelRequested: root.close()
    onAboutToHide: {
        const text = root.formItem.text, key = root.keyOf(root.mark);
        if (text === root.before) delete root.drafts[key];
        else root.drafts[key] = { before: root.before, text: text };
    }
}
