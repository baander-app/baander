import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A titled row of cards on the music home page with its own loading and failure state; hidden while it is empty. */
Column {
    id: root
    property string title: ""
    /** The page behind "See all". */
    property string route: ""
    property var router: null
    property bool loading: false
    property string errorMessage: ""
    property alias items: cards.items
    property alias keyField: cards.keyField
    property alias delegate: cards.delegate

    readonly property alias cards: cards.list
    readonly property alias retryButton: retryButton

    signal retryRequested()

    readonly property bool shown: root.loading || root.errorMessage.length > 0 || root.items.length > 0

    visible: root.shown
    spacing: 8

    RowLayout {
        width: parent.width
        height: DesktopTheme.scaled(28)

        DesktopText {
            Layout.fillWidth: true
            text: root.title
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.foreground
        }

        DesktopButton {
            visible: root.route.length > 0
            text: "See all"
            size: "sm"
            variant: "ghost"
            onClicked: root.router.navigate(root.route)
        }
    }

    Row {
        visible: root.loading
        spacing: 16

        Repeater {
            model: 6
            DesktopSkeleton {
                width: 164
                height: 164
                animated: true
            }
        }
    }

    Row {
        visible: !root.loading && root.errorMessage.length > 0
        spacing: 12

        DesktopText {
            anchors.verticalCenter: parent.verticalCenter
            width: Math.min(implicitWidth, root.width - retryButton.width - 12)
            text: root.errorMessage
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.destructive
        }

        DesktopButton {
            id: retryButton
            text: "Retry"
            size: "sm"
            variant: "secondary"
            onClicked: root.retryRequested()
        }
    }

    MusicCardRow {
        id: cards
        width: parent.width
        visible: !root.loading && root.items.length > 0
    }
}
