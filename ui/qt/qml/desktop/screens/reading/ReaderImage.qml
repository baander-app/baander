import QtQuick

/** The picture of a page in one of the widths that the server draws. The client core has its bytes. */
Image {
    id: root
    property string issueId: ""
    property int page: 0
    /** The width that is there, 0 for none. */
    property int drawnWidth: 0
    /** The paper that the page is shown on, as the client core names it. */
    property string paper: ""
    /** The highlights of the page, which are part of its picture where the paper takes them as ink. */
    property var highlights: []
    /** The keys of those that the picture has which is seen now. A new one is in the next picture. */
    property var inked: []
    property real pixelRatio: 1
    /** Whether the page keeps its size, so that its picture may be made for that size. */
    property bool rests: true
    /** The size that the picture is made for: letters are clear only when a point of it is one of the screen. */
    property size madeFor: Qt.size(0, 0)
    /** Whether there is a picture to see, which is the one before while another is made. */
    property bool drawn: false

    readonly property string colours: PagePaper.coloursOf(root.paper)
    readonly property string marks: PagePaper.marksOf(root.paper, root.highlights)

    visible: root.drawn
    source: root.drawnWidth > 0 && root.madeFor.width > 0
        ? "image://pages/" + [encodeURIComponent(root.issueId), root.page, root.drawnWidth, root.colours || "-"].concat(root.marks || []).join("/") : ""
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

    onStatusChanged: {
        if (root.status === Image.Loading) return;
        root.drawn = root.status === Image.Ready;
        root.inked = root.drawn && root.marks.length > 0 ? root.highlights.map(mark => mark.key) : [];
    }
    onDrawnWidthChanged: root.make()
    onWidthChanged: Qt.callLater(root.make)
    onHeightChanged: Qt.callLater(root.make)
    onPixelRatioChanged: root.make()
    onRestsChanged: root.make()
}
