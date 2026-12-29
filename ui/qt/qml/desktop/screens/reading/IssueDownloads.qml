pragma Singleton
import QtCore
import QtQuick
import QtQuick.Dialogs
import Baander.Desktop.Components

/**
 * Saves the original file of an issue where the person chooses. It belongs to no page, because a file of 200 MB goes on
 * arriving after the reader has closed.
 */
QtObject {
    id: root
    /** The issues whose files are on their way. */
    property var running: []
    /** The issue that the open dialog asks for. */
    property var asked: null

    readonly property FileDialog dialog: FileDialog {
        title: "Download the PDF"
        fileMode: FileDialog.SaveFile
        currentFolder: StandardPaths.writableLocation(StandardPaths.DownloadLocation)
        nameFilters: ["PDF (*.pdf)"]
        defaultSuffix: "pdf"
        onAccepted: root.save(root.asked, selectedFile)
    }
    /** The client of the account in the shell. */
    property var client: null
    readonly property ClientActions actions: ClientActions { client: root.client }

    function isRunning(issue) { return issue ? root.running.indexOf(issue.publicId) >= 0 : false; }

    function ask(issue) {
        root.asked = issue;
        // A slash would lead into another folder, and the other signs are refused by some systems.
        const name = issue.fullName.replace(/[\\/:*?"<>|]/g, "-") + ".pdf";
        root.dialog.selectedFile = root.dialog.currentFolder + "/" + encodeURIComponent(name);
        root.dialog.open();
    }

    function save(issue, file) {
        root.running = root.running.concat([issue.publicId]);
        root.actions.saveTo("reading.saveFile", { issueId: issue.publicId }, file, answer => {
            root.running = root.running.filter(id => id !== issue.publicId);
            if (answer.ok) DesktopToasts.success("Saved " + issue.fullName + ".");
            else DesktopToasts.refused(answer);
        });
    }
}
