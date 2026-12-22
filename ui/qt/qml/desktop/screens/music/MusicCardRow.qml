import QtQuick
import QtQuick.Controls.Basic
import Baander.Desktop.Components

/**
 * Cards side by side, which scroll sideways when they do not fit. Left and Right move the keyboard focus from card
 * to card. The delegate is a `MusicCoverCard` that reads its item from `model.json`, as for `DesktopRowModel`.
 */
Item {
    id: root
    property alias items: rowModel.items
    property alias keyField: rowModel.keyField
    property alias delegate: list.delegate
    readonly property alias list: list

    /** The cards draw their background this far outside their bounds. */
    readonly property int bleed: 6

    implicitHeight: list.contentItem.childrenRect.height + 12

    function moveFocus(event, step) {
        const next = list.currentIndex + step;
        if (next < 0 || next >= list.count) return;
        list.positionViewAtIndex(next, ListView.Contain);
        list.itemAtIndex(next).forceActiveFocus();
        event.accepted = true;
    }

    Keys.onLeftPressed: event => root.moveFocus(event, -1)
    Keys.onRightPressed: event => root.moveFocus(event, 1)

    Item {
        anchors.fill: parent
        anchors.margins: -root.bleed
        clip: true

        ListView {
            id: list
            anchors.fill: parent
            anchors.margins: root.bleed
            orientation: ListView.Horizontal
            spacing: 16
            boundsBehavior: Flickable.StopAtBounds
            keyNavigationEnabled: false
            highlightFollowsCurrentItem: false
            // Tab reaches only the cards that are on show.
            cacheBuffer: 0
            model: DesktopRowModel { id: rowModel }
            ScrollBar.horizontal: ScrollBar { policy: ScrollBar.AsNeeded }
        }
    }
}
