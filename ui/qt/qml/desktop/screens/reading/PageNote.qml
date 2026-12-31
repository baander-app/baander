import QtQuick
import Baander.Desktop.Components

/** Writes the note of a bookmark or a highlight, or of selected words, which become a highlight with it. */
CorrectionDialog {
    id: root
    property var mark: ({})
    /** The note as it was when the dialog opened. */
    property string before: ""

    objectName: "pageNote"
    title: root.mark.title || "Page " + root.mark.page
    saveText: "Save"
    ready: true
    form: DesktopTextArea {
        objectName: "pageNoteText"
        label: "Note"
        text: root.before
        readOnly: root.saving
        Component.onCompleted: area.cursorPosition = area.length
    }

    function write(mark) {
        root.mark = mark;
        root.before = String(mark.note || "");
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
            if (refusal.length === 0) root.close();
        });
    }
    onCancelRequested: root.close()
}
