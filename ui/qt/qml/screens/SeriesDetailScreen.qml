import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    property var series: null
    property var episodes: []
    property var credits: []
    property var nextEpisode: null
    property string nextEpisodeId: ""
    property bool loading: false
    property bool serverUnreachable: false
    property string errorMessage: ""
    property var creditExcludedMembers: []
    property string creditWarning: ""
    property string selectedSeasonId: ""
    property int currentSeasonIndex: 0
    property int currentEpisodeIndex: 0
    property bool showingSeasonSelection: false
    property bool seasonChosenByUser: false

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
    readonly property var seasons: buildSeasons()
    readonly property var selectedSeason: findSeason(selectedSeasonId)
    readonly property var visibleEpisodes: filterEpisodes()
    readonly property string selectedSeasonLabel: selectedSeason ? seasonLabel(selectedSeason) : ""

    readonly property var headerEpisode: findHeaderEpisode()
    readonly property string headerVideoId: episodeVideoId(headerEpisode)
    readonly property real headerResumeSeconds: headerEpisode ? episodeResumeSeconds(headerEpisode) : 0
    readonly property bool headerResumable: headerResumeSeconds > 0
    readonly property string headerResumeNotice: headerResumable
        ? "Resume from " + formatDuration(headerResumeSeconds) : ""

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
    onNextEpisodeChanged: root.initializeSeason()
    onNextEpisodeIdChanged: root.initializeSeason()
    onEpisodesChanged: {
        if (!root.seasonChosenByUser && (root.nextEpisode || root.nextEpisodeId.length > 0)) {
            root.initializeSeason();
        }
    }

    function padNumber(value) {
        return value < 10 ? "0" + value : String(value);
    }

    function formatDuration(seconds) {
        if (typeof seconds !== "number" || !isFinite(seconds) || seconds < 0) return "—";
        const total = Math.round(seconds);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        if (hours > 0) return padNumber(hours) + ":" + padNumber(minutes) + ":" + padNumber(secs);
        return padNumber(minutes) + ":" + padNumber(secs);
    }

    function buildSeasons() {
        const out = [];
        if (!root.hasSeries) return out;
        const source = root.series.seasons || [];
        for (let i = 0; i < source.length; i++) {
            if (source[i] && source[i].publicId) out.push(source[i]);
        }
        out.sort(function(a, b) { return (a.number || 0) - (b.number || 0); });
        if (root.series.unseasonedCount > 0) {
            let hasUnseasoned = false;
            for (let i = 0; i < out.length; i++) {
                if (out[i].publicId === "unseasoned") hasUnseasoned = true;
            }
            if (!hasUnseasoned) {
                out.push({
                    publicId: "unseasoned",
                    number: 0,
                    name: "Unseasoned",
                    ownedCount: root.series.unseasonedCount,
                    totalCount: root.series.unseasonedCount,
                    watchedCount: 0
                });
            }
        }
        return out;
    }

    function findSeason(publicId) {
        const list = root.seasons;
        for (let i = 0; i < list.length; i++) {
            if (list[i].publicId === publicId) return list[i];
        }
        return list.length > 0 ? list[0] : null;
    }

    function seasonIndex(publicId) {
        const list = root.seasons;
        for (let i = 0; i < list.length; i++) {
            if (list[i].publicId === publicId) return i;
        }
        return -1;
    }

    function seasonNumber(publicId) {
        const season = root.findSeason(publicId);
        return season ? season.number : null;
    }

    function seasonLabel(season) {
        if (!season) return "";
        if (season.publicId === "unseasoned") return "Unseasoned";
        if (season.name && season.name.length > 0) return season.name;
        return season.number > 0 ? "Season " + season.number : "Unseasoned";
    }

    function episodeSeasonPublicId(episode) {
        if (!episode) return "";
        if (episode.seasonPublicId) return episode.seasonPublicId;
        if (episode.seasonNumber !== null && episode.seasonNumber !== undefined && episode.seasonNumber > 0) {
            const list = root.seasons;
            for (let i = 0; i < list.length; i++) {
                if (list[i].number === episode.seasonNumber) return list[i].publicId;
            }
        }
        return "unseasoned";
    }

    function computeInitialSeason() {
        if (!root.hasSeries) return "";
        const list = root.seasons;
        if (list.length === 0) return "";
        if (root.nextEpisode && root.nextEpisode.seasonNumber !== null
                && root.nextEpisode.seasonNumber !== undefined) {
            for (let i = 0; i < list.length; i++) {
                if (list[i].number === root.nextEpisode.seasonNumber) return list[i].publicId;
            }
        }
        const nextId = root.nextEpisode && root.nextEpisode.titleId
            ? root.nextEpisode.titleId : root.nextEpisodeId;
        if (nextId && root.episodes && root.episodes.length > 0) {
            for (let i = 0; i < root.episodes.length; i++) {
                const episode = root.episodes[i];
                if (episode && episode.publicId === nextId) return root.episodeSeasonPublicId(episode);
            }
        }
        let firstNumbered = null;
        for (let i = 0; i < list.length; i++) {
            if (list[i].number > 0 && (firstNumbered === null || list[i].number < firstNumbered.number)) {
                firstNumbered = list[i];
            }
        }
        if (firstNumbered) return firstNumbered.publicId;
        if (root.series.unseasonedCount > 0) return "unseasoned";
        return list[0].publicId;
    }

    function initializeSeason() {
        if (root.showingSeasonSelection === true) return;
        root.seasonChosenByUser = false;
        root.selectedSeasonId = root.computeInitialSeason();
        root.currentSeasonIndex = Math.max(0, root.seasonIndex(root.selectedSeasonId));
        root.currentEpisodeIndex = 0;
    }

    function filterEpisodes() {
        const out = [];
        const source = root.episodes || [];
        if (source.length === 0) return out;
        const season = root.selectedSeason;
        if (!season) return out;
        const selected = root.selectedSeasonId;
        for (let i = 0; i < source.length; i++) {
            const episode = source[i];
            if (!episode) continue;
            if (root.episodeSeasonPublicId(episode) === selected) out.push(episode);
            else if (selected === "unseasoned" && (episode.seasonNumber === null
                    || episode.seasonNumber === undefined || episode.seasonNumber === 0)) out.push(episode);
        }
        return out;
    }

    function episodeLabel(episode) {
        if (!episode) return "";
        const season = episode.seasonNumber;
        const number = episode.episodeNumber !== null && episode.episodeNumber !== undefined
            ? episode.episodeNumber : episode.absoluteNumber;
        const parts = [];
        if (season !== null && season !== undefined && season > 0) parts.push("S" + padNumber(season));
        if (number !== null && number !== undefined) parts.push("E" + padNumber(number));
        return parts.join(" ");
    }

    function episodeTitle(episode) {
        if (!episode) return "";
        if (episode.name) return episode.name;
        const label = root.episodeLabel(episode);
        return label.length > 0 ? label : "Episode";
    }

    function episodeVideoId(episode) {
        if (!episode) return "";
        const videos = episode.videos || [];
        const preferred = episode.defaultVideoPublicId || "";
        for (let i = 0; i < videos.length; i++) {
            if (videos[i] && videos[i].publicId === preferred) return videos[i].publicId;
        }
        if (preferred.length > 0) return preferred;
        for (let i = 0; i < videos.length; i++) {
            if (videos[i] && videos[i].publicId) return videos[i].publicId;
        }
        return "";
    }

    function episodeResumeSeconds(episode) {
        if (!episode) return 0;
        const videos = episode.videos || [];
        const preferred = episode.defaultVideoPublicId || "";
        let chosen = null;
        for (let i = 0; i < videos.length; i++) {
            if (videos[i] && videos[i].publicId === preferred) chosen = videos[i];
        }
        if (!chosen && videos.length > 0) chosen = videos[0];
        if (chosen && typeof chosen.positionSeconds === "number" && chosen.positionSeconds > 0) {
            return chosen.positionSeconds;
        }
        return 0;
    }

    function episodeResumeNotice(episode) {
        const seconds = root.episodeResumeSeconds(episode);
        if (seconds > 0) return "Resume at " + formatDuration(seconds);
        const progress = episode && typeof episode.progress === "number" ? episode.progress : 0;
        if (progress > 0 && progress < 1) return "In progress";
        if (episode && episode.watched) return "Watched";
        const airDate = episode && episode.airDate ? episode.airDate : "";
        return airDate;
    }

    function findHeaderEpisode() {
        const list = root.visibleEpisodes;
        if (list.length === 0) return null;
        const nextId = root.nextEpisode && root.nextEpisode.titleId
            ? root.nextEpisode.titleId : root.nextEpisodeId;
        if (nextId) {
            for (let i = 0; i < list.length; i++) {
                if (list[i] && list[i].publicId === nextId) return list[i];
            }
        }
        for (let i = 0; i < list.length; i++) {
            if (list[i] && !list[i].watched) return list[i];
        }
        return list[0];
    }

    function creditName(credit) {
        return credit && credit.name ? credit.name : "";
    }

    function creditDetail(credit) {
        if (!credit) return "";
        const roleObject = credit.role && typeof credit.role === "object" ? credit.role : null;
        const character = roleObject && roleObject.characterName
            ? roleObject.characterName : (credit.characterName || "");
        const job = roleObject && roleObject.job ? roleObject.job : (credit.job || "");
        const roleName = roleObject && roleObject.role
            ? roleObject.role : (typeof credit.role === "string" ? credit.role : "");
        if (character.length > 0 && job.length > 0) return character + " · " + job;
        if (character.length > 0) return character;
        if (job.length > 0) return job;
        return roleName;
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
        root.showingSeasonSelection = true;
        root.selectedSeasonId = publicId;
        root.showingSeasonSelection = false;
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
        const videoId = root.episodeVideoId(episode);
        if (videoId.length === 0) return;
        const start = typeof startSeconds === "number" && startSeconds > 0 ? startSeconds : 0;
        root.episodeActivated(episode, videoId, start);
        root.playRequested(videoId, start);
    }

    function activatePrimary() {
        const episode = root.headerEpisode;
        if (!episode) return;
        root.playEpisode(episode, root.headerResumable ? root.headerResumeSeconds : 0);
    }

    function activateStartOver() {
        const episode = root.headerEpisode;
        if (!episode) return;
        const videoId = root.episodeVideoId(episode);
        if (videoId.length === 0) return;
        root.startOverRequested(videoId);
        root.episodeActivated(episode, videoId, 0);
        root.playRequested(videoId, 0);
    }

    function activateEpisode(index) {
        const episode = root.visibleEpisodes[index];
        if (!episode) return;
        root.currentEpisodeIndex = index;
        root.playEpisode(episode, root.episodeResumeSeconds(episode));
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
            root.showingSeasonSelection = true;
            root.selectedSeasonId = state.selectedSeasonId;
            root.showingSeasonSelection = false;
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
                            text: root.creditDetail(modelData)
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
                        text: root.seasonLabel(modelData)
                        variant: root.selectedSeasonId === modelData.publicId ? "primary" : "secondary"
                        onActivated: root.selectSeason(modelData.publicId)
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
                                    text: root.episodeTitle(modelData)
                                    typeRole: Theme.text.body
                                    color: Theme.color.foreground
                                    elide: Text.ElideRight
                                }

                                TypeText {
                                    width: parent.width
                                    visible: text.length > 0
                                    text: root.episodeLabel(modelData)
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
                                text: root.episodeResumeNotice(modelData)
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
