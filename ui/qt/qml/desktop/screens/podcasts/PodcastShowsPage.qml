import QtCore
import QtQuick
import QtQuick.Dialogs
import Baander.Desktop.Components

/** Every show of the member's libraries, with a search, an order and pages. */
CoverListPage {
    id: root
    property var files: typeof desktopFiles !== "undefined" ? desktopFiles : null
    /** The file with the member's own subscriptions, until its place is chosen. */
    property string exported: ""

    routeName: "podcasts.shows"
    title: "All shows"
    things: "shows"
    orders: [{ value: "title_asc", label: "Title" }, { value: "latest_desc", label: "Newest episode" }]
    emptyTitle: "No podcasts yet"
    emptyDescription: subscribing.emptyText
    emptyActionText: subscribing.emptyActionText
    actionText: subscribing.offered ? "Subscribe" : ""
    sideActionText: subscribing.canExport ? "Save my subscriptions" : ""
    notFoundTitle: "No show found"
    notFoundDescription: "No show has these words in its title or the name of its author."
    delegate: PodcastShowCard {
        show: JSON.parse(model.json)
        router: root.router
        corrections: podcastCorrections
    }
    lines: PodcastListLines {
        id: listLines
        width: parent ? parent.width : 0
        client: root.client
        list: subscribing.list
    }

    readonly property alias subscribing: subscribing
    readonly property alias listLines: listLines
    readonly property alias exportDialog: exportDialog
    onActionRequested: subscribing.start()
    onSideActionRequested: root.exportList()
    onEmptyActionRequested: subscribing.leadOn()

    function exportList() {
        if (actions.busy || exportDialog.visible) return;
        actions.call("podcasts.exportList", {}, answer => {
            if (!answer.ok) return DesktopToasts.refused(answer);
            root.exported = answer.text;
            exportDialog.selectedFile = exportDialog.currentFolder + "/podcasts.opml";
            exportDialog.open();
        });
    }

    function saveList(file) {
        if (root.files.writeText(file, root.exported).ok) DesktopToasts.success("Saved " + decodeURIComponent(String(file).split("/").pop()) + ".");
        else DesktopToasts.error("Your subscriptions could not be saved. Try again.");
    }

    ClientActions { id: actions; client: root.client }

    FileDialog {
        id: exportDialog
        title: "Save my subscriptions"
        fileMode: FileDialog.SaveFile
        currentFolder: StandardPaths.writableLocation(StandardPaths.DocumentsLocation)
        nameFilters: ["Podcast lists (*.opml)"]
        defaultSuffix: "opml"
        onAccepted: root.saveList(selectedFile)
    }

    PodcastSubscribing {
        id: subscribing
        client: root.client
        auth: root.auth
        router: root.router
        onClosed: root.leaveEmptyState()
    }

    PodcastCorrections {
        id: podcastCorrections
        client: root.client
        auth: root.auth
    }
}
