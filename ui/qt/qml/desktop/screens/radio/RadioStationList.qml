import QtQuick
import QtQuick.Controls.Basic
import Baander.Desktop.Components

/** Scrolling list of the stations of a `ClientRead`, which reads on near its end. */
ListView {
    id: root
    property var source: null
    property var starredIds: []

    signal starToggleRequested(string stationId)

    clip: true
    spacing: 8
    bottomMargin: 24
    boundsBehavior: Flickable.StopAtBounds
    model: DesktopRowModel { items: root.source.rows }
    ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

    highlightFollowsCurrentItem: false

    ArrowGroup {}
    FocusReveal { view: root }

    readonly property bool nearEnd: root.contentY + 2 * root.height > root.originY + root.contentHeight
    onNearEndChanged: if (root.nearEnd && root.visible) root.source.more()

    delegate: RadioStationRow {
        width: ListView.view.width - 12
        station: JSON.parse(model.json)
        starred: root.starredIds.indexOf(station.publicId) >= 0
        onStarToggleRequested: root.starToggleRequested(station.publicId)
    }
}
