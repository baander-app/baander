import QtQuick

/**
 * One frame of a title's timeline contact sheet: the cell that shows `time`, scaled to the item.
 * `preview` holds the sheet's `path`, the seconds between frames in `interval`, the number of
 * frames in `count` and of `columns`; times after the last frame show that frame.
 */
Item {
    id: root
    property var preview: ({})
    property real time: 0

    readonly property int count: Number(root.preview.count || 0)
    readonly property int columns: Math.max(1, Number(root.preview.columns || 1))
    readonly property real interval: Number(root.preview.interval || 0)
    readonly property int frame: root.count > 0 && root.interval > 0
        ? Math.min(root.count - 1, Math.max(0, Math.floor(root.time / root.interval))) : 0
    readonly property int column: root.frame % root.columns
    readonly property int row: Math.floor(root.frame / root.columns)
    readonly property bool ready: root.count > 0 && root.interval > 0 && sheet.status === Image.Ready
    readonly property alias sheet: sheet

    clip: true

    Image {
        id: sheet
        readonly property string path: String(root.preview.path || "")
        x: -root.column * root.width
        y: -root.row * root.height
        width: root.columns * root.width
        height: Math.ceil(root.count / root.columns) * root.height
        source: path.length > 0 && typeof desktopClient !== "undefined" && desktopClient !== null
                && typeof desktopClient.imageSource === "function" ? desktopClient.imageSource(path) : path
        asynchronous: true
    }
}
