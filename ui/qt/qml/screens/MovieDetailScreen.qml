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
    readonly property bool hasCast: credits !== null && credits !== undefined && credits.length > 0

    property alias header: header
    property alias stateView: stateView
    property alias posterImage: posterImage
    property alias backdropImage: backdropImage
    property alias resumePositionLabel: resumePositionLabel
    property alias creditWarningLabel: creditWarningLabel
    property alias castRepeater: castRepeater
    property alias castTitle: castTitle

    signal backRequested()
    signal playRequested(string videoId, real startSeconds)
    signal startOverRequested(string videoId)
    signal refreshRequested()

    function creditName(credit) {
        return credit && credit.name ? credit.name : "";
    }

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

    DetailHeader {
        id: header
        objectName: "movieDetailHeader"
        visible: !root.showsState
        x: 0
        y: 0
        width: root.width
        title: root.titleText
        subtitle: root.metadataText
        primaryActionText: root.resumable ? "Resume" : "Play"
        secondaryActionText: "Start Over"
        showSecondaryAction: root.resumable
        onBackRequested: root.backRequested()
        onPrimaryActionTriggered: root.activatePrimary()
        onSecondaryActionTriggered: root.activateStartOver()
    }

    ArtworkImage {
        id: backdropImage
        objectName: "movieBackdrop"
        visible: !root.showsState
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: header.bottom
        anchors.topMargin: Theme.space.sm
        height: 280
        radius: Theme.radius.lg
        source: root.hasMovie && root.movie.backdropUrl ? root.movie.backdropUrl : ""
    }

    Rectangle {
        visible: !root.showsState
        anchors.fill: backdropImage
        radius: Theme.radius.lg
        color: Theme.color.background
        opacity: 0.35
    }

    ArtworkImage {
        id: posterImage
        objectName: "moviePoster"
        visible: !root.showsState
        x: Theme.space.md
        y: header.bottom + Theme.space.md
        width: Theme.tile.posterWidth
        height: Theme.tile.posterHeight
        source: root.hasMovie && root.movie.posterUrl ? root.movie.posterUrl : ""
    }

    Column {
        id: copyColumn
        visible: !root.showsState
        x: posterImage.x + posterImage.width + Theme.space.md
        y: posterImage.y
        width: Math.max(0, root.width - x - Theme.space.md)
        spacing: Theme.space.sm

        TypeText {
            id: resumePositionLabel
            objectName: "movieResumePosition"
            width: parent.width
            visible: text.length > 0
            text: root.resumeNotice
            typeRole: Theme.text.body
            color: Theme.color.accentText
            wrapMode: Text.WordWrap
        }

        TypeText {
            id: creditWarningLabel
            objectName: "movieCreditWarning"
            width: parent.width
            visible: text.length > 0
            text: root.creditWarningText
            typeRole: Theme.text.body
            color: Theme.color.warning
            wrapMode: Text.WordWrap
        }

        TypeText {
            id: overviewLabel
            width: parent.width
            visible: text.length > 0
            text: root.overviewText
            typeRole: Theme.text.body
            color: Theme.color.foreground
            wrapMode: Text.WordWrap
        }

        TypeText {
            id: genresLabel
            width: parent.width
            visible: text.length > 0
            text: root.genresText
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            wrapMode: Text.WordWrap
        }

        TypeText {
            id: castTitle
            width: parent.width
            visible: root.hasCast
            text: "Cast"
            typeRole: Theme.text.subtitle
            color: Theme.color.foreground
        }

        Column {
            id: castColumn
            width: parent.width
            spacing: Theme.space.xs

            Repeater {
                id: castRepeater
                model: root.hasCast ? root.credits : []

                delegate: Row {
                    width: castColumn.width
                    spacing: Theme.space.sm

                    TypeText {
                        width: Math.min(parent.width * 0.45, 360)
                        text: root.creditName(modelData)
                        typeRole: Theme.text.body
                        color: Theme.color.foreground
                        elide: Text.ElideRight
                    }

                    TypeText {
                        width: Math.max(0, parent.width - 360 - Theme.space.sm)
                        text: modelData.castLine
                        typeRole: Theme.text.bodySm
                        color: Theme.color.mutedForeground
                        elide: Text.ElideRight
                    }
                }
            }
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
