import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * TV series detail: seasons tabs, episode list with play/resume and an action menu, series and
 * season watched actions, next episode, extras, credits and paging.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "tv.series"
    property bool selfNavigating: false
    property string title: root.displayTitle

    property var series: null
    property bool loading: false
    property string errorMessage: ""
    property bool notFound: false
    property string selectedSeasonId: ""
    property var episodes: []
    property var episodesMeta: ({})
    property bool episodesLoading: false
    property string episodesError: ""
    property int episodesPage: 1
    property bool refreshing: false
    property var credits: []
    property var creditsMeta: ({})
    property bool creditsLoading: false
    property string creditsError: ""
    property int creditsPage: 1
    property var nextEpisode: null

    readonly property string seriesId: root.param("publicId")
    readonly property string displayTitle: root.notFound ? "Series unavailable"
        : (root.series && root.series.name ? String(root.series.name) : "TV Series")
    readonly property var seasons: root.sortedSeasons()
    readonly property var seasonTabs: root.buildSeasonTabs()
    readonly property var selectedSeason: root.findSeason(root.selectedSeasonId)
    readonly property int selectedOwnedCount: root.selectedSeason
        ? Number(root.selectedSeason.ownedCount) || 0
        : (root.selectedSeasonId === "unseasoned" && root.series
            ? Number(root.series.unseasonedCount) || 0 : 0)
    readonly property int selectedTotalCount: root.selectedSeason
        ? Number(root.selectedSeason.totalCount) || 0
        : (root.selectedSeasonId === "unseasoned" && root.series
            ? Number(root.series.unseasonedCount) || 0 : 0)
    readonly property string episodeCountText: root.selectedOwnedCount + " of "
        + root.selectedTotalCount + " episodes"
    readonly property var extras: root.series && root.series.extras ? root.series.extras : []
    readonly property bool hasSeasons: root.series !== null && (root.seasons.length > 0
        || Number(root.series.unseasonedCount) > 0)
    readonly property bool empty: !root.loading && root.errorMessage.length === 0
        && (root.notFound || root.series === null)
    readonly property string emptyText: root.notFound ? "This series is unavailable."
        : "Could not load this series."
    readonly property bool episodesEmpty: !root.episodesLoading && root.episodesError.length === 0
        && root.episodes.length === 0
    readonly property int episodePages: Math.max(1, Number(root.episodesMeta && root.episodesMeta.last_page) || 1)
    readonly property int episodeCurrentPage: Number(root.episodesMeta && root.episodesMeta.current_page)
        || root.episodesPage
    readonly property string nextEpisodeTitle: root.nextEpisode && root.nextEpisode.title
        ? String(root.nextEpisode.title) : ""

    readonly property alias stateView: stateViewItem
    readonly property alias seasonTabsControl: seasonTabsItem
    readonly property alias episodeRepeater: episodeRepeaterItem
    readonly property alias episodeStateView: episodeStateViewItem
    readonly property alias episodePreviousButton: episodePreviousButtonItem
    readonly property alias episodeNextButton: episodeNextButtonItem
    readonly property alias seriesWatchMenu: seriesWatchMenuItem
    readonly property alias seasonWatchMenu: seasonWatchMenuItem
    readonly property alias nextEpisodeCard: nextEpisodeCardItem
    readonly property alias nextEpisodePlayButton: nextEpisodePlayButtonItem
    readonly property alias extrasRow: extrasRowItem
    readonly property alias creditsList: creditsListControl

    focus: false
    activeFocusOnTab: true
    anchors.fill: parent

    function param(name) {
        if (!root.params || root.params[name] === undefined) return "";
        return String(root.params[name]);
    }

    function focusInitial() { root.forceActiveFocus(); }

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

    function queryParam(name, fallback) {
        const source = root.router && root.router.query ? root.router.query : root.params;
        if (source && source[name] !== undefined && source[name] !== null) return String(source[name]);
        return fallback;
    }

    function navigate(path, replace) {
        if (!root.router) return;
        root.selfNavigating = true;
        try {
            if (replace === true && typeof root.router.replace === "function") root.router.replace(path);
            else if (typeof root.router.navigate === "function") root.router.navigate(path);
        } finally { root.selfNavigating = false; }
    }

    function sortedSeasons() {
        const source = root.series && root.series.seasons ? root.series.seasons : [];
        const list = [];
        for (let i = 0; i < source.length; ++i) if (source[i]) list.push(source[i]);
        list.sort(function(a, b) { return Number(a && a.number || 0) - Number(b && b.number || 0); });
        return list;
    }

    function findSeason(publicId) {
        for (let i = 0; i < root.seasons.length; ++i) {
            if (root.seasons[i] && String(root.seasons[i].publicId) === String(publicId)) return root.seasons[i];
        }
        return null;
    }

    function seasonLabel(season) {
        if (!season) return "Specials";
        if (Number(season.number) === 0) return "Specials";
        return season.name ? String(season.name) : "Season " + String(season.number);
    }

    function buildSeasonTabs() {
        const tabs = [];
        const specials = [];
        for (let i = 0; i < root.seasons.length; ++i) {
            const season = root.seasons[i];
            if (!season) continue;
            if (Number(season.number) === 0) specials.push(season);
            else tabs.push({ key: String(season.publicId), label: root.seasonLabel(season) });
        }
        if (root.series && Number(root.series.unseasonedCount) > 0) {
            tabs.push({ key: "unseasoned", label: "Unseasoned" });
        }
        for (let i = 0; i < specials.length; ++i) {
            tabs.push({ key: String(specials[i].publicId), label: root.seasonLabel(specials[i]) });
        }
        return tabs;
    }

    function determineDefaultSeason() {
        const requested = root.queryParam("season", "");
        if (requested === "unseasoned" && root.series && Number(root.series.unseasonedCount) > 0) {
            return "unseasoned";
        }
        if (requested.length > 0 && root.findSeason(requested)) return requested;
        let regular = undefined;
        for (let i = 0; i < root.seasons.length; ++i) {
            if (Number(root.seasons[i].number) > 0) {
                regular = root.seasons[i];
                break;
            }
        }
        if (regular !== undefined) return String(regular.publicId);
        if (root.series && Number(root.series.unseasonedCount) > 0) return "unseasoned";
        if (root.seasons.length > 0) return String(root.seasons[0].publicId);
        return "unseasoned";
    }

    function buildPath() {
        const parts = [];
        if (root.selectedSeasonId.length > 0) parts.push("season=" + root.encode(root.selectedSeasonId));
        if (root.episodesPage > 1) parts.push("page=" + root.episodesPage);
        return "/tv/series/" + root.encode(root.seriesId)
            + (parts.length > 0 ? "?" + parts.join("&") : "");
    }

    function load() {
        root.credits = [];
        root.creditsMeta = {};
        root.nextEpisode = null;
        root.episodes = [];
        root.episodesMeta = {};
        root.errorMessage = "";
        root.notFound = false;
        root.episodesError = "";
        root.creditsError = "";
        if (!root.api || typeof root.api.get !== "function" || root.seriesId.length === 0) {
            root.loading = false;
            root.series = null;
            return;
        }
        root.loading = true;
        root.api.get("/api/tv/series/" + root.encode(root.seriesId), function(response) {
            if (!response || response.ok !== true) {
                root.loading = false;
                if (response && response.status === 404) {
                    root.notFound = true;
                    root.series = null;
                    return;
                }
                root.errorMessage = response && response.error ? String(response.error)
                    : "Failed to load series.";
                root.series = null;
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            if (!data || typeof data !== "object") {
                root.loading = false;
                root.errorMessage = "Failed to load series.";
                root.series = null;
                return;
            }
            root.series = data;
            root.selectedSeasonId = root.determineDefaultSeason();
            root.episodesPage = Math.max(1, Number(root.queryParam("page", "1")) || 1);
            root.errorMessage = "";
            root.loadEpisodes();
            root.loadCredits(1);
            root.loadNext();
            root.loading = false;
        });
    }

    function reload() { root.load(); }

    function loadEpisodes() {
        if (!root.api || typeof root.api.getWithQuery !== "function" || !root.series) {
            root.episodesLoading = false;
            return;
        }
        if (root.selectedOwnedCount <= 0) {
            root.episodes = [];
            root.episodesMeta = {};
            root.episodesLoading = false;
            root.episodesError = "";
            return;
        }
        root.episodesLoading = true;
        root.episodesError = "";
        root.readEpisodes(function(response) {
            root.episodesLoading = false;
            if (response && response.ok === true) return;
            root.episodesError = response && response.error ? String(response.error)
                : "Unable to load results. Try again.";
            root.episodes = [];
        });
    }

    /** Takes over the episodes of an answer that carries them; the page keeps those it has otherwise. */
    function readEpisodes(done) {
        const query = { page: root.episodesPage, limit: 50 };
        if (root.selectedSeasonId === "unseasoned") query.unseasoned = true;
        else query.season = root.selectedSeasonId;
        const requestedSeason = root.selectedSeasonId;
        const requestedPage = root.episodesPage;
        root.api.getWithQuery("/api/tv/series/" + root.encode(root.seriesId) + "/episodes", query,
                              function(response) {
            if (root.selectedSeasonId !== requestedSeason || root.episodesPage !== requestedPage) return;
            if (response && response.ok === true) {
                const body = response.data || {};
                root.episodes = Array.isArray(body.data) ? body.data : [];
                root.episodesMeta = body.meta && typeof body.meta === "object" ? body.meta : {};
            }
            done(response);
        });
    }

    /** Reads what playing or marking an episode, season or series changes. */
    function refreshProgress() {
        if (!root.series || root.episodesLoading || root.selectedOwnedCount <= 0) return;
        root.refreshing = true;
        root.readEpisodes(function() { root.refreshing = false; });
        root.loadNext();
    }

    function watchedSaved(ok, error) {
        if (ok) root.refreshProgress();
        else DesktopToasts.error(error);
    }

    function loadNext() {
        if (!root.api || typeof root.api.getWithQuery !== "function") return;
        const seriesName = root.series && root.series.name ? String(root.series.name) : "";
        root.api.getWithQuery("/api/user/up-next", { offset: 0, limit: 20 }, function(response) {
            if (!response || response.ok !== true) return;
            const body = response.data || {};
            const items = Array.isArray(body.data && body.data.items) ? body.data.items : [];
            root.nextEpisode = items.find(item => item && String(item.titleKind) === "episode"
                && (seriesName.length === 0 || !item.seriesTitle || String(item.seriesTitle) === seriesName)) || null;
        });
    }

    function loadCredits(page) {
        root.creditsPage = Math.max(1, Number(page) || 1);
        if (!root.api || typeof root.api.getWithQuery !== "function" || root.seriesId.length === 0) {
            root.creditsLoading = false;
            root.creditsError = "";
            return;
        }
        root.creditsLoading = true;
        root.creditsError = "";
        const requested = root.creditsPage;
        root.api.getWithQuery("/api/tv/series/" + root.encode(root.seriesId) + "/credits",
                              { page: requested, limit: 50 }, function(response) {
            if (root.creditsPage !== requested) return;
            root.creditsLoading = false;
            if (!response || response.ok !== true) {
                root.creditsError = response && response.error ? String(response.error)
                    : "Unable to load results. Try again.";
                root.credits = [];
                return;
            }
            const body = response.data || {};
            root.credits = Array.isArray(body.data) ? body.data : [];
            root.creditsMeta = body.meta && typeof body.meta === "object" ? body.meta : {};
            root.creditsError = "";
        });
    }

    function selectSeason(key) {
        const next = String(key || "");
        if (next.length === 0 || next === root.selectedSeasonId) return;
        root.selectedSeasonId = next;
        root.episodesPage = 1;
        root.episodes = [];
        root.episodesMeta = {};
        root.navigate(root.buildPath());
        root.loadEpisodes();
    }

    function setEpisodesPage(page) {
        const target = Math.max(1, Math.min(root.episodePages, Number(page) || 1));
        if (target === root.episodeCurrentPage && root.episodes.length > 0) return;
        root.episodesPage = target;
        root.navigate(root.buildPath());
        root.loadEpisodes();
    }

    function episodeTitle(episode) {
        if (!episode) return "Episode";
        if (episode.name) return String(episode.name);
        const number = episode.episodeNumber !== undefined && episode.episodeNumber !== null
            ? episode.episodeNumber : episode.absoluteNumber;
        if (number !== undefined && number !== null) return "Episode " + number;
        if (episode.airDate) return String(episode.airDate);
        return "Episode";
    }

    function episodeMeta(episode) {
        if (!episode) return "";
        const number = episode.episodeNumber !== undefined && episode.episodeNumber !== null
            ? episode.episodeNumber : episode.absoluteNumber;
        if (number !== undefined && number !== null) return "Episode " + number;
        return episode.airDate ? String(episode.airDate) : "";
    }

    function openEpisode(episode) {
        if (!episode || !episode.publicId) return;
        root.navigate("/tv/episodes/" + root.encode(episode.publicId));
    }

    function openPerson(publicId) {
        if (!publicId) return;
        root.navigate("/people/" + root.encode(publicId));
    }

    function backToShows() {
        const library = root.series && root.series.libraryPublicId
            ? "/tv/shows?library=" + root.encode(root.series.libraryPublicId) : "/tv/shows";
        root.navigate(library);
    }

    Component.onCompleted: root.load()

    // Closing the player leaves new positions behind.
    Connections {
        target: root.controller
        ignoreUnknownSignals: true
        function onPlayerOpenChanged() { if (root.controller.playerOpen !== true) root.refreshProgress(); }
    }

    DesktopWatchedMenu {
        id: seasonContextWatchMenu
        objectName: "seasonContextWatchMenu"
        showButton: false
        kind: "season"
        publicId: ""
        api: root.api
        onFinished: function(ok, watched, error) { root.watchedSaved(ok, error); }
    }

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() {
            if (root.selfNavigating) return;
            if (!root.series) return;
            const requested = root.queryParam("season", "");
            if (requested.length > 0 && requested !== root.selectedSeasonId
                    && (requested === "unseasoned" || root.findSeason(requested))) {
                root.selectedSeasonId = requested;
                root.episodesPage = Math.max(1, Number(root.queryParam("page", "1")) || 1);
                root.loadEpisodes();
            }
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !root.loading && !root.episodesLoading && !root.creditsLoading && !root.refreshing

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 18

            DesktopButton {
                objectName: "seriesBackButton"
                text: "Back to TV shows"
                iconName: "chevron-left"
                variant: "link"
                size: "sm"
                onClicked: root.backToShows()
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.empty
                emptyTitle: "Series unavailable"
                emptyDescription: root.emptyText
                loadingText: "Loading title…"
                onRetryRequested: root.load()
            }

            Column {
                width: parent.width
                spacing: 18
                visible: root.series !== null && !root.loading && root.errorMessage.length === 0

                Item {
                    id: seriesHeaderArea
                    objectName: "seriesHeaderArea"
                    width: parent.width
                    height: seriesHeaderRow.height

                    RowLayout {
                        id: seriesHeaderRow
                        width: parent.width
                        spacing: 20

                    Rectangle {
                        Layout.preferredWidth: Math.min(184, Math.max(96, parent.width * 0.25))
                        Layout.preferredHeight: Math.round(Layout.preferredWidth * 1.5)
                        Layout.alignment: Qt.AlignTop
                        radius: DesktopTheme.radius.lg
                        color: DesktopTheme.color.muted
                        clip: true

                        DesktopArtwork {
                            anchors.fill: parent
                            source: root.series && root.series.posterUrl
                                ? String(root.series.posterUrl) : ""
                            iconName: "tv"
                            iconSize: 36
                        }
                    }

                    Column {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignTop
                        spacing: 10

                        DesktopText {
                            width: parent.width
                            text: root.displayTitle
                            typeRole: DesktopTheme.text.hero
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopText {
                            width: parent.width
                            visible: text.length > 0
                            text: root.series && root.series.overview
                                ? String(root.series.overview) : ""
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.cardForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopMetadataAttribution {
                            objectName: "seriesAttribution"
                            width: parent.width
                            provider: root.series ? String(root.series.metadataSource || "") : ""
                        }

                        RowLayout {
                            width: parent.width
                            spacing: 8

                            DesktopWatchedMenu {
                                id: seriesWatchMenuItem
                                Layout.alignment: Qt.AlignVCenter
                                kind: "series"
                                publicId: root.seriesId
                                api: root.api
                                onFinished: function(ok, watched, error) { root.watchedSaved(ok, error); }
                            }

                            DesktopText {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                Layout.alignment: Qt.AlignVCenter
                                text: "Series watched options"
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }
                        }
                    }
                    }

                    MouseArea {
                        id: seriesHeaderContextArea
                        anchors.fill: parent
                        acceptedButtons: Qt.RightButton
                        z: 100
                        onPressed: function(mouse) {
                            if (mouse.button !== Qt.RightButton) return;
                            seriesWatchMenuItem.openAt(seriesHeaderArea, mouse.x, mouse.y);
                            mouse.accepted = true;
                        }
                    }
                }

                Rectangle {
                    id: nextEpisodeCardItem
                    objectName: "seriesNextEpisode"
                    visible: root.nextEpisode !== null
                    width: parent.width
                    height: nextEpisodeRow.implicitHeight + 28
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.card
                    border.color: DesktopTheme.color.border
                    border.width: 1

                    MouseArea {
                        anchors.fill: parent
                        acceptedButtons: Qt.RightButton
                        onPressed: function(mouse) {
                            nextEpisodeMenu.openAt(nextEpisodeCardItem, mouse.x, mouse.y);
                        }
                    }

                    DesktopVideoMenu {
                        id: nextEpisodeMenu
                        objectName: "seriesNextEpisodeMenu"
                        api: root.api
                        controller: root.controller
                        router: root.router
                        auth: root.auth
                        kind: "episode"
                        item: root.nextEpisode
                        onChanged: root.refreshProgress()
                    }

                    RowLayout {
                        id: nextEpisodeRow
                        x: 14
                        y: 14
                        width: parent.width - 28
                        spacing: 12

                        Column {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 0
                            spacing: 2

                            DesktopText {
                                text: "Next up"
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }

                            DesktopText {
                                width: parent.width
                                text: root.nextEpisode && root.nextEpisode.seriesTitle
                                    ? String(root.nextEpisode.seriesTitle) : ""
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                                visible: text.length > 0
                            }

                            DesktopText {
                                width: parent.width
                                text: root.nextEpisodeTitle
                                typeRole: DesktopTheme.text.bodySm
                                fontWeight: 500
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }
                        }

                        DesktopButton {
                            id: nextEpisodePlayButtonItem
                            objectName: "seriesNextEpisodePlay"
                            Layout.alignment: Qt.AlignVCenter
                            text: "Play next"
                            iconName: "play"
                            variant: "primary"
                            size: "sm"
                            onClicked: nextEpisodeMenu.play()
                        }

                        DesktopButton {
                            Layout.alignment: Qt.AlignVCenter
                            text: "Details"
                            variant: "ghost"
                            size: "sm"
                            onClicked: nextEpisodeMenu.openDetails()
                        }
                    }
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: root.hasSeasons

                    DesktopTabs {
                        id: seasonTabsItem
                        objectName: "seriesSeasonTabs"
                        width: parent.width
                        model: root.seasonTabs
                        currentKey: root.selectedSeasonId
                        contextMenuEnabled: true
                        onTabSelected: function(key) { root.selectSeason(key); }
                        onTabContextRequested: function(index, key, source, x, y) {
                            if (String(key).length === 0 || String(key) === "unseasoned") return;
                            seasonContextWatchMenu.publicId = String(key);
                            seasonContextWatchMenu.openAt(source, x, y);
                        }
                    }

                    Row {
                        width: parent.width
                        spacing: 10

                        DesktopText {
                            anchors.verticalCenter: parent.verticalCenter
                            text: root.episodeCountText
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopWatchedMenu {
                            id: seasonWatchMenuItem
                            kind: "season"
                            publicId: root.selectedSeasonId === "unseasoned" ? "" : root.selectedSeasonId
                            api: root.api
                            onFinished: function(ok, watched, error) { root.watchedSaved(ok, error); }
                        }

                        DesktopText {
                            anchors.verticalCenter: parent.verticalCenter
                            visible: root.selectedSeasonId === "unseasoned"
                            text: "Unseasoned episodes"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }
                    }

                    MediaStateView {
                        id: episodeStateViewItem
                        width: parent.width
                        loading: root.episodesLoading
                        errorMessage: root.episodesError
                        empty: root.episodesEmpty && root.selectedOwnedCount > 0
                        emptyTitle: "No available episodes."
                        loadingText: "Loading episodes…"
                        onRetryRequested: root.loadEpisodes()
                    }

                    Rectangle {
                        width: parent.width
                        height: 140
                        visible: root.selectedOwnedCount === 0
                        color: DesktopTheme.color.card
                        radius: DesktopTheme.radius.lg
                        border.color: DesktopTheme.color.border
                        border.width: 1

                        DesktopText {
                            anchors.centerIn: parent
                            text: "No available episodes."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                        }
                    }

                    Column {
                        width: parent.width
                        spacing: 2
                        visible: !root.episodesLoading && root.episodesError.length === 0
                            && root.selectedOwnedCount > 0

                        Repeater {
                            id: episodeRepeaterItem
                            model: root.episodes
                            delegate: FocusScope {
                                id: episodeRow
                                readonly property var episode: modelData
                                readonly property alias menu: episodeMenu
                                /** Names the row to `DesktopPageScrollArea`. */
                                property string positionKey: episodeMenu.titleId
                                width: parent.width
                                height: episodeLayout.implicitHeight + 20

                                Rectangle {
                                    anchors.fill: parent
                                    radius: DesktopTheme.radius.md
                                    color: DesktopTheme.color.card
                                    border.color: DesktopTheme.color.border
                                    border.width: 1
                                }

                                RowLayout {
                                    id: episodeLayout
                                    x: 10
                                    y: 10
                                    width: parent.width - 20
                                    spacing: 12

                                    Rectangle {
                                        Layout.preferredWidth: Math.min(112, Math.max(72, episodeLayout.width * 0.18))
                                        Layout.preferredHeight: Math.round(Layout.preferredWidth * 74 / 112)
                                        Layout.alignment: Qt.AlignTop
                                        radius: DesktopTheme.radius.sm
                                        color: DesktopTheme.color.muted
                                        clip: true
                                        visible: width > 0

                                        DesktopArtwork {
                                            anchors.fill: parent
                                            source: episodeRow.episode && episodeRow.episode.stillUrl
                                                ? String(episodeRow.episode.stillUrl) : ""
                                            iconName: "tv"
                                            iconSize: 20
                                        }
                                    }

                                    Column {
                                        Layout.fillWidth: true
                                        Layout.minimumWidth: 0
                                        Layout.alignment: Qt.AlignVCenter
                                        spacing: 3

                                        DesktopButton {
                                            id: titleButton
                                            focus: true
                                            width: parent.width
                                            text: root.episodeTitle(episodeRow.episode)
                                            variant: "link"
                                            size: "sm"
                                            alignment: Text.AlignLeft
                                            onClicked: root.openEpisode(episodeRow.episode)
                                        }

                                        DesktopText {
                                            width: parent.width
                                            text: root.episodeMeta(episodeRow.episode)
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }

                                        Row {
                                            spacing: 8

                                            DesktopBadge {
                                                visible: episodeMenu.isWatched
                                                text: "Watched"
                                                variant: "success"
                                            }

                                            DesktopText {
                                                visible: !episodeMenu.isWatched
                                                    && Number(episodeRow.episode && episodeRow.episode.progress) > 0
                                                text: "In progress"
                                                typeRole: DesktopTheme.text.caption
                                                color: DesktopTheme.color.mutedForeground
                                            }
                                        }

                                        Flow {
                                            width: parent.width
                                            spacing: 8

                                            DesktopButton {
                                                objectName: "seriesEpisodePlay-" + index
                                                text: episodeMenu.resumable ? "Resume" : "Play"
                                                iconName: "play"
                                                variant: "secondary"
                                                size: "sm"
                                                enabled: episodeMenu.playable
                                                onClicked: episodeMenu.play()
                                            }

                                            DesktopButton {
                                                objectName: "seriesEpisodeDetails-" + index
                                                text: "Details"
                                                variant: "ghost"
                                                size: "sm"
                                                onClicked: root.openEpisode(episodeRow.episode)
                                            }

                                            DesktopIconButton {
                                                id: episodeMenuButton
                                                objectName: "seriesEpisodeMenu-" + index
                                                iconName: "more"
                                                tooltip: "Options for " + root.episodeTitle(episodeRow.episode)
                                                size: "iconSm"
                                                variant: "ghost"
                                                enabled: !episodeMenu.busy
                                                onClicked: episodeMenu.openAt(episodeMenuButton, 0,
                                                                              episodeMenuButton.height + 4)
                                            }
                                        }
                                    }
                                }

                                MouseArea {
                                    anchors.fill: parent
                                    acceptedButtons: Qt.RightButton
                                    z: 100
                                    onPressed: function(mouse) {
                                        titleButton.forceActiveFocus();
                                        episodeMenu.openAt(episodeRow, mouse.x, mouse.y);
                                    }
                                }

                                DesktopVideoMenu {
                                    id: episodeMenu
                                    api: root.api
                                    controller: root.controller
                                    router: root.router
                                    auth: root.auth
                                    kind: "episode"
                                    item: Object.assign({}, episodeRow.episode,
                                                        { title: root.episodeTitle(episodeRow.episode) })
                                    onChanged: root.refreshProgress()
                                }
                            }
                        }
                    }

                    Row {
                        width: parent.width
                        spacing: 10
                        visible: root.episodePages > 1 && !root.episodesLoading

                        DesktopButton {
                            id: episodePreviousButtonItem
                            text: "Previous"
                            variant: "ghost"
                            size: "sm"
                            enabled: root.episodeCurrentPage > 1
                            onClicked: root.setEpisodesPage(root.episodeCurrentPage - 1)
                        }

                        DesktopText {
                            anchors.verticalCenter: parent.verticalCenter
                            text: root.episodeCurrentPage + " / " + root.episodePages
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopButton {
                            id: episodeNextButtonItem
                            text: "Next"
                            variant: "ghost"
                            size: "sm"
                            enabled: root.episodeCurrentPage < root.episodePages
                            onClicked: root.setEpisodesPage(root.episodeCurrentPage + 1)
                        }
                    }
                }

                DesktopExtrasRow {
                    id: extrasRowItem
                    width: parent.width
                    api: root.api
                    extras: root.extras
                    ownerTitle: root.displayTitle
                    onPlayRequested: function(extra) { root.controller.playViewingItem(extra); }
                }

                DesktopCreditsList {
                    id: creditsListControl
                    width: parent.width
                    credits: root.credits
                    loading: root.creditsLoading
                    errorMessage: root.creditsError
                    meta: root.creditsMeta
                    title: "Credits"
                    onRetryRequested: root.loadCredits(root.creditsPage)
                    onPageRequested: function(page) { root.loadCredits(page); }
                    onPersonRequested: function(publicId) { root.openPerson(publicId); }
                }
            }

            Item { width: 1; height: 24 }
        }
    }
}
