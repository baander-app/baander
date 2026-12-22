import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Lets an administrator choose which of several duplicate albums to keep and merges another into it. One merge joins
 * two albums, so a larger group takes several. A refused merge reopens the dialog with the reason.
 */
DesktopDialog {
    id: root
    objectName: "mergeAlbumsDialog"
    property var api: null
    property var albums: []
    /** The album to keep. */
    property string targetId: ""
    property bool busy: false
    property string errorText: ""

    readonly property var target: root.albums.find(album => album.publicId === root.targetId) || null
    readonly property var source: root.target ? root.albums.find(album => album !== root.target) || null : null
    readonly property string outcome: root.source === null ? ""
        : "“" + root.source.title + "” is merged into “" + root.target.title + "” and then deleted."
            + (root.albums.length > 2 ? " The other albums stay as they are." : "")

    signal merged(string targetId, string sourceId)

    title: "Merge Duplicate Albums"
    message: "Choose which album to keep. The other album will be merged into it and then deleted."
    confirmText: root.busy ? "Merging..." : "Merge Albums"

    function openFor(albums) {
        root.albums = albums;
        root.targetId = "";
        root.errorText = "";
        root.open();
    }

    function describe(album) {
        const artists = helper.arrayOf(album.artists).map(artist => artist.name).join(", ");
        return [album.year, artists, album.label, album.barcode].filter(part => part).join(" · ");
    }

    onAccepted: {
        if (root.busy || root.source === null) return;
        const targetId = root.targetId;
        const sourceId = root.source.publicId;
        root.busy = true;
        root.errorText = "";
        helper.post("/api/albums/merge", { targetPublicId: targetId, sourcePublicId: sourceId }, response => {
            root.busy = false;
            if (helper.ok(response)) {
                root.merged(targetId, sourceId);
                return;
            }
            root.errorText = helper.errorMessage(response, "The albums could not be merged.");
            // A popup that is still closing does not open.
            Qt.callLater(root.open);
        });
    }

    Binding {
        target: root.confirmButton
        property: "enabled"
        value: !root.busy && root.source !== null
    }

    MusicApi { id: helper; api: root.api }

    contentComponent: Column {
        width: parent ? parent.width : 420
        spacing: 8

        DesktopText {
            width: parent.width
            visible: root.errorText.length > 0
            text: root.errorText
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            text: "Album to keep"
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        Repeater {
            model: root.albums
            delegate: Row {
                width: parent.width
                spacing: 8
                DesktopArtwork {
                    anchors.verticalCenter: parent.verticalCenter
                    width: 44
                    height: 44
                    iconName: "album"
                    source: modelData.coverImage ? "/api/images/" + modelData.coverImage.publicId + "/file" : ""
                }
                DesktopListRow {
                    objectName: "mergeAlbum-" + modelData.publicId
                    width: parent.width - 52
                    title: String(modelData.title || "")
                    // modelData is a converted copy, in which `artists` is no JavaScript array.
                    subtitle: root.describe(root.albums[index])
                    selected: root.targetId === modelData.publicId
                    iconName: selected ? "check" : ""
                    onClicked: root.targetId = modelData.publicId
                }
            }
        }

        DesktopText {
            width: parent.width
            visible: root.outcome.length > 0
            text: root.outcome
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.popoverForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }
}
