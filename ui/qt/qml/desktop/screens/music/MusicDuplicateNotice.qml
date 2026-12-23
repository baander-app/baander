import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Tells an administrator that the library holds albums that look like this one, and merges them. A failed read shows
 * nothing: the page is complete without the notice.
 */
Item {
    id: root
    property var client: null
    property var api: null
    property string albumId: ""
    property bool isAdmin: false
    property bool dismissed: false

    /** This album first: when another one is kept, this is the album that is merged into it. */
    readonly property var albums: duplicatesRead.rows
    readonly property int duplicateCount: root.albums.filter(album => album.publicId !== root.albumId).length
    readonly property bool shown: root.duplicateCount > 0 && !root.dismissed
    readonly property alias read: duplicatesRead
    readonly property alias text: label.text
    readonly property alias mergeDialog: mergeDialog

    signal merged(string targetId, string sourceId)

    // It stays visible without a height, because the core reads nothing for it while it is hidden.
    implicitHeight: root.shown ? Math.max(label.implicitHeight, actions.height) + 16 : 0
    height: implicitHeight

    ClientRead {
        id: duplicatesRead
        client: root.client
        name: root.isAdmin && root.albumId.length > 0 ? "library.albumDuplicates" : ""
        parameters: ({ publicId: root.albumId })
    }

    Rectangle {
        anchors.fill: parent
        visible: root.shown
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.secondary
        border.color: DesktopTheme.color.warning
        border.width: 1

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
    }

    MusicMergeAlbumsDialog {
        id: mergeDialog
        parent: Overlay.overlay
        client: root.client
        onMerged: (targetId, sourceId) => {
            DesktopToasts.success("The albums have been merged.");
            root.merged(targetId, sourceId);
            duplicatesRead.retry();
        }
    }
}
