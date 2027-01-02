import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Draws the pages of the open issue where the client core places them, with the ones beside them for a finger to pull
 * in, and hands on what a mouse, a finger or the wheel does. Pages that scroll belong to `ScrollStage`.
 */
Item {
    id: root
    /** The state of the reader. */
    property var reader: ({})
    property string issueId: ""
    /** Whether the pages move to a new place, instead of being there at once. Set before the places change. */
    property bool settles: false
    /** How much of the upper edge is covered, where a bookmark could not be seen. */
    property real covered: 0
    property alias pointer: hands.pointer

    readonly property alias sheets: sheets
    readonly property alias mouse: hands.mouse
    readonly property bool scrolls: !!root.reader.scroll
    readonly property bool movable: root.reader.movable === true
    readonly property real pixelRatio: root.Window.window ? root.Window.window.devicePixelRatio : 1

    /** Asks the open reader for `name` with these parameters. */
    signal acted(string name, var parameters)

    clip: true

    function followFingers(phase, points) { hands.followFingers(phase, points); }

    component Settling: NumberAnimation {
        duration: 120
        easing.type: Easing.OutQuad
    }

    onReaderChanged: moving.restart()

    // Longer than the motion of a page, so that one that is zoomed step by step is made once.
    Timer {
        id: moving
        interval: 160
    }

    ReaderHands {
        id: hands
        anchors.fill: parent
        visible: !root.scrolls
        onActed: (name, parameters) => root.acted(name, parameters)
    }

    Repeater {
        id: sheets
        model: DesktopRowModel {
            keyField: "key"
            items: root.scrolls ? [] : root.reader.sheets || []
        }

        delegate: Item {
            id: slot
            readonly property var sheet: JSON.parse(model.json)
            readonly property bool shown: slot.sheet.side === 0

            objectName: "readerSheet-" + slot.sheet.key
            x: slot.sheet.offset
            width: root.width
            height: root.height
            clip: true
            enabled: slot.shown

            Behavior on x { enabled: root.settles; Settling {} }

            ReaderSheet {
                id: leaf
                x: leaf.snapped(slot.sheet.left)
                y: leaf.snapped(slot.sheet.top)
                width: leaf.snapped(slot.sheet.width)
                height: leaf.snapped(slot.sheet.height)
                sheet: slot.sheet
                issueId: root.issueId
                paper: root.reader.paper || ""
                shown: slot.shown
                rests: !moving.running
                pixelRatio: root.pixelRatio
                onActed: (name, parameters) => root.acted(name, parameters)

                Behavior on x { enabled: root.settles; Settling {} }
                Behavior on y { enabled: root.settles; Settling {} }
                Behavior on width { enabled: root.settles; Settling {} }
                Behavior on height { enabled: root.settles; Settling {} }
            }

            Repeater {
                model: DesktopRowModel {
                    keyField: "page"
                    items: slot.sheet.pages.filter(page => page.bookmarked === true)
                }

                // At the outer corner of the part of the page that is in sight.
                delegate: BookmarkSign {
                    readonly property var page: JSON.parse(model.json)
                    readonly property int inset: 12
                    readonly property bool atLeft: page.ribbonAtLeft === true
                    readonly property real from: Math.max(0, leaf.x + leaf.width * page.left / slot.sheet.width)
                    readonly property real to: Math.min(slot.width, leaf.x + leaf.width * (page.left + page.width) / slot.sheet.width)

                    objectName: "readerBookmark-" + page.page
                    noted: !!page.noted
                    x: atLeft ? from + inset : to - inset - width
                    y: Math.max(leaf.y, root.covered)
                    // The software renderer draws a shape that is wholly clipped away.
                    visible: to - from >= width + 2 * inset && Math.abs(slot.x) < root.width
                }
            }
        }
    }
}
