import QtQuick
import Baander.Desktop.Components

/** Asks before all issues of a title are marked as read, with what the member loses by it. */
DesktopDialog {
    id: root
    property string publicationId: ""

    objectName: "readAllDialog"

    function ask(publication) {
        root.publicationId = publication.publicId;
        root.title = publication.readAll.title;
        root.message = publication.readAll.message;
        root.confirmText = publication.readAll.confirm;
        root.open();
    }

    onAccepted: ReadingTitles.markAllRead(root.publicationId)
}
