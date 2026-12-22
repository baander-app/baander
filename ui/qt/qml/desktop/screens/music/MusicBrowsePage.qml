import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

FocusScope {
    id: page
    objectName: "musicBrowsePage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.browse"
    property string title: "Browse Music"
    property string subtitle: "Browse the music catalog by category."

    property string viewMode: "grid"
    property string state: "loading"
    property string errorMessage: ""
    property string actionError: ""
    property string loadMoreError: ""
    property bool loadingMore: false
    property int generation: 0

    property var albums: []
    property int albumPage: 1
    property int albumLastPage: 1

    property var songs: []
    property string songCursor: ""
    property bool songHasNext: false
    property string songSort: "title"
    property string songOrder: "asc"

    property var timelineAlbums: []

    property var activityEntries: []
    property int activityOffset: 0
    property int activityTotal: 0
    property int activityLimit: 50

    property var recommendations: []
    property int recGeneration: 0

    readonly property var modes: [
        { key: "grid", label: "Grid", icon: "grid" },
        { key: "list", label: "List", icon: "list" },
        { key: "columns", label: "Columns", icon: "columns" },
        { key: "timeline", label: "Timeline", icon: "clock" },
        { key: "activity", label: "Activity", icon: "activity" },
        { key: "discover", label: "Discover", icon: "sparkles" }
    ]
    readonly property var sortOptions: [
        { label: "Title", value: "title" },
        { label: "Artist", value: "artist" },
        { label: "Album", value: "album" },
        { label: "Year", value: "year" },
        { label: "Date added", value: "added" }
    ]
    readonly property var orderOptions: [
        { label: "Ascending", value: "asc" },
        { label: "Descending", value: "desc" }
    ]
    readonly property var allColumns: [
        { id: "#", label: "#", width: 40 },
        { id: "title", label: "Title", width: 300, sortField: "title" },
        { id: "artist", label: "Artist", width: 150, sortField: "artist" },
        { id: "album", label: "Album", width: 150, sortField: "album" },
        { id: "year", label: "Year", width: 60, sortField: "year" },
        { id: "genre", label: "Genre", width: 120 },
        { id: "duration", label: "Time", width: 64 },
        { id: "bitrate", label: "Bitrate", width: 90 },
        { id: "format", label: "Format", width: 80 },
        { id: "createdAt", label: "Date Added", width: 120, sortField: "added" }
    ]
    property var columnOrder: ["#", "title", "artist", "album", "year", "genre", "duration", "bitrate", "format", "createdAt"]
    property var visibleColumns: ["#", "title", "artist", "album", "year", "duration"]
    property var columnWidths: ({
        "#": 40, title: 300, artist: 150, album: 150, year: 60,
        genre: 120, duration: 64, bitrate: 90, format: 80, createdAt: 120
    })

    readonly property var timelineGroups: page.groupTimeline(page.timelineAlbums)
    readonly property var activityGroups: page.groupActivity(page.activityEntries)
    readonly property var discoverClusters: page.groupRecommendations(page.recommendations)

    readonly property alias apiHelper: helper
    readonly property alias player: player
    readonly property alias addDialog: addDialog
    readonly property alias toolbar: toolbar
    readonly property alias stateView: stateView
    readonly property alias gridFlow: gridFlow
    readonly property alias listSongsView: listSongsView
    readonly property alias timelineColumn: timelineColumn
    readonly property alias activityColumn: activityColumn
    readonly property alias discoverColumn: discoverColumn
    readonly property alias columnsLoader: columnsLoader
    readonly property alias gridLoadMore: gridLoadMore
    readonly property alias listLoadMore: listLoadMore
    readonly property alias activityLoadMore: activityLoadMore
    readonly property alias refreshButton: refreshButton
    readonly property alias listHeader: listHeaderItem
    readonly property alias sortCombo: sortCombo
    readonly property alias orderCombo: orderCombo

    function param(name) {
        if (!page.params || page.params[name] === undefined) return "";
        return String(page.params[name]);
    }

    function focusInitial() {
        if (page.state === "ready" || page.viewMode === "columns") page.forceActiveFocus();
        else stateView.focusInitial();
    }

    function navigate(path) {
        if (page.router && typeof page.router.navigate === "function") page.router.navigate(path);
    }

    function normalizeView(value) {
        const modes = ["grid", "list", "columns", "timeline", "activity", "discover"];
        return modes.indexOf(value) >= 0 ? value : "grid";
    }

    function setViewMode(mode) {
        const normalized = page.normalizeView(mode);
        if (page.viewMode === normalized) return;
        page.viewMode = normalized;
        page.loadCurrentView();
    }

    function albumArtwork(album) {
        const cover = album && album.coverImage;
        return cover && cover.url ? String(cover.url) : "";
    }

    function albumSubtitle(album) {
        const list = album && Array.isArray(album.artists) ? album.artists : [];
        const names = [];
        for (let i = 0; i < list.length; ++i) {
            const entry = list[i];
            if (entry && entry.name) names.push(String(entry.name));
            else if (typeof entry === "string" && entry.length > 0) names.push(entry);
        }
        if (names.length > 0) return names.join(", ");
        return album && album.year ? String(album.year) : "";
    }

    function openAlbum(album) {
        if (!album || !album.publicId) return;
        page.navigate("/music/albums/" + encodeURIComponent(String(album.publicId)));
    }

    function openSongDetails(index) {
        const song = page.songs[index];
        if (!song || !song.publicId) return;
        page.navigate("/music/songs/" + encodeURIComponent(String(song.publicId)));
    }

    function openAddDialog(index) {
        const song = page.songs[index];
        if (!song || !song.publicId) return;
        addDialog.openFor(String(song.publicId), String(song.title || ""));
    }

    function playSong(index) {
        page.actionError = "";
        if (!page.songs[index]) return;
        if (page.songs[index].available === false) {
            page.actionError = "This song is unavailable.";
            return;
        }
        if (!player.playSongFromList("songs", "Songs", page.songs, index, {})) {
            page.actionError = player.lastError;
        }
    }

    function loadCurrentView() {
        page.actionError = "";
        page.loadMoreError = "";
        if (page.viewMode === "grid") page.loadGrid();
        else if (page.viewMode === "list") page.loadList(true);
        else if (page.viewMode === "timeline") page.loadTimeline();
        else if (page.viewMode === "activity") page.loadActivity(true);
        else if (page.viewMode === "discover") page.loadDiscover();
        else page.state = "ready";
    }

    function loadGrid() {
        const generation = ++page.generation;
        page.state = "loading";
        page.loadingMore = false;
        page.errorMessage = "";
        page.albums = [];
        page.albumPage = 1;
        page.albumLastPage = 1;
        helper.get("/api/albums/", { page: 1, limit: 24, sort: "title", order: "asc" }, function(response) {
            if (generation !== page.generation || page.viewMode !== "grid") return;
            if (!helper.ok(response)) {
                page.state = "error";
                page.errorMessage = helper.errorMessage(response, "Failed to load albums.");
                return;
            }
            const raw = helper.arrayOf(helper.payload(response));
            page.albums = raw;
            const meta = helper.meta(response);
            page.albumPage = meta.current_page !== undefined ? Number(meta.current_page) : 1;
            page.albumLastPage = meta.last_page !== undefined ? Math.max(1, Number(meta.last_page)) : 1;
            page.state = raw.length === 0 ? "empty" : "ready";
        });
    }

    function loadMoreGrid() {
        if (page.loadingMore || page.albumPage >= page.albumLastPage) return;
        const generation = page.generation;
        page.loadingMore = true;
        page.loadMoreError = "";
        helper.get("/api/albums/", { page: page.albumPage + 1, limit: 24, sort: "title", order: "asc" }, function(response) {
            if (generation !== page.generation || page.viewMode !== "grid") return;
            page.loadingMore = false;
            if (!helper.ok(response)) {
                page.loadMoreError = helper.errorMessage(response, "Could not load more albums.");
                return;
            }
            const raw = helper.arrayOf(helper.payload(response));
            const merged = page.albums.slice();
            for (let i = 0; i < raw.length; ++i) merged.push(raw[i]);
            page.albums = merged;
            const meta = helper.meta(response);
            page.albumPage = meta.current_page !== undefined ? Number(meta.current_page) : page.albumPage + 1;
            page.albumLastPage = meta.last_page !== undefined ? Math.max(1, Number(meta.last_page)) : page.albumLastPage;
        });
    }

    function toggleColumn(columnId) {
        const next = page.visibleColumns.slice();
        const index = next.indexOf(columnId);
        if (index >= 0) next.splice(index, 1);
        else next.push(columnId);
        page.visibleColumns = next;
    }

    function sortByField(field) {
        if (String(field || "").length === 0) return;
        if (page.songSort !== field) {
            page.songSort = field;
            page.songOrder = "asc";
        } else if (page.songOrder === "asc") {
            page.songOrder = "desc";
        } else {
            page.songSort = "title";
            page.songOrder = "asc";
        }
        page.loadList(true);
    }

    function loadList(reset) {
        if (!reset && (page.loadingMore || !page.songHasNext)) return;
        const generation = reset ? ++page.generation : page.generation;
        if (reset) {
            page.state = "loading";
            page.loadingMore = false;
            page.errorMessage = "";
            page.songs = [];
            page.songCursor = "";
            page.songHasNext = false;
        } else {
            page.loadingMore = true;
        }
        page.loadMoreError = "";
        const query = { limit: 100, sort: page.songSort, order: page.songOrder };
        if (!reset && page.songCursor.length > 0) query.cursor = page.songCursor;
        helper.get("/api/songs/", query, function(response) {
            if (generation !== page.generation || page.viewMode !== "list") return;
            page.loadingMore = false;
            if (!helper.ok(response)) {
                if (reset) {
                    page.state = "error";
                    page.errorMessage = helper.errorMessage(response, "Failed to load songs.");
                } else {
                    page.loadMoreError = helper.errorMessage(response, "Could not load more songs.");
                }
                return;
            }
            const raw = helper.arrayOf(helper.payload(response));
            const merged = reset ? raw : page.songs.concat(raw);
            page.songs = merged;
            const meta = helper.meta(response);
            page.songCursor = meta.next_cursor ? String(meta.next_cursor) : "";
            page.songHasNext = meta.has_next_page === true && page.songCursor.length > 0;
            if (reset) page.state = merged.length === 0 ? "empty" : "ready";
        });
    }

    function loadTimeline() {
        const generation = ++page.generation;
        page.state = "loading";
        page.loadingMore = false;
        page.errorMessage = "";
        page.timelineAlbums = [];
        function fetchPage(pageNumber, rows, pagesRead) {
            helper.get("/api/albums/", { sort: "year", order: "asc", limit: 100, page: pageNumber }, function(response) {
                if (generation !== page.generation || page.viewMode !== "timeline") return;
                if (!helper.ok(response)) {
                    page.state = "error";
                    page.errorMessage = helper.errorMessage(response, "Failed to load albums.");
                    return;
                }
                const raw = helper.arrayOf(helper.payload(response));
                for (let i = 0; i < raw.length; ++i) rows.push(raw[i]);
                const meta = helper.meta(response);
                const last = meta.last_page !== undefined ? Math.max(1, Number(meta.last_page)) : pageNumber;
                if (pageNumber < last && pagesRead < 50) {
                    fetchPage(pageNumber + 1, rows, pagesRead + 1);
                    return;
                }
                page.timelineAlbums = rows;
                const decades = page.groupTimeline(rows);
                page.state = decades.length === 0 ? "empty" : "ready";
            });
        }
        fetchPage(1, [], 0);
    }

    function groupTimeline(albums) {
        const list = Array.isArray(albums) ? albums : [];
        const decadeMap = {};
        const decadeOrder = [];
        const unknown = [];
        for (let i = 0; i < list.length; ++i) {
            const album = list[i] || {};
            const year = typeof album.year === "number" ? album.year : Number(album.year);
            if (!isFinite(year) || year <= 0 || album.year === null || album.year === undefined) {
                unknown.push(album);
                continue;
            }
            const decade = Math.floor(year / 10) * 10;
            const decadeKey = String(decade);
            if (!decadeMap[decadeKey]) {
                decadeMap[decadeKey] = { label: decadeKey + "s", decade: decade, years: {} };
                decadeOrder.push(decadeKey);
            }
            if (!decadeMap[decadeKey].years[String(year)]) decadeMap[decadeKey].years[String(year)] = [];
            decadeMap[decadeKey].years[String(year)].push(album);
        }
        decadeOrder.sort(function(a, b) { return Number(b) - Number(a); });
        const result = [];
        for (let d = 0; d < decadeOrder.length; ++d) {
            const decade = decadeMap[decadeOrder[d]];
            const yearKeys = Object.keys(decade.years).sort(function(a, b) { return Number(b) - Number(a); });
            const years = [];
            for (let y = 0; y < yearKeys.length; ++y) {
                years.push({ label: yearKeys[y], albums: decade.years[yearKeys[y]] });
            }
            result.push({ label: decade.label, years: years });
        }
        if (unknown.length > 0) {
            result.push({ label: "Unknown", years: [{ label: "Unknown", albums: unknown }] });
        }
        return result;
    }

    function loadActivity(reset) {
        if (!reset && (page.loadingMore || page.activityOffset >= page.activityTotal)) return;
        const generation = reset ? ++page.generation : page.generation;
        if (reset) {
            page.state = "loading";
            page.loadingMore = false;
            page.errorMessage = "";
            page.activityEntries = [];
            page.activityOffset = 0;
            page.activityTotal = 0;
        } else {
            page.loadingMore = true;
        }
        page.loadMoreError = "";
        const offset = reset ? 0 : page.activityOffset;
        helper.get("/api/activity/history", { limit: page.activityLimit, offset: offset }, function(response) {
            if (generation !== page.generation || page.viewMode !== "activity") return;
            page.loadingMore = false;
            if (!helper.ok(response)) {
                if (reset) {
                    page.state = "error";
                    page.errorMessage = helper.errorMessage(response, "Failed to load activity history.");
                } else {
                    page.loadMoreError = helper.errorMessage(response, "Failed to load more activity.");
                }
                return;
            }
            const raw = helper.arrayOf(helper.payload(response));
            const meta = helper.meta(response);
            const merged = reset ? raw : page.activityEntries.concat(raw);
            page.activityEntries = merged;
            page.activityOffset = meta.offset !== undefined ? Number(meta.offset) + raw.length : merged.length;
            page.activityTotal = meta.total !== undefined ? Number(meta.total) : merged.length;
            if (reset) page.state = merged.length === 0 ? "empty" : "ready";
        });
    }

    function activityPeriod(timestamp) {
        const date = new Date(timestamp);
        if (isNaN(date.getTime())) return "Older";
        const now = new Date();
        const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
        const yesterday = new Date(today.getTime() - 86400000);
        const weekStart = new Date(today.getTime() - today.getDay() * 86400000);
        const monthStart = new Date(now.getFullYear(), now.getMonth(), 1);
        const entryDay = new Date(date.getFullYear(), date.getMonth(), date.getDate());
        if (entryDay.getTime() >= today.getTime()) return "Today";
        if (entryDay.getTime() >= yesterday.getTime()) return "Yesterday";
        if (entryDay.getTime() >= weekStart.getTime()) return "This Week";
        if (entryDay.getTime() >= monthStart.getTime()) return "This Month";
        return "Older";
    }

    function groupActivity(entries) {
        const list = Array.isArray(entries) ? entries : [];
        const order = ["Today", "Yesterday", "This Week", "This Month", "Older"];
        const groups = {};
        for (let i = 0; i < list.length; ++i) {
            const entry = list[i] || {};
            const label = page.activityPeriod(entry.lastPlayedAt || entry.createdAt);
            if (!groups[label]) groups[label] = [];
            groups[label].push(entry);
        }
        const result = [];
        for (let i = 0; i < order.length; ++i) {
            if (groups[order[i]] && groups[order[i]].length > 0) {
                result.push({ label: order[i], items: groups[order[i]] });
            }
        }
        return result;
    }

    function playActivityEntry(entry) {
        page.actionError = "";
        if (!entry || !entry.songId) return;
        if (entry.songAvailable === false) {
            page.actionError = "This song is unavailable.";
            return;
        }
        if (!player.playTrack({
            publicId: String(entry.songId),
            title: String(entry.songTitle || "Unknown"),
            artistName: String(entry.artistName || ""),
            albumName: String(entry.albumName || ""),
            albumId: String(entry.albumId || ""),
            available: true
        }, {})) {
            page.actionError = player.lastError;
        }
    }

    function openActivityDetails(entry) {
        if (!entry || !entry.songId) return;
        page.navigate("/music/songs/" + encodeURIComponent(String(entry.songId)));
    }

    function loadDiscover() {
        const generation = ++page.generation;
        page.state = "loading";
        page.loadingMore = false;
        page.errorMessage = "";
        page.recommendations = [];
        helper.get("/api/recommendations/", { limit: 200 }, function(response) {
            if (generation !== page.generation || page.viewMode !== "discover") return;
            if (!helper.ok(response)) {
                page.state = "error";
                page.errorMessage = helper.errorMessage(response, "Failed to load recommendations.");
                return;
            }
            const raw = helper.arrayOf(helper.payload(response));
            page.recommendations = raw;
            page.state = raw.length === 0 ? "empty" : "ready";
        });
    }

    function groupRecommendations(items) {
        const list = Array.isArray(items) ? items : [];
        const groups = {};
        const order = [];
        for (let i = 0; i < list.length; ++i) {
            const rec = list[i] || {};
            if (!rec.source_type || !rec.source_id) continue;
            const key = String(rec.source_type) + ":" + String(rec.source_id);
            if (!groups[key]) {
                groups[key] = {
                    key: key,
                    sourceType: String(rec.source_type),
                    sourceId: String(rec.source_id),
                    sourceName: String(rec.sourceName || rec.source_id),
                    items: []
                };
                order.push(key);
            }
            groups[key].items.push(rec);
            if (rec.sourceName) groups[key].sourceName = String(rec.sourceName);
        }
        const result = [];
        for (let i = 0; i < order.length; ++i) {
            const group = groups[order[i]];
            group.items.sort(function(a, b) {
                return (Number(a.position) || 0) - (Number(b.position) || 0);
            });
            result.push(group);
        }
        return result;
    }

    function openRecommendation(rec) {
        if (!rec) return;
        const targetId = String(rec.target_id || "");
        if (targetId.length === 0) return;
        if (rec.target_type === "album") page.navigate("/music/albums/" + encodeURIComponent(targetId));
        else if (rec.target_type === "artist") page.navigate("/music/artists/" + encodeURIComponent(targetId));
        else if (rec.target_type === "song") page.navigate("/music/songs/" + encodeURIComponent(targetId));
    }

    Component.onCompleted: {
        if (page.router && page.router.query && page.router.query.view) {
            page.viewMode = page.normalizeView(String(page.router.query.view));
        }
        page.loadCurrentView();
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind, item) {
            if (kind === "album") {
                helper.updateSaved(page, "albums", item);
                helper.updateSaved(page, "timelineAlbums", item);
            } else if (kind === "song") {
                // A new model scrolls the list to its start.
                const scrolled = listSongsView.contentY;
                helper.updateSaved(page, "songs", item);
                listSongsView.contentY = scrolled;
            }
        }
    }

    MusicApi { id: helper; api: page.api }
    MusicPlayer { id: player; controller: page.controller; api: page.api }

    MusicAddToPlaylistDialog {
        id: addDialog
        api: page.api
        onAdded: function(playlistPublicId, playlistName) {
            page.actionError = "";
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 12

        MusicPageHeader {
            width: parent.width
            title: page.title
            subtitle: page.subtitle

            DesktopButton {
                id: refreshButton
                objectName: "musicBrowseRefresh"
                visible: page.viewMode === "discover"
                text: "Refresh"
                iconName: "refresh"
                size: "sm"
                variant: "ghost"
                onClicked: page.loadDiscover()
            }
        }

        Row {
            id: toolbar
            objectName: "musicBrowseToolbar"
            width: parent.width
            height: 36
            spacing: 6

            Repeater {
                model: page.modes

                delegate: DesktopButton {
                    readonly property string modeKey: String(modelData.key)
                    objectName: "musicBrowseMode-" + modeKey
                    text: String(modelData.label)
                    iconName: String(modelData.icon)
                    size: "sm"
                    variant: page.viewMode === modeKey ? "secondary" : "ghost"
                    onClicked: page.setViewMode(modeKey)
                }
            }
        }

        Rectangle {
            width: parent.width
            height: 1
            color: DesktopTheme.color.border
        }

        DesktopText {
            visible: page.actionError.length > 0
            width: parent.width
            text: page.actionError
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
        }

        Item {
            width: parent.width
            height: Math.max(120, parent.height - 92)

            MusicStatePanel {
                id: stateView
                anchors.fill: parent
                visible: page.viewMode !== "columns" && page.state !== "ready"
                state: page.state === "empty" ? "empty" : (page.state === "error" ? "error" : "loading")
                errorMessage: page.errorMessage
                loadingText: "Loading music..."
                emptyTitle: page.emptyTitleForMode()
                emptyDescription: "Nothing to show in this view."
                onRetryRequested: page.loadCurrentView()
            }

            Loader {
                id: columnsLoader
                anchors.fill: parent
                active: page.viewMode === "columns"
                sourceComponent: Component {
                    MusicColumnBrowser {
                        api: page.api
                        controller: page.controller
                        router: page.router
                        auth: page.auth
                    }
                }
            }

            DesktopScrollArea {
                anchors.fill: parent
                visible: page.viewMode === "grid" && page.state === "ready"

                Column {
                    width: Math.max(0, parent.width)
                    spacing: 14

                    Flow {
                        id: gridFlow
                        objectName: "musicBrowseGrid"
                        width: parent.width
                        spacing: 16

                        Repeater {
                            model: page.albums

                            delegate: MusicCoverCard {
                                readonly property var album: modelData || ({})
                                width: 168
                                height: implicitHeight
                                contextKind: "album"
                                contextItem: album
                                api: page.api
                                controller: page.controller
                                router: page.router
                                auth: page.auth
                                title: String(album.title || "Untitled")
                                subtitle: page.albumSubtitle(album)
                                artworkSource: page.albumArtwork(album)
                                iconName: "albums"
                                onActivated: page.openAlbum(album)
                            }
                        }
                    }

                    DesktopText {
                        visible: page.loadMoreError.length > 0
                        text: page.loadMoreError
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.destructive
                    }

                    DesktopButton {
                        id: gridLoadMore
                        objectName: "musicBrowseLoadMore"
                        visible: page.albumPage < page.albumLastPage
                        text: page.loadingMore ? "Loading..." : "Load more"
                        size: "sm"
                        variant: "secondary"
                        enabled: !page.loadingMore
                        onClicked: page.loadMoreGrid()
                    }
                }
            }

            Column {
                anchors.fill: parent
                visible: page.viewMode === "list" && page.state === "ready"
                spacing: 10

                Flow {
                    width: parent.width
                    spacing: 8

                    DesktopComboBox {
                        id: sortCombo
                        objectName: "musicBrowseListSort"
                        width: 160
                        options: page.sortOptions
                        value: page.songSort
                        onOptionSelected: function(value) {
                            page.songSort = value;
                            page.loadList(true);
                        }
                    }

                    DesktopComboBox {
                        id: orderCombo
                        objectName: "musicBrowseListOrder"
                        width: 150
                        options: page.orderOptions
                        value: page.songOrder
                        onOptionSelected: function(value) {
                            page.songOrder = value;
                            page.loadList(true);
                        }
                    }

                    Item {
                        width: sortCountText.implicitWidth
                        height: sortCombo.implicitHeight

                        DesktopText {
                            id: sortCountText
                            objectName: "musicBrowseListCount"
                            anchors.verticalCenter: parent.verticalCenter
                            text: page.songs.length + " songs"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }
                    }
                }

                MusicListHeader {
                    id: listHeaderItem
                    objectName: "musicBrowseListHeader"
                    width: parent.width
                    columns: page.allColumns
                    visibleColumns: page.visibleColumns
                    columnOrder: page.columnOrder
                    columnWidths: page.columnWidths
                    sortField: page.songSort
                    sortDirection: page.songOrder
                    onSortRequested: function(field) { page.sortByField(field); }
                    onColumnToggled: function(columnId) { page.toggleColumn(columnId); }
                }

                DesktopText {
                    visible: page.loadMoreError.length > 0
                    text: page.loadMoreError
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.destructive
                }

                ListView {
                    id: listSongsView
                    objectName: "musicBrowseSongList"
                    width: parent.width
                    height: Math.max(120, parent.height - 136)
                    clip: true
                    spacing: 2
                    model: page.songs
                    boundsBehavior: Flickable.StopAtBounds
                    ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                    delegate: MusicListRow {
                        objectName: "musicBrowseSongRow-" + index
                        width: ListView.view.width
                        song: modelData || ({})
                        songIndex: index
                        columns: page.allColumns
                        visibleColumns: page.visibleColumns
                        columnOrder: page.columnOrder
                        columnWidths: page.columnWidths
                        api: page.api
                        controller: page.controller
                        router: page.router
                        auth: page.auth
                        onActivated: page.playSong(songIndex)
                    }
                }

                DesktopButton {
                    id: listLoadMore
                    objectName: "musicBrowseListLoadMore"
                    visible: page.songHasNext
                    text: page.loadingMore ? "Loading..." : "Load more"
                    size: "sm"
                    variant: "secondary"
                    enabled: !page.loadingMore
                    onClicked: page.loadList(false)
                }
            }

            DesktopScrollArea {
                anchors.fill: parent
                visible: page.viewMode === "timeline" && page.state === "ready"

                Column {
                    id: timelineColumn
                    objectName: "musicBrowseTimeline"
                    width: Math.max(0, parent.width)
                    spacing: 20

                    Repeater {
                        model: page.timelineGroups

                        delegate: Column {
                            readonly property var group: modelData || ({ label: "", years: [] })
                            width: timelineColumn.width
                            spacing: 12

                            DesktopText {
                                text: String(group.label || "")
                                typeRole: DesktopTheme.text.subtitle
                                color: DesktopTheme.color.foreground
                            }

                            Repeater {
                                model: group.years || []

                                delegate: Column {
                                    readonly property var yearGroup: modelData || ({ label: "", albums: [] })
                                    width: parent ? parent.width : 0
                                    spacing: 8

                                    DesktopText {
                                        text: String(yearGroup.label || "")
                                        typeRole: DesktopTheme.text.label
                                        color: DesktopTheme.color.mutedForeground
                                    }

                                    Flow {
                                        width: parent.width
                                        spacing: 10

                                        Repeater {
                                            model: yearGroup.albums || []

                                            delegate: MusicCoverCard {
                                                readonly property var album: modelData || ({})
                                                width: 112
                                                height: implicitHeight
                                                contextKind: "album"
                                                contextItem: album
                                                api: page.api
                                                controller: page.controller
                                                router: page.router
                                                auth: page.auth
                                                title: String(album.title || "Untitled")
                                                subtitle: page.albumSubtitle(album)
                                                artworkSource: page.albumArtwork(album)
                                                iconName: "albums"
                                                onActivated: page.openAlbum(album)
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }

            DesktopScrollArea {
                anchors.fill: parent
                visible: page.viewMode === "activity" && page.state === "ready"

                Column {
                    id: activityColumn
                    objectName: "musicBrowseActivity"
                    width: Math.max(0, parent.width)
                    spacing: 16

                    Repeater {
                        model: page.activityGroups

                        delegate: Column {
                            readonly property var group: modelData || ({ label: "", items: [] })
                            width: activityColumn.width
                            spacing: 4

                            DesktopText {
                                text: String(group.label || "")
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            Repeater {
                                model: group.items || []

                                delegate: MusicTrackRow {
                                    readonly property var entry: modelData || ({})
                                    width: parent ? parent.width : 0
                                    songData: ({
                                        publicId: String(entry.songId || ""),
                                        title: String(entry.songTitle || entry.songId || "Unknown"),
                                        artistName: String(entry.artistName || ""),
                                        albumName: String(entry.albumName || ""),
                                        albumId: String(entry.albumId || ""),
                                        available: entry.songAvailable !== false && !!entry.songId
                                    })
                                    api: page.api
                                    controller: page.controller
                                    router: page.router
                                    auth: page.auth
                                    title: String(entry.songTitle || entry.songId || "Unknown")
                                    subtitle: [entry.artistName, entry.albumName].filter(function(v) {
                                        return v !== undefined && v !== null && String(v).length > 0;
                                    }).join(" · ")
                                    durationText: entry.playCount ? String(entry.playCount) + " plays" : ""
                                    available: entry.songAvailable !== false && !!entry.songId
                                    badgeText: !entry.songId ? "Unavailable" : (entry.songAvailable === false ? "Unavailable" : "")
                                    showDetails: !!entry.songId
                                    onActivated: page.playActivityEntry(entry)
                                    onDetailsRequested: page.openActivityDetails(entry)
                                }
                            }
                        }
                    }

                    DesktopText {
                        visible: page.loadMoreError.length > 0
                        text: page.loadMoreError
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.destructive
                    }

                    DesktopButton {
                        id: activityLoadMore
                        objectName: "musicBrowseActivityLoadMore"
                        visible: page.activityOffset < page.activityTotal
                        text: page.loadingMore ? "Loading..." : "Load more"
                        size: "sm"
                        variant: "secondary"
                        enabled: !page.loadingMore
                        onClicked: page.loadActivity(false)
                    }

                    Item { width: 1; height: 8 }
                }
            }

            DesktopScrollArea {
                anchors.fill: parent
                visible: page.viewMode === "discover" && page.state === "ready"

                Column {
                    id: discoverColumn
                    objectName: "musicBrowseDiscover"
                    width: Math.max(0, parent.width)
                    spacing: 20

                    Repeater {
                        model: page.discoverClusters

                        delegate: Column {
                            readonly property var cluster: modelData || ({ items: [] })
                            width: discoverColumn.width
                            spacing: 8

                            DesktopText {
                                width: parent.width
                                text: (cluster.sourceType === "album" ? "Because you listened to "
                                    : (cluster.sourceType === "artist" ? "Similar to " : "")) + String(cluster.sourceName || "")
                                typeRole: DesktopTheme.text.subtitle
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }

                            ListView {
                                width: parent.width
                                height: 196
                                orientation: ListView.Horizontal
                                spacing: 12
                                clip: true
                                model: cluster.items || []
                                boundsBehavior: Flickable.StopAtBounds

                                delegate: MusicCoverCard {
                                    readonly property var rec: modelData || ({})
                                    readonly property var contextTarget: ({
                                        publicId: String(rec.target_id || ""),
                                        title: String(rec.targetTitle || rec.name || ""),
                                        name: String(rec.targetTitle || rec.name || ""),
                                        artistName: String(rec.targetArtistName || ""),
                                        coverImage: { url: String(rec.coverImageUrl || "") }
                                    })
                                    width: 138
                                    height: implicitHeight
                                    contextKind: rec.target_type === "artist" ? "artist"
                                        : (rec.target_type === "album" ? "album" : "song")
                                    contextItem: contextTarget
                                    api: page.api
                                    controller: page.controller
                                    router: page.router
                                    auth: page.auth
                                    title: String(rec.targetTitle || rec.target_id || rec.name || "Recommendation")
                                    subtitle: String(rec.targetArtistName || rec.target_type || "")
                                    artworkSource: String(rec.coverImageUrl || "")
                                    iconName: rec.target_type === "artist" ? "artists" : (rec.target_type === "album" ? "albums" : "music")
                                    onActivated: page.openRecommendation(rec)
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    function emptyTitleForMode() {
        if (page.viewMode === "grid") return "No albums found";
        if (page.viewMode === "list") return "No songs";
        if (page.viewMode === "timeline") return "No albums with year information";
        if (page.viewMode === "activity") return "No listening activity yet";
        if (page.viewMode === "discover") return "No recommendations yet";
        return "Nothing here yet";
    }
}
