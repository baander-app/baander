import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The end of a `DesktopPagedRead` that has more rows: the button that reads them, and why the last try failed. */
Column {
    id: root
    required property var read
    /** For a list that reads on by itself, which needs the button only after a failure. */
    property bool automatic: false

    readonly property alias button: moreButton

    visible: !root.read.complete
    spacing: 8

    DesktopText {
        visible: root.read.moreError.length > 0
        width: parent.width
        text: root.read.moreError
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.destructive
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }

    DesktopButton {
        id: moreButton
        objectName: "musicLoadMore"
        visible: !root.automatic || root.read.moreError.length > 0
        text: root.read.loadingMore ? "Loading…" : (root.read.moreError.length > 0 ? "Retry" : "Load more")
        size: "sm"
        variant: "secondary"
        enabled: !root.read.loadingMore
        onClicked: root.read.more()
    }
}
