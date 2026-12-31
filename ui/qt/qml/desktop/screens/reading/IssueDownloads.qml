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
    /** The kind of its file, such as `pdf` or `cbz`. */
    readonly property string fileType: root.asked ? root.asked.fileType : ""

    readonly property FileDialog dialog: FileDialog {
        title: "Download the file"
        fileMode: FileDialog.SaveFile
        currentFolder: StandardPaths.writableLocation(StandardPaths.DownloadLocation)
        nameFilters: [root.fileType.toUpperCase() + " (*." + root.fileType + ")"]
        defaultSuffix: root.fileType
        onAccepted: root.save(root.asked, selectedFile)
    }
    /** The client of the account in the shell. */
    property var client: null
    readonly property ClientActions actions: ClientActions { client: root.client }

    function isRunning(issue) { return issue ? root.running.indexOf(issue.publicId) >= 0 : false; }

    function ask(issue) {
        root.asked = issue;
        root.dialog.selectedFile = root.dialog.currentFolder + "/" + encodeURIComponent(issue.fileName);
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
