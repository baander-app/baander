import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Draws the pages of the open issue where the client core places them, with the ones beside them for a finger to pull
 * in, and hands on what a mouse, a finger or the wheel does.
 */
Item {
    id: root
    /** The state of the reader. */
    property var reader: ({})
    property string issueId: ""
    /** Whether the pages move to a new place, instead of being there at once. Set before the places change. */
    property bool settles: false

    readonly property alias sheets: sheets
    readonly property alias mouse: mouse
    readonly property bool movable: root.reader.movable === true
    readonly property real pixelRatio: root.Window.window ? root.Window.window.devicePixelRatio : 1

    /** Asks the open reader for `name` with these parameters. */
    signal acted(string name, var parameters)

    clip: true

    function touch(phase, id, x, y, isMouse) {
        root.acted("touch", { phase: phase, id: id, x: x, y: y, time: Date.now(), mouse: isMouse });
    }

    function followFingers(phase, points) {
        for (const point of points) root.touch(phase, point.pointId + 1, point.x, point.y, false);
    }

    /** At the edge of a pixel of the screen, where the letters of a page are clear. */
    function snapped(place) { return Math.round(place * root.pixelRatio) / root.pixelRatio; }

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

    MouseArea {
        id: mouse
        anchors.fill: parent
        cursorShape: !root.movable ? Qt.ArrowCursor : (mouse.pressed ? Qt.ClosedHandCursor : Qt.OpenHandCursor)
        onPressed: event => root.touch("down", 0, event.x, event.y, true)
        onPositionChanged: event => root.touch("move", 0, event.x, event.y, true)
        onReleased: event => root.touch("up", 0, event.x, event.y, true)
        onCanceled: root.touch("cancel", 0, 0, 0, true)
        onWheel: event => {
            // A touch pad says how far it went. A notch of a wheel is 120, and goes as far as in a browser.
            const precise = event.pixelDelta.x !== 0 || event.pixelDelta.y !== 0;
            const by = precise ? event.pixelDelta : Qt.point(event.angleDelta.x / 1.2, event.angleDelta.y / 1.2);
            root.acted("wheel", { x: event.x, y: event.y, right: -by.x, down: -by.y, zooms: (event.modifiers & Qt.ControlModifier) !== 0 });
        }
    }

    PinchHandler {
        target: null
        // Two fingers on the screen are those of the touch area.
        acceptedDevices: PointerDevice.TouchPad
        onScaleChanged: delta => root.acted("zoom", { factor: delta, x: centroid.position.x, y: centroid.position.y })
    }

    ReaderTouch {
        anchors.fill: parent
        onTouched: (phase, points) => root.followFingers(phase, points)
    }

    Repeater {
        id: sheets
        model: DesktopRowModel {
            keyField: "key"
            items: root.reader.sheets || []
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

            Item {
                id: paper
                objectName: "readerPaper"
                x: root.snapped(slot.sheet.left)
                y: root.snapped(slot.sheet.top)
                width: root.snapped(slot.sheet.width)
                height: root.snapped(slot.sheet.height)

                Behavior on x { enabled: root.settles; Settling {} }
                Behavior on y { enabled: root.settles; Settling {} }
                Behavior on width { enabled: root.settles; Settling {} }
                Behavior on height { enabled: root.settles; Settling {} }

                Repeater {
                    model: DesktopRowModel {
                        keyField: "page"
                        items: slot.sheet.pages
                    }

                    delegate: ReaderPicture {
                        // As a share of the sheet, so that it follows the sheet while that moves to its size.
                        objectName: "readerPage-" + page.page
                        x: root.snapped(paper.width * page.left / slot.sheet.width)
                        width: root.snapped(paper.width * (page.left + page.width) / slot.sheet.width) - x
                        height: paper.height
                        issueId: root.issueId
                        page: JSON.parse(model.json)
                        shown: slot.shown
                        rests: !moving.running
                        pixelRatio: root.pixelRatio
                        onRetryRequested: number => root.acted("retryPage", { page: number })
                    }
                }

                Rectangle {
                    anchors.fill: parent
                    anchors.margins: -1
                    color: "transparent"
                    border.width: 1
                    border.color: DesktopTheme.color.border
                }
            }
        }
    }
}
