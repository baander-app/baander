import QtQuick
import Baander.Theme
import Baander.Components

/** The page of a film: its picture at the left, and beside it the title, the facts, Play and the cast. */
FocusScope {
    id: root
    /** The core's movie. */
    property var movie: null
    property var credits: []
    property bool loading: false
    property bool serverUnreachable: false
    property string errorMessage: ""
    /** About those of a group who cannot see the film. */
    property string creditWarning: ""

    readonly property bool hasMovie: (root.movie?.title ?? null) !== null
    readonly property bool showsState: !root.hasMovie
    readonly property string videoId: root.movie?.playsVideoId ?? ""

    readonly property alias stateView: stateView
    readonly property alias picture: picture
    readonly property alias titleText: titleLabel
    readonly property alias factsText: factsLabel
    readonly property alias overviewLabel: overviewLabel
    readonly property alias creditWarningLabel: warningLabel
    readonly property alias actions: actions
    readonly property alias castList: castList

    signal playRequested(string videoId, real startSeconds)
    signal refreshRequested()

    function focusInitial() {
        if (root.showsState) stateView.focusInitial();
        else if (!actions.focusInitial()) root.forceActiveFocus();
    }

    function keepFocus() {
        if (root.visible && root.activeFocus) root.focusInitial();
    }

    onShowsStateChanged: Qt.callLater(root.keepFocus)

    ListState {
        id: stateView
        objectName: "movieDetailState"
        anchors.fill: parent
        visible: root.showsState
        state: root.loading ? "loading" : root.serverUnreachable ? "serverUnreachable" : "rowError"
        heading: state === "rowError" ? "This movie cannot be shown" : ""
        message: state === "rowError" ? root.errorMessage || "It is no longer in your library." : ""
        onRetryRequested: root.refreshRequested()
    }

    TitlePicture {
        id: picture
        objectName: "moviePicture"
        x: Theme.space.md
        visible: !root.showsState
        title: titleLabel.text
        posterUrl: root.movie?.posterUrl ?? ""
        backdropUrl: root.movie?.backdropUrl ?? ""
        posterWidth: Math.round(Math.min(root.height / 2, (root.width - 2 * Theme.space.md) * 0.36))
    }

    Column {
        id: about
        readonly property int textLine: Math.ceil(Theme.text.body.size * Theme.text.body.lineHeight)
        /** What the page has left when everything but the overview and two names of the cast stands there. */
        readonly property real overviewRoom: root.height - titleLabel.height - factsLine.height
            - (warningLabel.visible ? warningLabel.height : 0) - actions.height - castList.leastHeight - 3 * Theme.space.md
        x: picture.x + picture.width + 56
        width: root.width - x - Theme.space.md
        visible: !root.showsState

        TypeText {
            id: titleLabel
            objectName: "movieTitle"
            /** Long titles, and words that are wider than the page, get the smaller of the two large sizes. */
            readonly property bool isLong: wholeTitle.lineCount > 2 || wholeTitle.contentWidth > about.width
            width: about.width
            text: root.movie?.title ?? ""
            typeRole: titleLabel.isLong ? Theme.text.titleLg : Theme.text.hero
            wrapMode: Text.Wrap
            maximumLineCount: 3
            Accessible.role: Accessible.Heading
            Accessible.name: text

            TypeText {
                id: wholeTitle
                visible: false
                width: about.width
                text: titleLabel.text
                typeRole: Theme.text.hero
                wrapMode: Text.WordWrap
            }
        }

        Item {
            id: factsLine
            width: about.width
            height: factsLabel.visible ? factsLabel.height + 12 : 0

            TypeText {
                id: factsLabel
                objectName: "movieFacts"
                y: 12
                width: parent.width
                visible: text.length > 0
                text: [root.movie?.detailLine, root.movie?.genreLine].filter(part => part).join(" · ")
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
                wrapMode: Text.Wrap
                maximumLineCount: 2
            }
        }

        TypeText {
            id: overviewLabel
            objectName: "movieOverview"
            width: Math.min(about.width, 1100)
            topPadding: 28
            visible: text.length > 0 && about.overviewRoom >= about.textLine
            text: root.movie?.overview || root.movie?.summary || ""
            typeRole: Theme.text.body
            wrapMode: Text.Wrap
            maximumLineCount: Math.max(1, Math.floor(about.overviewRoom / about.textLine))
        }

        TypeText {
            id: warningLabel
            objectName: "movieCreditWarning"
            width: overviewLabel.width
            topPadding: 24
            visible: text.length > 0
            text: root.creditWarning
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            wrapMode: Text.Wrap
        }

        Item { width: 1; height: Theme.space.md }

        PlayActions {
            id: actions
            objectName: "movieActions"
            width: about.width
            playable: root.videoId.length > 0
            refusal: root.movie?.unavailableText ?? ""
            positionText: root.movie?.positionText ?? ""
            onPlayed: function(fromStart) { root.playRequested(root.videoId, fromStart ? 0 : root.movie.positionSeconds); }
        }

        Item { width: 1; height: Theme.space.md }

        CastList {
            id: castList
            width: overviewLabel.width
            compact: width < 700
            room: root.height - y
            credits: root.credits
        }
    }
}
