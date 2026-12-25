import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * Scrollable list helper. Set `model` and a Component `delegate`; when the model is empty
 * it shows `emptyTitle`/`emptyDescription` through DesktopEmptyState.
 */
Item {
    id: root
    property var model: []
    property Component delegate: null
    property real spacing: 2
    property string emptyTitle: "Nothing here yet"
    property string emptyDescription: ""

    readonly property alias listView: list
    readonly property int count: list.count

    implicitWidth: 240
    implicitHeight: 200

    ListView {
        id: list
        anchors.fill: parent
        clip: true
        spacing: root.spacing
        model: root.model
        delegate: root.delegate
        boundsBehavior: Flickable.StopAtBounds
        highlightFollowsCurrentItem: false
        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

        ArrowGroup {}
    }

    FocusReveal {
        view: list
        margin: DesktopTheme.focus.ringOffset + DesktopTheme.focus.ringWidth
    }

    DesktopEmptyState {
        anchors.centerIn: parent
        width: Math.min(parent.width, 360)
        visible: list.count === 0
        title: root.emptyTitle
        description: root.emptyDescription
    }
}
