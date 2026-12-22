import QtQuick
import Baander.Desktop.Components

/** Link that opens `url` in the browser. */
DesktopTextLink {
    id: root
    property string url: ""

    onClicked: if (!Qt.openUrlExternally(root.url)) DesktopToasts.error("Could not open " + root.url + ".")
}
