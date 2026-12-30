import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The page of a series: at the left its poster, its title and the episode to go on with, at the right the episodes of a
 * season. The last tab has the whole text about the series and its cast.
 */
FocusScope {
    id: root
    /** The core's series with what describeEpisodesOf() adds. */
    property var series: null
    property var episodes: []
    property var credits: []
    property bool loading: false
    property bool serverUnreachable: false
    property string errorMessage: ""
    /** About those of a group who cannot see the series. */
    property string creditWarning: ""

    /** The key of the open tab: of a season, or `about`. */
    property string openTab: ""
    property int currentEpisodeIndex: 0
    property bool tabChosen: false
    property string openSeriesId: ""

    readonly property bool hasSeries: (root.series?.name ?? null) !== null
    readonly property bool showsState: !root.hasSeries
    readonly property bool hasAbout: root.hasSeries && ((root.series.overview ?? "").length > 0 || Array.from(root.credits ?? []).length > 0)
    readonly property var tabs: Array.from(root.series?.tabs ?? []).concat(root.hasAbout ? [{ key: "about", label: "About" }] : [])
    readonly property var visibleEpisodes: Array.from(root.episodes ?? []).filter(episode => episode.seasonKey === root.openTab)
    /** The one that Play plays, whichever season is open. */
    readonly property var nextEpisode: Array.from(root.episodes ?? []).find(episode => episode.publicId === root.series?.playsEpisodeId) ?? null

    readonly property alias stateView: stateView
    readonly property alias picture: picture
    readonly property alias titleText: titleLabel
    readonly property alias actions: actions
    readonly property alias creditWarningLabel: warningLabel
    readonly property alias tabRow: tabRow
    readonly property alias episodeList: episodeList
    readonly property alias emptyState: emptyState
    readonly property alias aboutText: aboutText
    readonly property alias castList: castList

    signal playRequested(string videoId, real startSeconds)
    signal refreshRequested()

    Component.onCompleted: root.takeSeries()
    onSeriesChanged: root.takeSeries()

    /** A season that the member has chosen stays while this series has it, also when the series is read again. */
    function takeSeries() {
        // Not through the properties that follow the series: they change after this.
        const series = root.series;
        if (!series || !series.tabs) return;
        if (root.tabChosen && series.publicId === root.openSeriesId
                && (root.openTab === "about" || series.tabs.some(tab => tab.key === root.openTab))) return;
        const isNew = series.publicId !== root.openSeriesId || root.openTab !== series.opensAt;
        root.openSeriesId = series.publicId;
        root.tabChosen = false;
        root.openTab = series.opensAt;
        if (isNew) Qt.callLater(root.showNextEpisode);
    }

    /** A long season opens where the member is, with the episode before it in view. */
    function showNextEpisode() {
        root.currentEpisodeIndex = Math.max(0, root.visibleEpisodes.findIndex(episode => episode.publicId === root.nextEpisode?.publicId));
        const isInView = (root.currentEpisodeIndex + 1) * episodeList.step <= episodeList.height;
        episodeList.scrollTo(isInView ? -Infinity : (root.currentEpisodeIndex - 1) * episodeList.step - episodeList.ringSpace);
    }

    function chooseTab(key) {
        if (root.openTab === key) return;
        root.openTab = key;
        root.tabChosen = true;
        root.currentEpisodeIndex = 0;
        episodeList.scrollTo(-Infinity);
    }

    function play(episode, fromStart) {
        if (episode.playsVideoId.length > 0) root.playRequested(episode.playsVideoId, fromStart ? 0 : episode.positionSeconds);
    }

    function focusEpisode(index): bool {
        if (root.visibleEpisodes.length === 0) return false;
        root.currentEpisodeIndex = Math.max(0, Math.min(root.visibleEpisodes.length - 1, index));
        return episodeList.focusRow(root.currentEpisodeIndex);
    }

    /** False when there is one season alone, which needs no tab. */
    function focusTabs(): bool {
        if (tabRow.visible) tabRow.focusInitial();
        return tabRow.visible;
    }

    function focusInitial() {
        if (root.showsState) return stateView.focusInitial();
        if (!actions.focusInitial() && !root.focusEpisode(root.currentEpisodeIndex) && !root.focusTabs()) emptyState.focusInitial();
    }

    /** What had the focus may have gone with the news. A list that has become empty still has it. */
    function keepFocus() {
        if (!root.visible || !root.activeFocus || root.showsState) return;
        const isInPlace = actions.activeFocus || tabRow.activeFocus
            || (root.visibleEpisodes.length > 0 ? episodeList.hasFocus : emptyState.activeFocus);
        if (!isInPlace) root.focusInitial();
    }

    onVisibleEpisodesChanged: Qt.callLater(root.keepFocus)
    onShowsStateChanged: Qt.callLater(() => { if (root.visible && root.activeFocus) root.focusInitial(); })

    function saveState() {
        return {
            openTab: root.openTab,
            tabChosen: root.tabChosen,
            episode: root.currentEpisodeIndex,
            contentY: episodeList.flickable.contentY,
            place: episodeList.hasFocus ? "episodes" : tabRow.activeFocus ? "tabs" : "actions"
        };
    }

    function restoreState(state) {
        if (!state || root.showsState) return root.focusInitial();
        if (root.tabs.some(tab => tab.key === state.openTab)) {
            root.openTab = state.openTab;
            root.tabChosen = state.tabChosen;
        }
        episodeList.scrollTo(state.contentY);
        root.currentEpisodeIndex = state.episode;
        if (state.place === "episodes" && root.focusEpisode(state.episode)) return;
        if (state.place === "tabs" && root.focusTabs()) return;
        root.focusInitial();
    }

    ListState {
        id: stateView
        objectName: "seriesDetailState"
        anchors.fill: parent
        visible: root.showsState
        state: root.loading ? "loading" : root.serverUnreachable ? "serverUnreachable" : "rowError"
        heading: state === "rowError" ? "This show cannot be shown" : ""
        message: state === "rowError" ? root.errorMessage || "It is no longer in your library." : ""
        onRetryRequested: root.refreshRequested()
    }

    Column {
        id: about
        readonly property int textLine: Math.ceil(Theme.text.bodySm.size * Theme.text.bodySm.lineHeight)
        /** Everything below the picture, with three lines of the text, for which the picture makes room. */
        readonly property real rest: titleLabel.height + (factsLabel.visible ? factsLabel.height : 0) + gap.height + actions.height
            + (warningLabel.visible ? warningLabel.height : 0) + (overviewLabel.text.length > 0 ? overviewLabel.topPadding + 3 * about.textLine : 0)
        x: Theme.space.md
        width: Math.min(420, Math.round((root.width - 2 * Theme.space.md) * 0.42))
        visible: !root.showsState

        TitlePicture {
            id: picture
            objectName: "seriesPicture"
            title: titleLabel.text
            posterUrl: root.series?.posterUrl ?? ""
            backdropUrl: root.series?.backdropUrl ?? ""
            posterWidth: Math.max(0, Math.min(300, about.width, Math.floor((root.height - about.rest) * 2 / 3)))
            backdropWidth: about.width
        }

        TypeText {
            id: titleLabel
            objectName: "seriesTitle"
            width: about.width
            topPadding: 20
            text: root.series?.name ?? ""
            typeRole: wholeTitle.lineCount > 3 || wholeTitle.contentWidth > about.width ? Theme.text.title : Theme.text.titleLg
            wrapMode: Text.Wrap
            maximumLineCount: 3
            Accessible.role: Accessible.Heading
            Accessible.name: text

            /** Long titles, and words that are wider than the column, get a smaller size. */
            TypeText {
                id: wholeTitle
                visible: false
                width: about.width
                text: titleLabel.text
                typeRole: Theme.text.titleLg
                wrapMode: Text.WordWrap
            }
        }

        TypeText {
            id: factsLabel
            objectName: "seriesFacts"
            width: about.width
            topPadding: 4
            visible: text.length > 0
            text: [root.series?.seasonCountText, root.series?.episodeCountText].filter(part => part).join(" · ")
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
            wrapMode: Text.Wrap
        }

        Item {
            id: gap
            width: 1
            height: 24
        }

        PlayActions {
            id: actions
            objectName: "seriesActions"
            width: about.width
            playable: (root.nextEpisode?.playsVideoId ?? "").length > 0
            refusal: root.nextEpisode?.unavailableText ?? ""
            positionText: root.nextEpisode?.positionText ?? ""
            label: root.nextEpisode?.label ?? ""
            onPlayed: function(fromStart) { root.play(root.nextEpisode, fromStart); }
        }

        TypeText {
            id: warningLabel
            objectName: "seriesCreditWarning"
            width: about.width
            topPadding: 24
            visible: text.length > 0
            text: root.creditWarning
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            wrapMode: Text.Wrap
        }

        TypeText {
            id: overviewLabel
            objectName: "seriesOverview"
            readonly property real room: root.height - y - topPadding
            width: about.width
            topPadding: 24
            visible: text.length > 0 && overviewLabel.room >= about.textLine
            text: root.series?.overview ?? ""
            typeRole: Theme.text.bodySm
            wrapMode: Text.Wrap
            maximumLineCount: Math.max(1, Math.floor(overviewLabel.room / about.textLine))
        }
    }

    Item {
        id: content
        x: about.x + about.width + Theme.space.xl
        width: root.width - x - Theme.space.md
        height: root.height
        visible: !root.showsState

        TabRow {
            id: tabRow
            objectName: "seriesTabs"
            width: parent.width
            visible: root.tabs.length > 1
            tabs: root.tabs
            current: root.openTab
            onChosen: function(key) { root.chooseTab(key); }
        }

        FocusList {
            id: episodeList
            objectName: "seriesEpisodeList"
            x: -ringSpace
            y: (tabRow.visible ? tabRow.height + Theme.space.sm : 0) - ringSpace
            width: parent.width + 2 * ringSpace
            height: parent.height + ringSpace - y
            visible: root.openTab !== "about"
            rowHeight: 132
            model: root.visibleEpisodes

            delegate: EpisodeRow {
                required property int index
                required property var modelData
                objectName: "episodeRow-" + index
                width: ListView.view.width
                height: episodeList.rowHeight
                episode: modelData
                onActivated: {
                    root.currentEpisodeIndex = index;
                    root.play(modelData, false);
                }
                onActiveFocusChanged: if (activeFocus) root.currentEpisodeIndex = index
            }
        }

        ListState {
            id: emptyState
            objectName: "seriesEmptyState"
            y: tabRow.visible ? tabRow.height + Theme.space.sm : 0
            width: parent.width
            height: parent.height - y
            visible: root.openTab !== "about" && root.visibleEpisodes.length === 0
            state: "emptyHome"
            heading: "This show has no episodes yet"
            message: "They appear here after a library scan."
            onRetryRequested: root.refreshRequested()
        }

        Column {
            id: aboutText
            readonly property int textLine: Math.ceil(Theme.text.body.size * Theme.text.body.lineHeight)
            x: Theme.space.sm
            y: tabRow.height + Theme.space.md
            width: Math.min(parent.width - x, 1100)
            visible: root.openTab === "about"
            spacing: Theme.space.md

            TypeText {
                objectName: "seriesWholeOverview"
                width: parent.width
                visible: text.length > 0
                text: root.series?.overview ?? ""
                typeRole: Theme.text.body
                wrapMode: Text.Wrap
                maximumLineCount: Math.max(1, Math.floor((content.height - aboutText.y - castList.leastHeight - aboutText.spacing) / aboutText.textLine))
            }

            CastList {
                id: castList
                width: parent.width
                room: content.height - aboutText.y - y
                credits: root.credits
            }
        }
    }

    Keys.onPressed: function(event) {
        if (root.showsState) return;
        const isInEmpty = emptyState.activeFocus, isInList = episodeList.hasFocus && !isInEmpty, isInTabs = tabRow.activeFocus;
        if (event.key === Qt.Key_Down) {
            if (isInList) root.focusEpisode(root.currentEpisodeIndex + 1);
            else if (isInTabs && !root.focusEpisode(root.currentEpisodeIndex) && emptyState.visible) emptyState.focusInitial();
        } else if (event.key === Qt.Key_Up) {
            if (isInList && root.currentEpisodeIndex > 0) root.focusEpisode(root.currentEpisodeIndex - 1);
            else if (isInList || isInEmpty) root.focusTabs();
        } else if (event.key === Qt.Key_Right && !isInList && !isInTabs && !isInEmpty) {
            if (!root.focusEpisode(root.currentEpisodeIndex) && !root.focusTabs() && emptyState.visible) emptyState.focusInitial();
        } else if (event.key !== Qt.Key_Left || !(isInList || isInTabs || isInEmpty) || !actions.focusInitial()) {
            return;
        }
        event.accepted = true;
    }
}
