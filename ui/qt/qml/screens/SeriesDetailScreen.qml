import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    property var series: null
    property var episodes: []
    property var credits: []
    property bool loading: false
    property bool serverUnreachable: false
    property string errorMessage: ""
    property var creditExcludedMembers: []
    property string creditWarning: ""
    property string selectedSeasonId: ""
    property int currentSeasonIndex: 0
    property int currentEpisodeIndex: 0
    property bool seasonChosenByUser: false
    property string openSeriesId: ""

    readonly property bool hasSeries: series !== null && series !== undefined
        && series.name !== undefined && series.name !== null
    readonly property bool showsState: loading || serverUnreachable || !hasSeries
    readonly property string stateName: loading ? "loading"
        : serverUnreachable ? "serverUnreachable" : "noResults"
    readonly property string titleText: hasSeries && series.name ? series.name : ""
    readonly property string overviewText: hasSeries
        ? (series.overview || "") : ""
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
    readonly property bool hasCast: credits !== null && credits !== undefined && credits.length > 0
    readonly property var seasons: hasSeries ? series.tabs : []
    readonly property var selectedSeason: seasons.find(season => season.key === selectedSeasonId) || null
    readonly property var visibleEpisodes: (episodes || []).filter(episode => episode.seasonKey === selectedSeasonId)
    readonly property string selectedSeasonLabel: selectedSeason ? selectedSeason.label : ""

    readonly property var headerEpisode: selectedSeason
        ? visibleEpisodes.find(episode => episode.publicId === selectedSeason.playsEpisodeId) || null : null
    readonly property string headerVideoId: headerEpisode ? headerEpisode.playsVideoId : ""
    readonly property real headerResumeSeconds: headerEpisode ? headerEpisode.positionSeconds : 0
    readonly property bool headerResumable: headerResumeSeconds > 0
    readonly property string headerResumeNotice: headerResumable
        ? "Resume from " + headerEpisode.positionText : ""

    property alias header: header
    property alias stateView: stateView
    property alias posterImage: posterImage
    property alias backdropImage: backdropImage
    property alias seasonRow: seasonRow
    property alias seasonRepeater: seasonRepeater
    property alias episodeFlickable: episodeFlickable
    property alias episodeRepeater: episodeRepeater
    property alias episodeColumn: episodeColumn
    property alias castTitle: castTitle
    property alias castRepeater: castRepeater
    property alias headerResumeLabel: headerResumeLabel
    property alias creditWarningLabel: creditWarningLabel

    signal backRequested()
    signal playRequested(string videoId, real startSeconds)
    signal episodeActivated(var episode, string videoId, real startSeconds)
    signal startOverRequested(string videoId)
    signal seasonSelected(string seasonPublicId)
    signal refreshRequested()

    Component.onCompleted: root.initializeSeason()

    onSeriesChanged: root.initializeSeason()

    function seasonIndex(publicId) {
        return root.seasons.findIndex(season => season.key === publicId);
    }

    /** A season that the member has chosen stays while this series has it, also when the series is read again. */
    function initializeSeason() {
        // Not through the properties that follow the series: they change after this.
        const series = root.series;
        if (!series || !series.tabs) return;
        if (root.seasonChosenByUser && series.publicId === root.openSeriesId
                && series.tabs.some(season => season.key === root.selectedSeasonId)) return;
        root.openSeriesId = series.publicId;
        root.seasonChosenByUser = false;
        root.selectedSeasonId = series.opensAt;
        root.currentSeasonIndex = Math.max(0, series.tabs.findIndex(season => season.key === series.opensAt));
        root.currentEpisodeIndex = 0;
    }

    function creditName(credit) {
        return credit && credit.name ? credit.name : "";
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

    function focusSeason(index) {
        if (root.seasonRepeater.count === 0) return false;
        const clamped = Math.max(0, Math.min(root.seasonRepeater.count - 1, index));
        const item = root.seasonRepeater.itemAt(clamped);
        if (!item) return false;
        root.currentSeasonIndex = clamped;
        item.forceActiveFocus();
        return true;
    }

    function selectSeason(publicId) {
        if (publicId.length === 0) return;
        if (root.selectedSeasonId === publicId) return;
        root.selectedSeasonId = publicId;
        root.seasonChosenByUser = true;
        root.currentSeasonIndex = Math.max(0, root.seasonIndex(publicId));
        root.currentEpisodeIndex = 0;
        root.episodeFlickable.contentY = 0;
        root.seasonSelected(publicId);
    }

    function ensureEpisodeVisible(index) {
        const item = root.episodeRepeater.itemAt(index);
        if (!item) return;
        const top = item.y;
        const bottom = top + item.height;
        let y = root.episodeFlickable.contentY;
        const margin = Math.ceil((item.height * (Theme.focus.scale - 1)) / 2
            + Theme.focus.ringOffset + Theme.focus.ringWidth);
        if (top - margin < y) y = top - margin;
        else if (bottom + margin > y + root.episodeFlickable.height) {
            y = bottom + margin - root.episodeFlickable.height;
        }
        const maxY = Math.max(0, root.episodeColumn.height - root.episodeFlickable.height);
        root.episodeFlickable.contentY = Math.max(0, Math.min(maxY, y));
    }

    function focusEpisode(index) {
        if (root.episodeRepeater.count === 0) return false;
        const clamped = Math.max(0, Math.min(root.episodeRepeater.count - 1, index));
        const item = root.episodeRepeater.itemAt(clamped);
        if (!item) return false;
        root.currentEpisodeIndex = clamped;
        item.forceActiveFocus();
        root.ensureEpisodeVisible(clamped);
        return true;
    }

    function playEpisode(episode, startSeconds) {
        if (episode.playsVideoId.length === 0) return;
        root.episodeActivated(episode, episode.playsVideoId, startSeconds);
        root.playRequested(episode.playsVideoId, startSeconds);
    }

    function activatePrimary() {
        if (root.headerEpisode) root.playEpisode(root.headerEpisode, root.headerResumeSeconds);
    }

    function activateStartOver() {
        if (root.headerVideoId.length === 0) return;
        root.startOverRequested(root.headerVideoId);
        root.playEpisode(root.headerEpisode, 0);
    }

    function activateEpisode(index) {
        const episode = root.visibleEpisodes[index];
        if (!episode) return;
        root.currentEpisodeIndex = index;
        root.playEpisode(episode, episode.positionSeconds);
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

    function focusedArea() {
        const focused = root.Window.activeFocusItem;
        if (root.isDescendant(focused, root.header)) return "header";
        for (let i = 0; i < root.seasonRepeater.count; i++) {
            if (root.isDescendant(focused, root.seasonRepeater.itemAt(i))) return "season";
        }
        for (let i = 0; i < root.episodeRepeater.count; i++) {
            if (root.isDescendant(focused, root.episodeRepeater.itemAt(i))) return "episode";
        }
        return "";
    }

    function saveState() {
        return {
            selectedSeasonId: root.selectedSeasonId,
            seasonChosenByUser: root.seasonChosenByUser,
            currentSeasonIndex: root.currentSeasonIndex,
            currentEpisodeIndex: root.currentEpisodeIndex,
            contentY: root.episodeFlickable.contentY,
            focusArea: root.focusedArea()
        };
    }

    function restoreState(state) {
        if (!state) return;
        if (typeof state.selectedSeasonId === "string"
                && root.seasonIndex(state.selectedSeasonId) >= 0) {
            root.selectedSeasonId = state.selectedSeasonId;
            root.seasonChosenByUser = state.seasonChosenByUser === true;
            root.currentSeasonIndex = Math.max(0, root.seasonIndex(state.selectedSeasonId));
        }
        root.episodeFlickable.contentY = Math.max(0, state.contentY || 0);
        if (state.focusArea === "season") {
            root.focusSeason(state.currentSeasonIndex || 0);
        } else if (state.focusArea === "episode" && root.episodeRepeater.count > 0) {
            root.focusEpisode(state.currentEpisodeIndex || 0);
        } else if (state.focusArea === "header") {
            root.header.focusInitial();
        } else {
            root.focusInitial();
        }
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    ListState {
        id: stateView
        objectName: "seriesDetailState"
        anchors.fill: parent
        visible: root.showsState
        state: root.stateName
        heading: root.stateName === "noResults" ? "TV show unavailable" : ""
        message: root.stateName === "noResults"
            ? "This series is no longer in your library." : ""
        autoRetry: root.serverUnreachable
        onRetryRequested: root.refreshRequested()
    }

    DetailHeader {
        id: header
        objectName: "seriesDetailHeader"
        visible: !root.showsState
        x: 0
        y: 0
        width: root.width
        title: root.titleText
        subtitle: root.headerResumeNotice
        primaryActionText: root.headerResumable ? "Resume" : "Play"
        secondaryActionText: "Start Over"
        showSecondaryAction: root.headerResumable && root.headerEpisode !== null
        onBackRequested: root.backRequested()
        onPrimaryActionTriggered: root.activatePrimary()
        onSecondaryActionTriggered: root.activateStartOver()
    }

    Item {
        id: bodyArea
        visible: !root.showsState
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: header.bottom
        anchors.bottom: parent.bottom
        anchors.topMargin: Theme.space.sm

        Column {
            id: leftColumn
            x: Theme.space.md
            y: Theme.space.sm
            width: 320
            spacing: Theme.space.sm

            ArtworkImage {
                id: posterImage
                objectName: "seriesPoster"
                width: 180
                height: 270
                source: root.hasSeries && root.series.posterUrl ? root.series.posterUrl : ""
            }

            ArtworkImage {
                id: backdropImage
                objectName: "seriesBackdrop"
                width: parent.width
                height: 180
                source: root.hasSeries && root.series.backdropUrl ? root.series.backdropUrl : ""
            }

            TypeText {
                id: headerResumeLabel
                objectName: "seriesResumePosition"
                width: parent.width
                visible: text.length > 0
                text: root.headerResumeNotice
                typeRole: Theme.text.bodySm
                color: Theme.color.accentText
                wrapMode: Text.WordWrap
            }

            TypeText {
                id: creditWarningLabel
                objectName: "seriesCreditWarning"
                width: parent.width
                visible: text.length > 0
                text: root.creditWarningText
                typeRole: Theme.text.bodySm
                color: Theme.color.warning
                wrapMode: Text.WordWrap
            }

            TypeText {
                id: overviewLabel
                width: parent.width
                visible: text.length > 0
                text: root.overviewText
                typeRole: Theme.text.bodySm
                color: Theme.color.foreground
                wrapMode: Text.WordWrap
                maximumLineCount: 5
                elide: Text.ElideRight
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
                            width: Math.min(parent.width * 0.45, 130)
                            text: root.creditName(modelData)
                            typeRole: Theme.text.bodySm
                            color: Theme.color.foreground
                            elide: Text.ElideRight
                        }

                        TypeText {
                            width: Math.max(0, parent.width - 130 - Theme.space.sm)
                            text: modelData.castLine
                            typeRole: Theme.text.caption
                            color: Theme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                    }
                }
            }
        }

        Item {
            id: rightArea
            x: leftColumn.x + leftColumn.width + Theme.space.md
            y: Theme.space.sm
            width: Math.max(0, bodyArea.width - x - Theme.space.md)
            height: Math.max(0, bodyArea.height - y - Theme.space.sm)

            Row {
                id: seasonRow
                objectName: "seriesSeasonRow"
                visible: root.seasonRepeater.count > 0
                width: parent.width
                height: visible ? Theme.row.listHeight : 0
                spacing: Theme.space.sm

                Repeater {
                    id: seasonRepeater
                    model: root.seasons

                    delegate: FocusButton {
                        objectName: "seasonButton-" + modelData.number
                        text: modelData.label
                        variant: root.selectedSeasonId === modelData.key ? "primary" : "secondary"
                        onActivated: root.selectSeason(modelData.key)
                        onActiveFocusChanged: {
                            if (activeFocus) root.currentSeasonIndex = index;
                        }
                    }
                }
            }

            Flickable {
                id: episodeFlickable
                objectName: "seriesEpisodeFlickable"
                x: 0
                y: seasonRow.visible ? seasonRow.height + Theme.space.sm : 0
                width: parent.width
                height: Math.max(0, parent.height - y)
                clip: true
                interactive: false
                contentWidth: width
                contentHeight: episodeColumn.height

                Column {
                    id: episodeColumn
                    width: parent.width
                    spacing: Theme.space.xs

                    Repeater {
                        id: episodeRepeater
                        model: root.visibleEpisodes

                        delegate: Focusable {
                            id: episodeRow
                            objectName: "episodeRow-" + index
                            width: episodeColumn.width
                            height: Theme.row.listHeight
                            radius: Theme.radius.md

                            onActivated: root.activateEpisode(index)
                            onActiveFocusChanged: {
                                if (activeFocus) {
                                    root.currentEpisodeIndex = index;
                                    root.ensureEpisodeVisible(index);
                                }
                            }

                            Rectangle {
                                anchors.fill: parent
                                radius: Theme.radius.md
                                color: Theme.color.card
                                border.color: Theme.color.border
                                border.width: 2
                            }

                            ArtworkImage {
                                anchors.left: parent.left
                                anchors.verticalCenter: parent.verticalCenter
                                anchors.leftMargin: Theme.space.sm
                                width: 128
                                height: 72
                                radius: Theme.radius.sm
                                source: modelData && modelData.stillUrl ? modelData.stillUrl : ""
                            }

                            Column {
                                anchors.left: parent.left
                                anchors.leftMargin: Theme.space.sm + 128 + Theme.space.sm
                                anchors.right: resumeText.left
                                anchors.rightMargin: Theme.space.sm
                                anchors.verticalCenter: parent.verticalCenter
                                spacing: 0

                                TypeText {
                                    width: parent.width
                                    text: modelData.displayName
                                    typeRole: Theme.text.body
                                    color: Theme.color.foreground
                                    elide: Text.ElideRight
                                }

                                TypeText {
                                    width: parent.width
                                    visible: text.length > 0
                                    text: modelData.label
                                    typeRole: Theme.text.caption
                                    color: Theme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }

                            TypeText {
                                id: resumeText
                                anchors.right: parent.right
                                anchors.rightMargin: Theme.space.md
                                anchors.verticalCenter: parent.verticalCenter
                                width: Math.min(implicitWidth, parent.width * 0.28)
                                text: modelData.stateText
                                typeRole: Theme.text.bodySm
                                color: Theme.color.mutedForeground
                                horizontalAlignment: Text.AlignRight
                                elide: Text.ElideRight
                            }
                        }
                    }
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        if (root.showsState) return;
        const key = event.key;
        const focused = root.Window.activeFocusItem;
        const area = root.focusedArea();

        if (area === "header") {
            if (key === Qt.Key_Left || key === Qt.Key_Right) {
                const buttons = root.headerButtons();
                let index = root.focusedHeaderIndex();
                if (buttons.length > 0 && index >= 0) {
                    index += key === Qt.Key_Right ? 1 : -1;
                    if (index < 0) index = buttons.length - 1;
                    else if (index >= buttons.length) index = 0;
                    buttons[index].forceActiveFocus();
                }
                event.accepted = true;
            } else if (key === Qt.Key_Down) {
                if (!root.focusSeason(Math.max(0, root.seasonIndex(root.selectedSeasonId)))) {
                    root.focusEpisode(0);
                }
                event.accepted = true;
            }
            return;
        }

        if (area === "season") {
            if (key === Qt.Key_Left) {
                if (root.focusSeason(root.currentSeasonIndex - 1)) {
                    root.selectSeason(root.seasons[root.currentSeasonIndex].publicId);
                }
                event.accepted = true;
            } else if (key === Qt.Key_Right) {
                if (root.focusSeason(root.currentSeasonIndex + 1)) {
                    root.selectSeason(root.seasons[root.currentSeasonIndex].publicId);
                }
                event.accepted = true;
            } else if (key === Qt.Key_Down) {
                if (!root.focusEpisode(root.currentEpisodeIndex)) root.focusEpisode(0);
                event.accepted = true;
            } else if (key === Qt.Key_Up) {
                root.header.focusInitial();
                event.accepted = true;
            }
            return;
        }

        if (area === "episode") {
            if (key === Qt.Key_Up) {
                if (root.currentEpisodeIndex > 0) root.focusEpisode(root.currentEpisodeIndex - 1);
                else root.focusSeason(root.currentSeasonIndex);
                event.accepted = true;
            } else if (key === Qt.Key_Down) {
                if (!root.focusEpisode(root.currentEpisodeIndex + 1)) {
                    root.ensureEpisodeVisible(root.currentEpisodeIndex);
                }
                event.accepted = true;
            } else if (key === Qt.Key_Left) {
                root.focusSeason(root.currentSeasonIndex);
                event.accepted = true;
            }
        }
    }
}
