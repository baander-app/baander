import QtCore
import QtQuick
import QtQuick.Dialogs
import Baander.Desktop.Components

/**
 * Saves original files where the person chooses. It belongs to no page, because a file of 200 MB goes on arriving after the
 * reader has closed.
 */
QtObject {
    id: root
    /** The operation of the client core, and its parameter for the id of what is saved. */
    property string operation: ""
    property string idName: ""
    /** Those whose files are on their way. */
    property var running: []
    /** What the open dialog asks for, with its `publicId`, `fullName` and `fileName`. */
    property var asked: null
    /** The kind of its file, such as `pdf` or `epub`. */
    readonly property string fileType: root.asked ? root.asked.fileName.split(".").pop() : ""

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

    function isRunning(item) { return item ? root.running.indexOf(item.publicId) >= 0 : false; }

    function ask(item) {
        root.asked = item;
        root.dialog.selectedFile = root.dialog.currentFolder + "/" + encodeURIComponent(item.fileName);
        root.dialog.open();
    }

    function save(item, file) {
        root.running = root.running.concat([item.publicId]);
        root.actions.saveTo(root.operation, { [root.idName]: item.publicId }, file, answer => {
            root.running = root.running.filter(id => id !== item.publicId);
            if (answer.ok) DesktopToasts.success("Saved " + item.fullName + ".");
            else DesktopToasts.refused(answer);
        });
    }
}
