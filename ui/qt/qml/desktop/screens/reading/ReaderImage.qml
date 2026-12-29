import QtQuick

/** The picture of a page in one of the widths that the server draws. The client core has its bytes. */
Image {
    id: root
    property string issueId: ""
    property int page: 0
    /** The width that is there, 0 for none. */
    property int drawnWidth: 0
    property real pixelRatio: 1
    /** Whether the page keeps its size, so that its picture may be made for that size. */
    property bool rests: true
    /** The size that the picture is made for: letters are clear only when a point of it is one of the screen. */
    property size madeFor: Qt.size(0, 0)

    visible: status === Image.Ready
    source: root.drawnWidth > 0 && root.madeFor.width > 0
        ? "image://pages/" + encodeURIComponent(root.issueId) + "/" + root.page + "/" + root.drawnWidth : ""
    sourceSize: root.madeFor
    asynchronous: true
    retainWhileLoading: true
    // The client core holds the pages near the shown one, and nothing else may keep them.
    cache: false
    smooth: true
    mipmap: true

    function make() {
        if (root.drawnWidth <= 0 || root.width <= 0 || root.height <= 0) return;
        if (!root.rests && root.madeFor.width > 0) return;
        const share = Math.min(1, root.drawnWidth / root.pixelRatio / root.width);
        root.madeFor = Qt.size(Math.round(root.width * share), Math.round(root.height * share));
    }

    onDrawnWidthChanged: root.make()
    onWidthChanged: Qt.callLater(root.make)
    onHeightChanged: Qt.callLater(root.make)
    onPixelRatioChanged: root.make()
    onRestsChanged: root.make()
}
