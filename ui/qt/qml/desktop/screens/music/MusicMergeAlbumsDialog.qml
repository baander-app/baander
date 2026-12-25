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
    property var client: null
    property var albums: []
    /** The album to keep. */
    property string targetId: ""
    property bool busy: false
    property string errorText: ""

    /** The albums in words, and what a merge would do with the album to keep. */
    readonly property var choice: {
        let choice = { albums: [], mergedId: null, outcome: "" };
        if (actions.client !== null) {
            actions.call("albums.mergeChoice", { albums: root.albums, keptId: root.targetId }, result => { choice = result.value; });
        }
        return choice;
    }
    readonly property string outcome: root.choice.outcome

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

    onAccepted: {
        if (root.busy || root.choice.mergedId === null) return;
        const targetId = root.targetId;
        const sourceId = root.choice.mergedId;
        root.busy = true;
        root.errorText = "";
        actions.call("albums.merge", { targetPublicId: targetId, sourcePublicId: sourceId }, result => {
            root.busy = false;
            if (result.ok) {
                root.merged(targetId, sourceId);
                return;
            }
            root.errorText = result.error;
            // A popup that is still closing does not open.
            Qt.callLater(root.open);
        });
    }

    Binding {
        target: root.confirmButton
        property: "enabled"
        value: !root.busy && root.choice.mergedId !== null
    }

    ClientActions { id: actions; client: root.client }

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

        ArrowGroup {}

        Repeater {
            model: root.choice.albums
            delegate: Row {
                width: parent.width
                spacing: 8
                DesktopArtwork {
                    anchors.verticalCenter: parent.verticalCenter
                    width: 44
                    height: 44
                    iconName: "album"
                    source: modelData.coverUrl
                }
                DesktopListRow {
                    objectName: "mergeAlbum-" + modelData.publicId
                    width: parent.width - 52
                    title: String(modelData.title || "")
                    subtitle: modelData.details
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
