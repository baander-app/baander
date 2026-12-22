import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

FocusScope {
    id: page
    objectName: "musicFavoritesPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.favorites"
    property string title: "Favorites"
    property string subtitle: "Loved songs, albums and artists."

    property string tab: "songs"
    property string state: "loading"
    property string errorMessage: ""
    property string actionError: ""
    property string statusMessage: ""
    property var items: []
    property int pageNumber: 1
    property int lastPage: 1
    property int total: 0
    property int limit: 48
    property int generation: 0
    property bool unloveBusy: false

    readonly property var tabModel: [
        { key: "songs", label: "Songs", icon: "songs" },
        { key: "albums", label: "Albums", icon: "albums" },
        { key: "artists", label: "Artists", icon: "artists" }
    ]

    readonly property alias apiHelper: helper
    readonly property alias liveReload: liveReload
    readonly property alias player: player
    readonly property alias tabs: tabs
    readonly property alias stateView: stateView
    readonly property alias songsList: songsList
    readonly property alias itemsFlow: itemsFlow
    readonly property alias prevButton: prevButton
    readonly property alias nextButton: nextButton
    readonly property alias pageLabel: pageLabel
    readonly property alias actionErrorText: actionErrorText
    readonly property alias statusText: statusText
    readonly property alias addDialog: addDialog

    function param(name) {
        if (!page.params || page.params[name] === undefined) return "";
        return String(page.params[name]);
    }

    function focusInitial() {
        if (page.state === "ready") page.forceActiveFocus();
        else stateView.focusInitial();
    }

    function navigate(path) {
        if (page.router && typeof page.router.navigate === "function") page.router.navigate(path);
    }

    function artistNames(album) {
        const list = album && Array.isArray(album.artists) ? album.artists : [];
        const names = [];
        for (let i = 0; i < list.length; ++i) {
            const entry = list[i];
            if (entry && entry.name) names.push(String(entry.name));
            else if (typeof entry === "string" && entry.length > 0) names.push(entry);
        }
        return names.join(", ");
    }

    function artworkOf(album) {
        const cover = album && album.coverImage;
        return cover && cover.url ? String(cover.url) : "";
    }

    function subtitleOf(album) {
        const names = page.artistNames(album);
        return names.length > 0 ? names : (album && album.year ? String(album.year) : "");
    }

    function singularTab() {
        if (page.tab === "albums") return "album";
        if (page.tab === "artists") return "artist";
        return "song";
    }

    function load() {
        page.state = "loading";
        page.errorMessage = "";
        page.actionError = "";
        page.items = [];
        page.fetch(null);
    }

    /** With `done`, the read replaces what is shown only once it answers and keeps it when it fails. */
    function fetch(done) {
        const generation = ++page.generation;
        helper.get("/api/user/" + page.tab + "/loved", { page: page.pageNumber, limit: page.limit }, function(response) {
            if (generation !== page.generation) {
                if (done) done(false);
                return;
            }
            if (!helper.ok(response)) {
                const refused = liveReload.refused(response);
                if (!done || refused || page.state === "loading") {
                    page.items = [];
                    page.errorMessage = helper.errorMessage(response, "Could not load your favorite " + page.tab + ".");
                    page.state = "error";
                }
                if (done) done(refused);
                return;
            }
            const raw = helper.arrayOf(helper.payload(response));
            const meta = helper.meta(response);
            const lastPage = meta.last_page !== undefined ? Math.max(1, Number(meta.last_page)) : 1;
            if (raw.length === 0 && page.pageNumber > lastPage) {
                // The last favorite of the shown page is gone, and with it the page.
                page.pageNumber = lastPage;
                page.fetch(done);
                return;
            }
            if (liveReload.differs(page.items, raw)) page.items = raw;
            page.pageNumber = meta.current_page !== undefined ? Number(meta.current_page) : page.pageNumber;
            page.lastPage = lastPage;
            page.total = meta.total !== undefined ? Number(meta.total) : raw.length;
            page.state = raw.length === 0 ? "empty" : "ready";
            if (done) done(true);
        });
    }

    function selectTab(key) {
        const next = ["songs", "albums", "artists"].indexOf(String(key)) >= 0 ? String(key) : "songs";
        if (page.tab === next) return;
        page.tab = next;
        page.pageNumber = 1;
        page.lastPage = 1;
        page.total = 0;
        page.statusMessage = "";
        page.load();
    }

    function changePage(delta) {
        const next = Math.max(1, Math.min(page.lastPage, page.pageNumber + delta));
        if (next === page.pageNumber) return;
        page.pageNumber = next;
        page.load();
    }

    function playSong(index) {
        page.actionError = "";
        const song = page.items[index];
        if (!song) return;
        if (song.available === false) {
            page.actionError = "This song is unavailable.";
            return;
        }
        if (!player.playSongFromList("favorites", "Favorite songs", page.items, index, { artworkUrl: "" })) {
            page.actionError = player.lastError;
        }
    }

    function openSongDetails(index) {
        const song = page.items[index];
        if (!song || !song.publicId) return;
        page.navigate("/music/songs/" + encodeURIComponent(String(song.publicId)));
    }

    function openAddDialog(index) {
        const song = page.items[index];
        if (!song || !song.publicId) return;
        addDialog.openFor(String(song.publicId), String(song.title || ""));
    }

    function unlove(kind, publicId) {
        if (page.unloveBusy || !publicId) return;
        page.unloveBusy = true;
        page.actionError = "";
        page.statusMessage = "";
        ++page.generation;
        helper.remove("/api/user/" + kind + "/loved/" + encodeURIComponent(String(publicId)), function(response) {
            page.unloveBusy = false;
            if (!helper.ok(response)) {
                page.actionError = helper.errorMessage(response, "Could not update Favorites. Try again.");
                return;
            }
            page.statusMessage = "Removed from Favorites.";
            page.load();
        });
    }

    function openAlbum(album) {
        if (!album || !album.publicId) return;
        page.navigate("/music/albums/" + encodeURIComponent(String(album.publicId)));
    }

    function openArtist(artist) {
        if (!artist || !artist.publicId) return;
        page.navigate("/music/artists/" + encodeURIComponent(String(artist.publicId)));
    }

    Component.onCompleted: {
        if (page.router && page.router.query) {
            if (page.router.query.tab) {
                const tab = String(page.router.query.tab);
                if (["songs", "albums", "artists"].indexOf(tab) >= 0) page.tab = tab;
            }
            if (page.router.query.page) {
                const number = Math.trunc(Number(page.router.query.page));
                if (isFinite(number) && number >= 1) page.pageNumber = number;
            }
        }
        page.load();
    }

    MusicApi { id: helper; api: page.api }
    MusicPlayer { id: player; controller: page.controller; api: page.api }

    DesktopLiveReload {
        id: liveReload
        families: ["activity"]
        held: page.unloveBusy
        reload: done => page.fetch(done)
    }

    MusicAddToPlaylistDialog {
        id: addDialog
        api: page.api
        onAdded: function(playlistPublicId, playlistName) {
            page.statusMessage = "Added to " + playlistName + ".";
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
        }

        DesktopTabs {
            id: tabs
            objectName: "musicFavoritesTabs"
            model: page.tabModel
            currentKey: page.tab
            onTabSelected: function(key) { page.selectTab(key); }
        }

        DesktopText {
            id: actionErrorText
            objectName: "musicFavoritesError"
            visible: page.actionError.length > 0
            width: parent.width
            text: page.actionError
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            id: statusText
            objectName: "musicFavoritesStatus"
            visible: page.statusMessage.length > 0
            width: parent.width
            text: page.statusMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.success
        }

        Item {
            width: parent.width
            height: Math.max(120, parent.height - 100)

            MusicStatePanel {
                id: stateView
                anchors.fill: parent
                visible: page.state !== "ready"
                state: page.state === "empty" ? "empty" : (page.state === "error" ? "error" : "loading")
                errorMessage: page.errorMessage
                loadingText: "Loading favorite " + page.tab + "..."
                emptyTitle: page.emptyTitle()
                emptyDescription: "Favorite items appear here."
                onRetryRequested: page.load()
            }

            DesktopScrollArea {
                anchors.fill: parent
                visible: page.state === "ready"

                Column {
                    width: Math.max(0, parent.width)
                    spacing: 14

                    ListView {
                        id: songsList
                        objectName: "musicFavoritesSongs"
                        visible: page.tab === "songs"
                        width: parent.width
                        height: Math.max(120, page.items.length * 54)
                        interactive: false
                        clip: true
                        spacing: 2
                        model: page.tab === "songs" ? page.items : []

                        delegate: MusicTrackRow {
                            readonly property int songIndex: index
                            objectName: "musicFavoriteSong-" + index
                            width: songsList.width
                            songData: modelData || ({})
                            api: page.api
                            controller: page.controller
                            router: page.router
                            auth: page.auth
                            numberText: String((page.pageNumber - 1) * page.limit + index + 1)
                            title: String(modelData.title || "Unknown")
                            subtitle: [modelData.artistName, modelData.albumName].filter(function(v) {
                                return v !== undefined && v !== null && String(v).length > 0;
                            }).join(" · ")
                            durationText: player.formatDuration(modelData.length)
                            available: modelData.available !== false
                            badgeText: modelData.available === false ? "Unavailable" : ""
                            loved: true
                            showLove: true
                            showAdd: true
                            showDetails: true
                            onActivated: page.playSong(songIndex)
                            onLovedToggled: page.unlove("songs", modelData.publicId)
                            onAddRequested: page.openAddDialog(songIndex)
                            onDetailsRequested: page.openSongDetails(songIndex)
                        }
                    }

                    Flow {
                        id: itemsFlow
                        objectName: "musicFavoritesItems"
                        visible: page.tab !== "songs"
                        width: parent.width
                        spacing: 16

                        Repeater {
                            model: page.tab === "songs" ? [] : page.items

                            delegate: Column {
                                readonly property var item: modelData || ({})
                                readonly property bool albumTab: page.tab === "albums"
                                width: 168
                                spacing: 4

                                MusicCoverCard {
                                    objectName: page.tab + "FavoriteCard-" + index
                                    width: 168
                                    height: implicitHeight
                                    contextKind: page.tab === "albums" ? "album" : "artist"
                                    contextItem: item
                                    api: page.api
                                    controller: page.controller
                                    router: page.router
                                    auth: page.auth
                                    title: page.tab === "albums"
                                        ? String(item.title || "Untitled")
                                        : String(item.name || "Unknown artist")
                                    subtitle: page.tab === "albums" ? page.subtitleOf(item) : String(item.disambiguation || item.type || "")
                                    artworkSource: page.tab === "albums" ? page.artworkOf(item) : ""
                                    iconName: page.tab === "albums" ? "albums" : "artists"
                                    onActivated: {
                                        if (page.tab === "albums") page.openAlbum(item);
                                        else page.openArtist(item);
                                    }
                                }

                                DesktopButton {
                                    objectName: page.tab + "FavoriteUnlove-" + index
                                    width: parent.width
                                    text: "Unfavorite"
                                    iconName: "star"
                                    size: "sm"
                                    variant: "ghost"
                                    enabled: !page.unloveBusy
                                    onClicked: page.unlove(page.tab, item.publicId)
                                }
                            }
                        }
                    }
                }
            }
        }

        Row {
            visible: page.state === "ready" && page.lastPage > 1
            anchors.horizontalCenter: parent.horizontalCenter
            spacing: 8

            DesktopButton {
                id: prevButton
                objectName: "musicFavoritesPrev"
                text: "Previous"
                iconName: "chevron-left"
                size: "sm"
                variant: "ghost"
                enabled: page.pageNumber > 1
                onClicked: page.changePage(-1)
            }

            DesktopText {
                id: pageLabel
                anchors.verticalCenter: parent.verticalCenter
                text: page.pageNumber + " / " + page.lastPage
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopButton {
                id: nextButton
                objectName: "musicFavoritesNext"
                text: "Next"
                iconName: "chevron-right"
                size: "sm"
                variant: "ghost"
                enabled: page.pageNumber < page.lastPage
                onClicked: page.changePage(1)
            }
        }
    }

    function emptyTitle() {
        if (page.tab === "albums") return "No favorite albums";
        if (page.tab === "artists") return "No favorite artists";
        return "No favorite songs";
    }
}
