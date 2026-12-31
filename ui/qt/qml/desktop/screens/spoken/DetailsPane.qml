import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A book, a show or an episode in the context panel, below its cover and its title. What it holds comes from the one that
 * uses it, and `administration` is there for administrators only.
 */
Item {
    id: root
    /** The `ClientRead` of the item. */
    required property var read
    property bool isAdmin: false
    property string coverIcon: ""
    property string subtitle: ""
    /** That of its cover, which is square unless this says something else. */
    property real coverHeight: root.lineWidth
    default property alias content: body.data
    property alias administration: adminColumn.data
    /** The width of a line of its content. */
    readonly property real lineWidth: Math.max(0, root.width - 24)

    readonly property var item: root.read.value || ({})

    DesktopSpinner {
        anchors.centerIn: parent
        visible: root.read.loading
        width: 20
        height: 20
    }

    DesktopErrorState {
        objectName: "detailsError"
        anchors.fill: parent
        anchors.margins: 16
        visible: !root.read.loading && root.read.errorMessage.length > 0
        title: "Details unavailable"
        message: root.read.errorMessage
        retryText: root.read.notFound ? "" : "Try again"
        onRetryRequested: root.read.retry()
    }

    DesktopScrollArea {
        anchors.fill: parent
        visible: !root.read.loading && root.read.value !== null

        Column {
            x: 12
            width: root.lineWidth
            topPadding: 4
            bottomPadding: 16
            spacing: 16

            SpokenCover {
                width: parent.width
                height: root.coverHeight
                radius: DesktopTheme.radius.lg
                source: String(root.item.coverUrl || "")
                iconName: root.coverIcon
            }

            Column {
                width: parent.width
                spacing: 4

                DesktopText {
                    objectName: "detailsTitle"
                    width: parent.width
                    text: String(root.item.title || "")
                    heading: true
                    typeRole: DesktopTheme.text.title
                    fit: "wrap"
                }

                DesktopText {
                    width: parent.width
                    visible: text.length > 0
                    text: root.subtitle
                    typeRole: DesktopTheme.text.subtitle
                    fit: "wrap"
                }

                Column {
                    id: body
                    width: parent.width
                    spacing: 16
                }
            }

            Column {
                id: adminColumn
                objectName: "detailsAdministration"
                width: parent.width
                visible: root.isAdmin
                spacing: 16
            }
        }
    }
}
