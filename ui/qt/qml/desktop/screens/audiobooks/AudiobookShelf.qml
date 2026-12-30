import QtQuick
import Baander.Desktop.Components

/** A part of the start page: a heading, and the cards of a list or what is to say in their place. */
Column {
    id: root
    property alias title: heading.title
    property alias linkText: heading.linkText
    /** The `ClientRead` of the list. */
    required property var read
    property string loadingText: ""
    property string emptyTitle: ""
    property string emptyDescription: ""
    property alias delegate: cards.delegate
    /** What names a card among the others. */
    property alias keyField: rows.keyField

    readonly property alias heading: heading
    readonly property alias cards: cards
    readonly property alias stateView: stateView

    signal linked()

    spacing: 16

    SectionHeading {
        id: heading
        onLinked: root.linked()
    }

    MediaStateView {
        id: stateView
        width: parent.width
        loading: root.read.loading
        errorMessage: root.read.errorMessage
        empty: root.read.empty
        emptyTitle: root.emptyTitle
        emptyDescription: root.emptyDescription
        loadingText: root.loadingText
        onRetryRequested: root.read.retry()
    }

    Flow {
        width: parent.width
        spacing: 16
        visible: !stateView.active

        ArrowGroup {}

        Repeater {
            id: cards
            model: DesktopRowModel {
                id: rows
                items: root.read.rows
            }
        }
    }
}
