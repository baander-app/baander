import QtQuick
import Baander.Desktop.Components

/**
 * A row of cards on the page Books that scrolls sideways, with its heading. It is not there while it is empty, as not every
 * library has series. An error is said in its place.
 */
Column {
    id: root
    /** The `ClientRead` of the list. */
    required property var read
    property alias title: heading.title
    property alias linkText: heading.linkText
    property alias keyField: cards.keyField
    property alias delegate: cards.delegate
    readonly property alias heading: heading
    readonly property alias cards: cards
    readonly property alias stateView: stateView
    readonly property bool failed: !root.read.loading && root.read.errorMessage.length > 0

    signal linked()

    visible: root.failed || root.read.rows.length > 0
    spacing: 16

    SectionHeading {
        id: heading
        onLinked: root.linked()
    }

    MediaStateView {
        id: stateView
        width: parent.width
        errorMessage: root.failed ? root.read.errorMessage : ""
        onRetryRequested: root.read.retry()
    }

    MusicCardRow {
        id: cards
        width: parent.width
        visible: !root.failed
        items: root.read.rows
    }
}
