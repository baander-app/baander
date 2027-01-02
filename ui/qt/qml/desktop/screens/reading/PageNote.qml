import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Writes the note of a bookmark or a highlight, or of selected words, which become a highlight with it. The passage stands above
 * the field, and the pages behind stay as they are. What was typed and not saved is there again the next time, and says so, as
 * long as the note itself is still the same.
 */
CorrectionDialog {
    id: root
    property var mark: ({})
    /** The note as it was when the dialog opened. */
    property string before: ""
    /** What the field begins with. */
    property string beginning: ""
    /** Whether it is what was typed and not saved. */
    property bool unsaved: false
    /** For each mark the note `before` and the `text` that was typed. */
    property var drafts: ({})
    /** The words that the note belongs to. A bookmark has none. */
    readonly property string passage: root.mark.kind === "bookmark" ? "" : String(root.mark.text || "")

    objectName: "pageNote"
    title: root.mark.title || "Page " + root.mark.page
    saveText: "Save"
    ready: true
    leavesPages: true
    asideText: root.mark.kind === "bookmark" ? "Remove the bookmark" : ""
    form: Column {
        property alias text: note.text
        readonly property alias area: note.area
        readonly property alias passageText: passage
        readonly property alias draftRow: draftRow
        readonly property alias discardButton: discardButton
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
            area.Accessible.description: [root.passage, root.unsaved ? draftText.text : ""].filter(text => text.length > 0).join(" ")
            Component.onCompleted: area.cursorPosition = area.length
        }

        Flow {
            id: draftRow
            objectName: "pageNoteDraft"
            width: parent.width
            visible: root.unsaved
            spacing: 8

            DesktopText {
                id: draftText
                height: discardButton.height
                text: "These words are not saved yet."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                Accessible.ignored: true
            }

            DesktopButton {
                id: discardButton
                text: "Discard them"
                size: "sm"
                variant: "link"
                enabled: !root.saving
                onClicked: {
                    note.text = root.before;
                    note.focusInput();
                    root.unsaved = false;
                }
            }
        }
    }

    /** The same for a mark that the server has yet to give an id, and for one that a list, a ribbon or the offer of a note names. */
    function keyOf(mark) {
        const which = mark.bookId ? mark.key : mark.kind === "highlight" ? mark.markId : mark.page;
        return [mark.issueId || mark.bookId, mark.kind || "bookmark", which, mark.kind === "words" ? mark.text : ""].join(" ");
    }

    /** Forgets what was typed and not saved, which the next member on this computer must not see. */
    function forget() {
        root.close();
        root.drafts = ({});
    }

    function write(mark) {
        root.mark = mark;
        root.before = String(mark.note || "");
        const draft = root.drafts[root.keyOf(mark)];
        root.unsaved = draft !== undefined && draft.before === root.before;
        root.beginning = root.unsaved ? draft.text : root.before;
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
    onAsideRequested: {
        root.formItem.text = root.before;
        root.close();
        PageMarks.remove(root.mark);
    }
    onAboutToHide: {
        const text = root.formItem.text, key = root.keyOf(root.mark);
        if (text === root.before) delete root.drafts[key];
        else root.drafts[key] = { before: root.before, text: text };
    }
}
