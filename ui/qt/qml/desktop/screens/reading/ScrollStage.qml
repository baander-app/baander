import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Draws all pages of the open issue one below the other. The strip moves under a finger and the wheel with the physics of Qt,
 * and the client core hears where it stands. It follows when the core leads somewhere, as by a key, a jump or the zoom.
 */
Item {
    id: root
    /** The state of the reader, whose `scroll` has the strip. */
    property var reader: ({})
    property string issueId: ""
    property bool settles: false
    /** How much of the upper edge is covered, where a bookmark could not be seen. */
    property real covered: 0
    property real pixelRatio: 1
    property alias pointer: hands.pointer

    readonly property alias flickable: flick
    readonly property alias hands: hands
    readonly property alias sheets: sheets
    readonly property var scroll: root.reader.scroll || null
    /** The last place that the core has led to. */
    property int followed: -1
    /** Whether the strip moves because of the core, which knows where. */
    property bool guided: false

    signal acted(string name, var parameters)

    visible: root.scroll !== null
    clip: true

    onReaderChanged: root.take()

    function take() {
        moving.restart();
        // Ahead of the bindings to the same state.
        const scroll = root.reader.scroll;
        if (!scroll) {
            root.followed = -1;
            return;
        }
        root.guided = true;
        flick.contentWidth = scroll.width;
        flick.contentHeight = scroll.height;
        if (scroll.orders !== root.followed) root.follow(scroll, root.followed >= 0 && root.settles);
        root.guided = false;
    }

    function follow(scroll, moves) {
        root.followed = scroll.orders;
        flick.cancelFlick();
        glide.stop();
        telling.stop();
        if (moves) {
            down.to = scroll.top;
            across.to = scroll.left;
            glide.start();
        } else {
            flick.contentY = scroll.top;
            flick.contentX = scroll.left;
        }
    }

    function tell() {
        telling.stop();
        if (root.scroll !== null && !glide.running) root.acted("scrolled", { top: flick.contentY, left: flick.contentX });
    }

    function tellLater() { if (!root.guided && !glide.running && !telling.running) telling.start(); }

    // Often enough for the slider, while the strip moves by itself.
    Timer {
        id: telling
        interval: 100
        onTriggered: root.tell()
    }

    // Longer than the motion of a page, so that one that is zoomed step by step is made once.
    Timer {
        id: moving
        interval: 160
    }

    ParallelAnimation {
        id: glide
        NumberAnimation { id: down; target: flick; property: "contentY"; duration: 120; easing.type: Easing.OutQuad }
        NumberAnimation { id: across; target: flick; property: "contentX"; duration: 120; easing.type: Easing.OutQuad }
    }

    Flickable {
        id: flick
        objectName: "readerStrip"
        anchors.fill: parent
        boundsBehavior: Flickable.StopAtBounds
        // One finger scrolls, but for one that selects words. A mouse belongs to the core, which moves the strip under it.
        interactive: root.reader.selection?.moving !== true
        onContentYChanged: root.tellLater()
        onContentXChanged: root.tellLater()
        onMovementStarted: glide.stop()
        onMovementEnded: root.tell()

        ReaderHands {
            id: hands
            x: flick.contentX
            y: flick.contentY
            width: flick.width
            height: flick.height
            leavesWheel: true
            onActed: (name, parameters) => {
                // A press means what lies there now.
                if (name === "touch" && parameters.phase === "down" && telling.running) root.tell();
                root.acted(name, parameters);
            }
        }

        Repeater {
            id: sheets
            model: DesktopRowModel {
                keyField: "key"
                items: root.scroll !== null ? root.reader.sheets || [] : []
            }

            delegate: ReaderSheet {
                id: leaf
                x: leaf.snapped(leaf.sheet.left)
                y: leaf.snapped(leaf.sheet.top)
                width: leaf.snapped(leaf.sheet.width)
                height: leaf.snapped(leaf.sheet.height)
                sheet: JSON.parse(model.json)
                issueId: root.issueId
                paper: root.reader.paper || ""
                shown: leaf.sheet.side === 0
                enabled: leaf.shown
                rests: !moving.running
                pixelRatio: root.pixelRatio
                onActed: (name, parameters) => root.acted(name, parameters)

                // Stays below the upper bar as long as its page is in sight.
                BookmarkSign {
                    objectName: "readerBookmark-" + leaf.sheet.key
                    visible: leaf.sheet.pages[0].bookmarked === true
                    noted: !!leaf.sheet.pages[0].noted
                    x: Math.min(leaf.width, flick.contentX + flick.width - leaf.x) - 12 - width
                    y: Math.max(0, Math.min(leaf.height - height, flick.contentY + root.covered - leaf.y))
                }
            }
        }
    }
}
