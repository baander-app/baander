import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Offers the note of a bookmark that was just set, beside its ribbon, for a while. It stays when the bars go away, and its time
 * waits while it has the focus or the mouse.
 */
Rectangle {
    id: root
    /** `noteOffer` of the reader's state, or null. */
    property var offer: null
    /** Where the ribbon of the bookmark hangs, and whether that is the left corner of its page. */
    property real signX: 0
    property real signY: 0
    property bool atLeft: false

    /** What the note would belong to. */
    readonly property string subject: root.offer !== null ? String(root.offer.mark || root.offer.page) : ""
    readonly property alias button: button

    signal pressed()
    signal ended()
    /** It has gone while it had the keys. */
    signal vanished()

    visible: root.offer !== null
    onVisibleChanged: if (!root.visible && button.activeFocus) root.vanished()
    // Another offer begins with all of its time, also where it takes the place of one.
    onSubjectChanged: {
        rest.stop();
        if (root.offer === null) return;
        rest.interval = root.offer.rest;
        rest.start();
    }
    x: Math.round(root.atLeft ? root.signX + 28 : root.signX - 8 - width)
    y: Math.round(root.signY + 4)
    width: button.width
    height: button.height
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border

    DesktopButton {
        id: button
        objectName: "readerNoteOffer"
        text: root.offer !== null ? root.offer.label : ""
        variant: "ghost"
        onPaper: true
        onClicked: root.pressed()
    }

    HoverHandler { id: hover }

    Timer {
        id: rest
        onTriggered: {
            if (!button.activeFocus && !hover.hovered) return root.ended();
            rest.interval = 1000;
            rest.restart();
        }
    }
}
