import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    property var movie: null
    property var credits: []
    property bool loading: false
    property bool serverUnreachable: false
    property string errorMessage: ""
    property var creditExcludedMembers: []
    property string creditWarning: ""

    readonly property string creditWarningText: {
        if (root.creditWarning.length > 0) return root.creditWarning;
        const list = root.creditExcludedMembers || [];
        const names = [];
        for (let i = 0; i < list.length; ++i) {
            const member = list[i];
            if (!member) continue;
            const name = member.displayName || member.name || member.id || "";
            if (String(name).length > 0) names.push(String(name));
        }
        if (names.length === 0) return "";
        let subject = names[0];
        if (names.length === 2) subject = names[0] + " and " + names[1];
        else if (names.length > 2) {
            subject = names.slice(0, names.length - 1).join(", ") + " and " + names[names.length - 1];
        }
        return subject + (names.length === 1
            ? " cannot see this title in their library and will get no credit."
            : " cannot see this title in their libraries and will get no credit.");
    }

    readonly property bool hasMovie: movie !== null && movie !== undefined
        && movie.title !== undefined && movie.title !== null
    readonly property bool showsState: loading || serverUnreachable || !hasMovie
    readonly property string stateName: loading ? "loading"
        : serverUnreachable ? "serverUnreachable" : "noResults"

    readonly property string videoId: hasMovie ? movie.playsVideoId : ""
    readonly property real resumeSeconds: hasMovie ? movie.positionSeconds : 0
    readonly property bool resumable: resumeSeconds > 0
    readonly property string resumeNotice: resumable ? "Resume from " + movie.positionText : ""
    readonly property string titleText: hasMovie && movie.title ? movie.title : ""
    readonly property string metadataText: hasMovie ? movie.minutesLine : ""
    readonly property string overviewText: hasMovie
        ? (movie.overview || movie.summary || "") : ""
    readonly property string genresText: hasMovie ? movie.genreLine : ""
    readonly property int inset: Theme.space.md
    readonly property int contentWidth: Math.max(0, root.width - 2 * root.inset)
    readonly property int textLine: Math.ceil(Theme.text.body.size * Theme.text.body.lineHeight)

    property alias header: header
    property alias stateView: stateView
    readonly property alias posterImage: header.posterImage
    property alias backdropImage: backdropImage
    readonly property alias resumePositionLabel: header.noticeText
    property alias creditWarningLabel: creditWarningLabel
    readonly property alias overviewLabel: overviewLabel
    readonly property alias castList: castList

    signal backRequested()
    signal playRequested(string videoId, real startSeconds)
    signal startOverRequested(string videoId)
    signal refreshRequested()

    function activatePrimary() {
        root.playRequested(root.videoId, root.resumable ? root.resumeSeconds : 0);
    }

    function activateStartOver() {
        root.startOverRequested(root.videoId);
        root.playRequested(root.videoId, 0);
    }

    onShowsStateChanged: {
        if (!root.visible) return;
        Qt.callLater(function() {
            if (root.visible) root.focusInitial();
        });
    }

    function focusInitial() {
        if (root.showsState) {
            root.stateView.focusInitial();
            if (!root.isDescendant(root.Window.activeFocusItem, root.stateView)) {
                root.stateView.forceActiveFocus();
            }
            return;
        }
        root.header.focusInitial();
    }

    function isDescendant(item, ancestor) {
        if (!item || !ancestor) return false;
        let node = item;
        while (node) {
            if (node === ancestor) return true;
            node = node.parent;
        }
        return false;
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    ListState {
        id: stateView
        objectName: "movieDetailState"
        anchors.fill: parent
        visible: root.showsState
        state: root.stateName
        heading: root.stateName === "noResults" ? "Movie unavailable" : ""
        message: root.stateName === "noResults"
            ? "This movie is no longer in your library." : ""
        autoRetry: root.serverUnreachable
        onRetryRequested: root.refreshRequested()
    }

    ArtworkImage {
        id: backdropImage
        objectName: "movieBackdrop"
        readonly property bool shown: !root.showsState && backdropImage.hasSource && backdropImage.height >= Theme.row.listHeight
        visible: shown
        x: root.inset
        width: root.contentWidth
        // The poster, the buttons and a few lines about the film go before it.
        height: Math.max(0, Math.min(Math.round(root.height * 0.28),
            root.height - Theme.tile.posterHeight - 2 * Theme.space.md - 4 * root.textLine))
        source: root.hasMovie && root.movie.backdropUrl ? root.movie.backdropUrl : ""
    }

    PosterHeader {
        id: header
        objectName: "movieDetailHeader"
        visible: !root.showsState
        x: root.inset
        y: backdropImage.shown ? backdropImage.height + Theme.space.md : 0
        width: root.contentWidth
        title: root.titleText
        subtitle: root.metadataText
        genres: root.genresText
        notice: root.resumeNotice
        posterUrl: root.hasMovie && root.movie.posterUrl ? root.movie.posterUrl : ""
        primaryActionText: root.resumable ? "Resume" : "Play"
        secondaryActionText: "Start over"
        showSecondaryAction: root.resumable
        onBackRequested: root.backRequested()
        onPrimaryActionTriggered: root.activatePrimary()
        onSecondaryActionTriggered: root.activateStartOver()
    }

    TypeText {
        id: creditWarningLabel
        objectName: "movieCreditWarning"
        visible: !root.showsState && text.length > 0
        x: root.inset
        y: header.y + header.height + Theme.space.sm
        width: root.contentWidth
        text: root.creditWarningText
        typeRole: Theme.text.body
        color: Theme.color.warning
        wrapMode: Text.WordWrap
    }

    Item {
        id: about
        visible: !root.showsState
        x: root.inset
        y: root.creditWarningText.length > 0 ? creditWarningLabel.y + creditWarningLabel.height + Theme.space.sm
            : header.y + header.height + Theme.space.md
        width: root.contentWidth
        height: Math.max(0, root.height - y)

        TypeText {
            id: overviewLabel
            objectName: "movieOverview"
            width: castList.hasNames ? Math.round((about.width - Theme.space.lg) * 0.6) : Math.min(about.width, Theme.tile.wideWidth * 2)
            visible: text.length > 0 && about.height >= root.textLine
            text: root.overviewText
            typeRole: Theme.text.body
            color: Theme.color.foreground
            wrapMode: Text.WordWrap
            maximumLineCount: Math.max(1, Math.floor(about.height / root.textLine))
        }

        CastList {
            id: castList
            x: overviewLabel.text.length > 0 ? about.width - width : 0
            width: Math.round((about.width - Theme.space.lg) * 0.4)
            compact: width < Theme.tile.wideWidth
            room: about.height
            credits: root.credits
        }
    }

    function headerButtons() {
        const buttons = [];
        if (root.header.backButton.visible) buttons.push(root.header.backButton);
        if (root.header.secondaryButton.visible) buttons.push(root.header.secondaryButton);
        if (root.header.primaryButton.visible) buttons.push(root.header.primaryButton);
        return buttons;
    }

    function focusedHeaderIndex() {
        const focused = root.Window.activeFocusItem;
        const buttons = root.headerButtons();
        for (let i = 0; i < buttons.length; i++) {
            if (root.isDescendant(focused, buttons[i])) return i;
        }
        return -1;
    }

    Keys.onPressed: function(event) {
        if (root.showsState) return;
        if (event.key !== Qt.Key_Left && event.key !== Qt.Key_Right) return;
        const buttons = root.headerButtons();
        if (buttons.length === 0) return;
        let index = root.focusedHeaderIndex();
        if (index < 0) return;
        index += event.key === Qt.Key_Right ? 1 : -1;
        if (index < 0) index = buttons.length - 1;
        else if (index >= buttons.length) index = 0;
        buttons[index].forceActiveFocus();
        event.accepted = true;
    }
}
