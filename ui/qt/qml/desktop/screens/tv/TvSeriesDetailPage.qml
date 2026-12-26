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
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "tv.series"
    property bool selfNavigating: false
    property string title: root.displayTitle

    readonly property alias series: seriesRead.value
    readonly property alias loading: seriesRead.loading
    readonly property alias notFound: seriesRead.notFound
    readonly property string errorMessage: root.notFound ? "" : seriesRead.errorMessage
    property string selectedSeasonId: ""
    readonly property alias episodes: episodesRead.rows
    /** Also while the series does not say yet which season to show. */
    readonly property bool episodesLoading: episodesRead.loading || (root.hasSeasons && root.selectedSeasonId.length === 0)
    readonly property alias episodesError: episodesRead.errorMessage
    property alias episodesPage: episodesRead.page
    readonly property alias credits: creditsRead.rows
    /** The episode Up Next lists for this series. */
    readonly property var nextEpisode: root.series ? root.series.nextEpisode || null : null

    readonly property string seriesId: root.param("publicId")
    readonly property string displayTitle: root.notFound ? "Series unavailable"
        : (root.series && root.series.name ? String(root.series.name) : "TV Series")
    // As text, the tabs change only when a label does, which keeps the keyboard focus in them.
    readonly property string seasonTabsJson: JSON.stringify(root.series
        ? root.series.tabs.map(tab => ({ key: tab.key, label: tab.label })) : [])
    readonly property var seasonTabs: JSON.parse(root.seasonTabsJson)
    readonly property int selectedOwnedCount: root.ownedCount(root.selectedSeasonId)
    /** The season whose episodes are listed; empty when the library has none of them. */
    readonly property string listedSeasonId: root.selectedOwnedCount > 0 ? root.selectedSeasonId : ""
    readonly property bool ownsEpisodes: root.seasonTabs.some(tab => root.ownedCount(tab.key) > 0)
    readonly property string episodeCountText: root.tabOf(root.selectedSeasonId)?.countText ?? ""
    readonly property var extras: root.series && root.series.extras ? root.series.extras : []
    readonly property bool hasSeasons: root.seasonTabs.length > 0
    readonly property bool empty: !root.loading && root.errorMessage.length === 0
        && (root.notFound || root.series === null)
    readonly property string emptyText: root.notFound ? "This series is unavailable."
        : "Could not load this series."
    readonly property bool episodesEmpty: !root.episodesLoading && root.episodesError.length === 0
        && root.episodes.length === 0
    readonly property alias episodePages: episodesRead.pages
    readonly property alias episodeCurrentPage: episodesRead.page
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

    function tabOf(key) {
        return root.series ? root.series.tabs.find(tab => tab.key === key) || null : null;
    }

    function ownedCount(key) { return root.tabOf(key)?.ownedCount ?? 0; }

    /** The season the route names, else the one the series opens at; empty until that is known. */
    function openingSeason() {
        const requested = root.queryParam("season", "");
        return root.tabOf(requested) ? requested : String(root.series.opensAt ?? "");
    }

    function pathOf(seasonId, page) {
        return "/tv/series/" + root.encode(root.seriesId) + "?season=" + root.encode(seasonId)
            + (page > 1 ? "&page=" + page : "");
    }

    function reload() {
        seriesRead.retry();
        episodesRead.retry();
        creditsRead.retry();
    }

    onSelectedSeasonIdChanged: seasonTabsItem.currentKey = root.selectedSeasonId

    /** Reads what marking an episode, season or series changes. */
    function refreshProgress() {
        episodesRead.refresh();
        seriesRead.refresh();
    }

    function selectSeason(key) {
        const next = String(key || "");
        if (next.length === 0 || next === root.selectedSeasonId) return;
        root.navigate(root.pathOf(next, 1));
        root.episodesPage = 1;
        root.selectedSeasonId = next;
    }

    function setEpisodesPage(page) {
        const target = Math.max(1, Math.min(root.episodePages, Number(page) || 1));
        if (target === root.episodeCurrentPage && root.episodes.length > 0) return;
        root.navigate(root.pathOf(root.selectedSeasonId, target));
        root.episodesPage = target;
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

    Component.onCompleted: root.episodesPage = Math.max(1, Number(root.queryParam("page", "1")) || 1)

    ClientRead {
        id: seriesRead
        client: root.client
        name: "series.series"
        parameters: ({ seriesId: root.seriesId })
        onChanged: {
            // The series names the season to show first, and can lose the one on show.
            if (!root.series || root.tabOf(root.selectedSeasonId)) return;
            if (root.selectedSeasonId.length > 0) root.episodesPage = 1;
            root.selectedSeasonId = root.openingSeason();
        }
    }

    ClientRead {
        id: episodesRead
        client: root.client
        name: "series.episodes"
        parameters: ({ seriesId: root.seriesId, season: root.listedSeasonId })
        active: root.listedSeasonId.length > 0
    }

    ClientRead {
        id: creditsRead
        client: root.client
        name: "series.credits"
        parameters: ({ seriesId: root.seriesId })
    }

    Connections {
        target: root.controller
        ignoreUnknownSignals: true
        function onPlayerOpenChanged() {
            if (root.controller.playerOpen === true) return;
            seriesRead.playerClosed();
            episodesRead.playerClosed();
        }
    }

    DesktopWatchedMenu {
        id: seasonContextWatchMenu
        objectName: "seasonContextWatchMenu"
        showButton: false
        kind: "season"
        publicId: ""
        client: root.client
        onChanged: root.refreshProgress()
    }

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() {
            if (root.selfNavigating || !root.series) return;
            if (root.router.path !== "/tv/series/" + root.encode(root.seriesId)) return;
            const season = root.openingSeason();
            const page = Math.max(1, Number(root.queryParam("page", "1")) || 1);
            root.episodesPage = page;
            root.selectedSeasonId = season;
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !root.loading && !root.episodesLoading && !creditsRead.loading

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: 16

            DesktopTextLink {
                objectName: "seriesBackButton"
                text: "Back to TV shows"
                iconName: "chevron-left"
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
                onRetryRequested: root.reload()
            }

            Column {
                width: parent.width
                spacing: DesktopTheme.layout.sectionGap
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
                            heading: true
                            text: root.displayTitle
                            typeRole: DesktopTheme.text.title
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
                                publicId: root.ownsEpisodes ? root.seriesId : ""
                                title: root.displayTitle
                                client: root.client
                                onChanged: root.refreshProgress()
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

                    Keys.onPressed: event => {
                        if (!DesktopKeys.opensMenu(event)) return;
                        seriesWatchMenuItem.openAt(seriesHeaderArea, seriesHeaderArea.width / 2, seriesHeaderArea.height / 2);
                        event.accepted = true;
                    }

                    MouseArea {
                        id: seriesHeaderContextArea
                        anchors.fill: parent
                        acceptedButtons: Qt.RightButton
                        // Below the buttons, which leave this one to it and show a hand.
                        z: -1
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

                    Keys.onPressed: event => {
                        if (!DesktopKeys.opensMenu(event)) return;
                        nextEpisodeMenu.openAt(nextEpisodeCardItem, nextEpisodeCardItem.width / 2, nextEpisodeCardItem.height / 2);
                        event.accepted = true;
                    }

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
                        client: root.client
                        controller: root.controller
                        router: root.router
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
                            if (String(key) === "unseasoned" || root.ownedCount(key) === 0) return;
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
                            publicId: root.listedSeasonId === "unseasoned" ? "" : root.listedSeasonId
                            client: root.client
                            onChanged: root.refreshProgress()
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
                        onRetryRequested: episodesRead.retry()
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

                        ArrowGroup {}

                        Repeater {
                            id: episodeRepeaterItem
                            model: DesktopRowModel { items: root.episodes }
                            delegate: FocusScope {
                                id: episodeRow
                                readonly property var episode: JSON.parse(model.json)
                                readonly property real progress: Math.max(0, Math.min(1, Number(episode.progress) || 0))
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
                                        objectName: "seriesEpisodeStill-" + index
                                        Layout.preferredWidth: Math.min(112, Math.max(72, episodeLayout.width * 0.18))
                                        Layout.preferredHeight: Math.round(Layout.preferredWidth * 74 / 112)
                                        Layout.alignment: Qt.AlignTop
                                        radius: DesktopTheme.radius.sm
                                        color: DesktopTheme.color.muted
                                        clip: true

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

                                        DesktopTextLink {
                                            id: titleButton
                                            objectName: "seriesEpisodeTitle-" + index
                                            focus: true
                                            width: Math.min(implicitWidth, parent.width)
                                            text: episodeRow.episode.displayName
                                            onClicked: root.openEpisode(episodeRow.episode)
                                        }

                                        DesktopText {
                                            width: parent.width
                                            text: episodeRow.episode.numberText
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }

                                        DesktopBadge {
                                            visible: episodeMenu.isWatched
                                            text: "Watched"
                                            variant: "success"
                                        }

                                        Rectangle {
                                            objectName: "seriesEpisodeProgress-" + index
                                            width: Math.min(300, parent.width)
                                            height: 6
                                            radius: 3
                                            visible: !episodeMenu.isWatched && episodeRow.progress > 0
                                            color: DesktopTheme.color.muted

                                            Rectangle {
                                                width: parent.width * episodeRow.progress
                                                height: parent.height
                                                radius: 3
                                                color: DesktopTheme.color.primary
                                            }
                                        }

                                        Flow {
                                            width: parent.width
                                            spacing: 8

                                            DesktopButton {
                                                objectName: "seriesEpisodePlay-" + index
                                                text: episodeMenu.resumable ? "Resume" : "Play"
                                                Accessible.name: text + ": " + episodeRow.episode.displayName
                                                iconName: "play"
                                                variant: "secondary"
                                                size: "sm"
                                                enabled: episodeMenu.playable
                                                onClicked: episodeMenu.play()
                                            }

                                            DesktopButton {
                                                objectName: "seriesEpisodeDetails-" + index
                                                text: "Details"
                                                Accessible.name: text + ": " + episodeRow.episode.displayName
                                                variant: "ghost"
                                                size: "sm"
                                                onClicked: root.openEpisode(episodeRow.episode)
                                            }

                                            DesktopIconButton {
                                                id: episodeMenuButton
                                                objectName: "seriesEpisodeMenu-" + index
                                                iconName: "more"
                                                tooltip: "Options for " + episodeRow.episode.displayName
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
                                    z: -1
                                    onPressed: function(mouse) {
                                        titleButton.forceActiveFocus();
                                        episodeMenu.openAt(episodeRow, mouse.x, mouse.y);
                                    }
                                }

                                DesktopVideoMenu {
                                    id: episodeMenu
                                    client: root.client
                                    controller: root.controller
                                    router: root.router
                                    kind: "episode"
                                    item: episodeRow.episode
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
                    client: root.client
                    extras: root.extras
                    ownerTitle: root.displayTitle
                    onPlayRequested: function(extra) { root.controller.playViewingItem(extra); }
                }

                DesktopCreditsList {
                    id: creditsListControl
                    width: parent.width
                    read: creditsRead
                    onPersonRequested: function(publicId) { root.openPerson(publicId); }
                }
            }

            Item { width: 1; height: 24 }
        }
    }
}
