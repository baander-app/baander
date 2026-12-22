import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Tells an administrator that the library holds albums that look like this one, and merges them. A failed read shows
 * nothing: the page is complete without the notice.
 */
Rectangle {
    id: root
    property var api: null
    property string albumId: ""
    property bool isAdmin: false
    property var albums: []
    property bool dismissed: false

    readonly property int duplicateCount: root.albums.filter(album => album.publicId !== root.albumId).length
    readonly property alias text: label.text
    readonly property alias mergeDialog: mergeDialog
    readonly property string wanted: root.isAdmin && root.api ? root.albumId : ""

    signal merged(string targetId, string sourceId)

    visible: root.duplicateCount > 0 && !root.dismissed
    implicitHeight: Math.max(label.implicitHeight, actions.height) + 16
    height: implicitHeight
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.secondary
    border.color: DesktopTheme.color.warning
    border.width: 1

    onWantedChanged: root.load()

    function load() {
        const albumId = root.wanted;
        root.albums = [];
        if (albumId.length === 0) return;
        helper.get("/api/albums/" + encodeURIComponent(albumId) + "/duplicates", null, response => {
            if (albumId !== root.wanted || !helper.ok(response)) return;
            const albums = helper.arrayOf(helper.payload(response)).reduce((all, group) => all.concat(helper.arrayOf(group.albums)), []);
            const distinct = albums.filter((album, i) => albums.findIndex(other => other.publicId === album.publicId) === i);
            // This album first: when another one is kept, this is the album that is merged into it.
            root.albums = distinct.filter(album => album.publicId === albumId)
                .concat(distinct.filter(album => album.publicId !== albumId));
        });
    }

    MusicApi { id: helper; api: root.api }

    DesktopIcon {
        id: icon
        x: 12
        anchors.verticalCenter: parent.verticalCenter
        name: "warning"
        size: 16
        tone: "warning"
    }

    DesktopText {
        id: label
        anchors.left: icon.right
        anchors.leftMargin: 10
        anchors.right: actions.left
        anchors.rightMargin: 8
        anchors.verticalCenter: parent.verticalCenter
        text: root.duplicateCount + " potential duplicate" + (root.duplicateCount === 1 ? "" : "s")
            + " found for this album. Review and merge if needed."
        typeRole: DesktopTheme.text.bodySm
        color: DesktopTheme.color.foreground
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }

    Row {
        id: actions
        anchors.right: parent.right
        anchors.rightMargin: 8
        anchors.verticalCenter: parent.verticalCenter
        spacing: 4

        DesktopButton {
            objectName: "musicDuplicateReview"
            text: "Review Duplicates"
            size: "sm"
            variant: "ghost"
            onClicked: mergeDialog.openFor(root.albums)
        }

        DesktopIconButton {
            objectName: "musicDuplicateDismiss"
            iconName: "close"
            tooltip: "Dismiss"
            size: "iconSm"
            variant: "ghost"
            onClicked: root.dismissed = true
        }
    }

    MusicMergeAlbumsDialog {
        id: mergeDialog
        parent: root.parent
        api: root.api
        onMerged: (targetId, sourceId) => {
            DesktopToasts.success("The albums have been merged.");
            root.merged(targetId, sourceId);
            root.load();
        }
    }
}
