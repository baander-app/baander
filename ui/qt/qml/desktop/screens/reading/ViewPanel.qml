import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The button "View" of a reader with its panel, whose groups of choices the reader gives. The panel hangs at the end of the
 * upper bar, and in a narrow window it is a sheet from below. It leaves the pages in sight and stays open after a choice, which
 * the pages show. It also has what the upper bar has no room for.
 */
Item {
    id: root
    /** The groups of choices. */
    default property alias choices: groups.data
    /** What the panel stands in: the pages with their bars. */
    property Item area: null
    /** The height of the upper bar. */
    property real below: 0
    property bool showsWord: false
    /** Whether the panel is a sheet from below. */
    property bool narrow: false
    /** Whether the download and full screen are in the panel. */
    property bool short: false
    property bool canDownload: false
    property bool downloading: false
    property bool fillsWindow: false

    readonly property alias button: button
    readonly property alias panel: panel
    readonly property alias scroller: scroller
    readonly property alias groups: groups
    readonly property alias downloadButton: downloadButton
    readonly property alias fullButton: fullButton

    signal downloadRequested()
    signal fullScreenRequested()
    /** The panel is gone. */
    signal closed()

    implicitWidth: button.width
    implicitHeight: button.height

    ReaderTool {
        id: button
        objectName: "readerView"
        icon: "settings2"
        action: "View"
        word: "View"
        showsWord: root.showsWord
        twoState: true
        checked: panel.visible
        onClicked: panel.open()
    }

    DesktopPopup {
        id: panel
        objectName: "readerViewPanel"
        readonly property real most: root.area === null ? 0 : root.narrow ? root.area.height * 0.7 : root.area.height - root.below - 16
        accessibleName: "View"
        parent: root.area
        x: root.narrow || root.area === null ? 0 : root.area.width - width - 8
        y: root.narrow && root.area !== null ? root.area.height - height : root.below + 8
        width: root.narrow && root.area !== null ? root.area.width : DesktopTheme.scaled(360)
        height: Math.min(panel.most, groups.implicitHeight + extras.height + 32)
        padding: 0
        focus: true
        // A press outside closes it, and does nothing else.
        modal: true
        dim: false
        closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutside
        onClosed: Qt.callLater(root.closed)

        background: Item {
            clip: true

            Rectangle {
                width: parent.width
                height: parent.height + (root.narrow ? radius : 0)
                radius: root.narrow ? DesktopTheme.radius.xl : DesktopTheme.radius.lg
                color: DesktopTheme.color.popover
                border.width: 1
                border.color: DesktopTheme.color.border
            }
        }

        contentItem: DesktopScrollArea {
            id: scroller

            Column {
                width: scroller.availableWidth
                topPadding: 16
                bottomPadding: 16
                leftPadding: 16
                rightPadding: 16

                Column {
                    id: groups
                    width: parent.width - 32
                    spacing: 12
                }

                Item {
                    id: extras
                    width: parent.width - 32
                    height: root.short ? extraRow.height + 24 : 0
                    visible: root.short

                    Rectangle {
                        y: 12
                        width: parent.width
                        height: 1
                        color: DesktopTheme.color.border
                    }

                    Flow {
                        id: extraRow
                        y: 24
                        width: parent.width
                        spacing: 8

                        DesktopButton {
                            id: downloadButton
                            visible: root.canDownload
                            text: root.downloading ? "Downloading the file…" : "Download the file"
                            enabled: !root.downloading
                            onClicked: {
                                panel.close();
                                root.downloadRequested();
                            }
                        }

                        DesktopButton {
                            id: fullButton
                            text: root.fillsWindow ? "Leave full screen" : "Full screen"
                            onClicked: {
                                panel.close();
                                root.fullScreenRequested();
                            }
                        }
                    }
                }
            }
        }
    }
}
