import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The small picture of a page on the paper of the reader. Its place keeps the proportions of the page whether the picture is there or not. */
Item {
    id: root
    property string issueId: ""
    /** As the client core describes a page of the overview: its `page`, `aspect`, `picture` and whether that `failed`. */
    property var row: ({})
    property string paper: ""
    property real pixelRatio: 1
    readonly property alias picture: picture

    height: Math.round(width / (root.row.aspect || 1))

    DesktopSkeleton {
        anchors.fill: parent
        visible: !picture.drawn
        animated: root.row.failed !== true
        radius: 0
    }

    ReaderImage {
        id: picture
        anchors.fill: parent
        issueId: root.issueId
        page: root.row.page || 0
        drawnWidth: root.row.picture || 0
        paper: root.paper
        pixelRatio: root.pixelRatio
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: -1
        color: "transparent"
        border.width: 1
        border.color: DesktopTheme.color.border
    }
}
