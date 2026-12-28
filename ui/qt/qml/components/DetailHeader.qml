import QtQuick
import Baander.Theme

/** The head of a page about one item in one line: a small cover, the title and the buttons. PosterHeader is the one of a film. */
FocusScope {
    id: root
    property string title: ""
    property string subtitle: ""
    property alias primaryActionText: actions.primaryActionText
    property alias showSecondaryAction: actions.showSecondaryAction
    property alias secondaryActionText: actions.secondaryActionText
    property alias showBack: actions.showBack
    property color accentColor: Theme.color.accentText
    property alias artworkUrls: thumbnail.sources
    /** Without one, the page shows the picture elsewhere. */
    property bool showsArtwork: true
    readonly property int rowHeight: Theme.row.listHeight
    readonly property int headerHeight: root.rowHeight + Theme.space.xs + accentLine.height

    readonly property alias backButton: actions.backButton
    readonly property alias primaryButton: actions.primaryButton
    readonly property alias secondaryButton: actions.secondaryButton
    property alias accentUnderline: accentLine
    property alias titleText: titleLabel
    property alias subtitleText: subtitleLabel

    signal backRequested()
    signal primaryActionTriggered()
    signal secondaryActionTriggered()

    implicitHeight: headerHeight
    height: headerHeight
    width: parent ? parent.width : 0

    function focusInitial() {
        actions.focusInitial();
    }

    ArtworkImage {
        id: thumbnail
        objectName: "headerArtwork"
        y: (root.rowHeight - Theme.space.xl) / 2
        width: Theme.space.xl
        height: Theme.space.xl
        visible: root.showsArtwork
        standIn: NameLetters.initialOf(root.title)
        radius: Theme.radius.sm
    }

    DetailActions {
        id: actions
        anchors.right: parent.right
        onBackRequested: root.backRequested()
        onPrimaryActionTriggered: root.primaryActionTriggered()
        onSecondaryActionTriggered: root.secondaryActionTriggered()
    }

    Column {
        id: titleColumn
        x: root.showsArtwork ? thumbnail.width + Theme.space.sm : 0
        y: Math.round((root.rowHeight - titleColumn.height) / 2)
        width: Math.max(0, actions.x - titleColumn.x - Theme.space.sm)
        spacing: 0

        TypeText {
            id: titleLabel
            width: parent.width
            text: root.title
            typeRole: Theme.text.title
            color: Theme.color.foreground
            horizontalAlignment: Text.AlignLeft
            elide: Text.ElideRight
        }

        TypeText {
            id: subtitleLabel
            width: parent.width
            visible: text.length > 0
            text: root.subtitle
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            horizontalAlignment: Text.AlignLeft
            elide: Text.ElideRight
        }
    }

    Rectangle {
        id: accentLine
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        height: Theme.focus.ringWidth
        color: root.accentColor
    }
}
