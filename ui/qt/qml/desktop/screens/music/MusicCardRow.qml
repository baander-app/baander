import QtQuick
import QtQuick.Controls.Basic
import Baander.Desktop.Components

/**
 * Cards side by side, which scroll sideways when they do not fit. The delegate is a `MusicCoverCard` that reads its item from `model.json`, as for `DesktopRowModel`.
 */
Item {
    id: root
    property alias items: rowModel.items
    property alias keyField: rowModel.keyField
    property alias delegate: list.delegate
    readonly property alias list: list
    /** The `positionKey` of the card of an item, or null for a row whose cards have none. */
    property var keyOf: null

    /** For `DesktopPageScrollArea`: a card that lies further on in the row is made and comes into sight. */
    function cardOf(key) {
        const index = root.keyOf !== null ? root.items.findIndex(item => root.keyOf(item) === key) : -1;
        if (index < 0) return null;
        list.positionViewAtIndex(index, ListView.Contain);
        return list.itemAtIndex(index);
    }

    /** The cards draw their background this far outside their bounds. */
    readonly property int bleed: 6

    implicitHeight: list.contentItem.childrenRect.height + 12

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
            model: DesktopRowModel { id: rowModel }
            ScrollBar.horizontal: ScrollBar { policy: ScrollBar.AsNeeded }

            ArrowGroup {}
            FocusReveal { view: list }
        }
    }
}
