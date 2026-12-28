import QtQuick
import Baander.Theme

/** The head of a film's page: the poster and beside it the whole title, what is known of the film, and the buttons. */
FocusScope {
    id: root
    property string title: ""
    property string subtitle: ""
    property string genres: ""
    property string notice: ""
    property string posterUrl: ""
    property alias primaryActionText: actions.primaryActionText
    property alias showSecondaryAction: actions.showSecondaryAction
    property alias secondaryActionText: actions.secondaryActionText

    readonly property alias posterImage: poster
    readonly property alias titleText: titleLabel
    readonly property alias noticeText: noticeLabel
    readonly property alias backButton: actions.backButton
    readonly property alias primaryButton: actions.primaryButton
    readonly property alias secondaryButton: actions.secondaryButton

    signal backRequested()
    signal primaryActionTriggered()
    signal secondaryActionTriggered()

    implicitHeight: Math.max(poster.hasSource ? poster.height : 0, facts.height)
    height: implicitHeight

    function focusInitial() {
        actions.focusInitial();
    }

    ArtworkImage {
        id: poster
        objectName: "moviePoster"
        width: Theme.tile.posterWidth
        height: Theme.tile.posterHeight
        visible: poster.hasSource
        source: root.posterUrl
        standIn: NameLetters.initialOf(root.title)
    }

    Column {
        id: facts
        x: poster.hasSource ? poster.width + Theme.space.md : 0
        width: Math.max(0, root.width - x)
        spacing: Theme.space.xs

        TypeText {
            id: titleLabel
            objectName: "movieTitle"
            width: parent.width
            text: root.title
            typeRole: Theme.text.title
            wrapMode: Text.Wrap
            maximumLineCount: 4
        }

        TypeText {
            width: parent.width
            visible: text.length > 0
            text: root.subtitle
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
        }

        TypeText {
            width: parent.width
            visible: text.length > 0
            text: root.genres
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
        }

        TypeText {
            id: noticeLabel
            objectName: "movieResumePosition"
            width: parent.width
            visible: text.length > 0
            text: root.notice
            typeRole: Theme.text.body
            color: Theme.color.accentText
        }

        Item { width: 1; height: Theme.space.xs }

        DetailActions {
            id: actions
            narrow: facts.width < 2 * Theme.tile.wideWidth
            onBackRequested: root.backRequested()
            onPrimaryActionTriggered: root.primaryActionTriggered()
            onSecondaryActionTriggered: root.secondaryActionTriggered()
        }
    }
}
