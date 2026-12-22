import QtQuick
import Baander.Desktop.Components

/** Link button that opens `url` in the browser. */
DesktopButton {
    id: root
    property string url: ""

    variant: "link"
    size: "sm"
    onClicked: if (!Qt.openUrlExternally(root.url)) DesktopToasts.error("Could not open " + root.url + ".")
}
