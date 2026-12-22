import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

FocusScope {
    id: page
    objectName: "musicArtistDetailPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.artist"
    property string title: "Artist"
    property string subtitle: "Artist details, albums songs and playback actions."

    property string state: "loading"
    property string errorMessage: ""
    property var artist: ({})
    property var albums: []
    property int pageNumber: 1
    property int lastPage: 1
    property int albumTotal: 0
    property bool loadingMore: false
    property bool loved: false
    property bool loveKnown: false
    property bool loveBusy: false
    property string actionError: ""
    property string statusMessage: ""
    property bool songsLoading: false
    property bool songsLoaded: false
    property var songCache: []
    property int generation: 0
    property bool artistDone: false
    property bool albumsDone: false
    property bool loveDone: false
    property bool artistFailed: false
    property int albumsGeneration: 0
    property int loveGeneration: 0
    property int songsGeneration: 0

    readonly property string publicId: page.param("publicId")
    readonly property string artistName: String(page.artist.name || "Artist")
    readonly property string metaLine: {
        const parts = [];
        if (page.artist.disambiguation) parts.push(String(page.artist.disambiguation));
        if (page.artist.type) parts.push(String(page.artist.type));
        if (page.artist.country) parts.push(String(page.artist.country));
        if (page.albumTotal > 0) parts.push(page.albumTotal === 1 ? "1 album" : page.albumTotal + " albums");
        return parts.join(" · ");
    }
    readonly property string artworkUrl: {
        const cover = page.artist && page.artist.coverImage;
        return cover && cover.url ? String(cover.url) : "";
    }

    readonly property alias apiHelper: helper
    readonly property alias player: player
    readonly property alias header: header
    readonly property alias playButton: playButton
    readonly property alias shuffleButton: shuffleButton
    readonly property alias loveButton: loveButton
    readonly property alias stateView: stateView
    readonly property alias albumsFlow: albumsFlow
    readonly property alias loadMoreButton: loadMoreButton
    readonly property alias contentScroll: contentScroll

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

    function goBack() {
        if (page.router && typeof page.router.back === "function" && page.router.canGoBack === true) page.router.back();
        else page.navigate("/music/artists");
    }

    function artworkOf(album) {
        const cover = album && album.coverImage;
        return cover && cover.url ? String(cover.url) : "";
    }

    function subtitleOf(album) {
        const artists = album && Array.isArray(album.artists) ? album.artists : [];
        const names = [];
        for (let i = 0; i < artists.length; ++i) {
            const entry = artists[i];
            if (entry && entry.name) names.push(String(entry.name));
            else if (typeof entry === "string" && entry.length > 0) names.push(entry);
        }
        if (names.length > 0) return names.join(", ");
        return album && album.year ? String(album.year) : "";
    }

    function maybeFinishPrimary() {
        if (!page.artistDone || !page.albumsDone || !page.loveDone) return;
        page.state = page.artistFailed ? "error" : "ready";
    }

    function load() {
        const generation = ++page.generation;
        const id = page.publicId;
        page.state = "loading";
        page.errorMessage = "";
        page.actionError = "";
        page.statusMessage = "";
        page.artist = ({});
        page.albums = [];
        page.pageNumber = 1;
        page.lastPage = 1;
        page.albumTotal = 0;
        page.loved = false;
        page.loveKnown = false;
        page.songsLoaded = false;
        page.songCache = [];
        page.artistDone = false;
        page.albumsDone = false;
        page.loveDone = false;
        page.artistFailed = false;
        if (id.length === 0) {
            page.errorMessage = "The artist has no public id.";
            page.state = "error";
            return;
        }
        helper.get("/api/artists/" + encodeURIComponent(id), null, function(response) {
            if (generation !== page.generation) return;
            page.artistDone = true;
            if (!helper.ok(response)) {
                page.artistFailed = true;
                page.errorMessage = helper.errorMessage(response, "Failed to load artist.");
            } else {
                page.artist = helper.payload(response) || ({});
            }
            page.maybeFinishPrimary();
        });
        helper.get("/api/albums/", { artistId: id, page: 1, limit: 24, sort: "title", order: "asc" }, function(response) {
            if (generation !== page.generation) return;
            page.albumsDone = true;
            if (helper.ok(response)) {
                page.albums = helper.arrayOf(helper.payload(response));
                const meta = helper.meta(response);
                page.pageNumber = meta.current_page !== undefined ? Number(meta.current_page) : 1;
                page.lastPage = meta.last_page !== undefined ? Math.max(1, Number(meta.last_page)) : 1;
                page.albumTotal = meta.total !== undefined ? Number(meta.total) : page.albums.length;
            } else if (page.errorMessage.length === 0) {
                page.actionError = helper.errorMessage(response, "The artist's albums could not be loaded.");
            }
            page.maybeFinishPrimary();
        });
        helper.get("/api/user/artists/loved/state", { artistIds: id }, function(response) {
            if (generation !== page.generation) return;
            page.loveDone = true;
            if (helper.ok(response)) {
                const data = helper.payload(response) || ({});
                page.loved = data[id] === true;
                page.loveKnown = true;
            }
            page.maybeFinishPrimary();
        });
    }

    function loadMoreAlbums() {
        if (page.loadingMore || page.pageNumber >= page.lastPage) return;
        const generation = ++page.albumsGeneration;
        const id = page.publicId;
        page.loadingMore = true;
        page.actionError = "";
        helper.get("/api/albums/", {
            artistId: id,
            page: page.pageNumber + 1,
            limit: 24,
            sort: "title",
            order: "asc"
        }, function(response) {
            if (generation !== page.albumsGeneration) return;
            page.loadingMore = false;
            if (!helper.ok(response)) {
                page.actionError = helper.errorMessage(response, "Could not load more albums.");
                return;
            }
            const next = helper.arrayOf(helper.payload(response));
            const merged = page.albums.slice();
            for (let i = 0; i < next.length; ++i) merged.push(next[i]);
            page.albums = merged;
            const meta = helper.meta(response);
            page.pageNumber = meta.current_page !== undefined ? Number(meta.current_page) : page.pageNumber + 1;
            page.lastPage = meta.last_page !== undefined ? Math.max(1, Number(meta.last_page)) : page.lastPage;
        });
    }

    function fetchSongPage(generation, cursor, rows, pagesRead, shuffle) {
        const query = { artistId: page.publicId, limit: 100 };
        if (cursor.length > 0) query.cursor = cursor;
        helper.get("/api/songs/", query, function(response) {
            if (generation !== page.songsGeneration) return;
            if (!helper.ok(response)) {
                page.songsLoading = false;
                page.actionError = helper.errorMessage(response, "The artist's songs could not be loaded.");
                return;
            }
            const raw = helper.arrayOf(helper.payload(response));
            for (let i = 0; i < raw.length; ++i) rows.push(raw[i]);
            const meta = helper.meta(response);
            const nextCursor = meta.next_cursor ? String(meta.next_cursor) : "";
            const hasNext = meta.has_next_page === true && nextCursor.length > 0 && pagesRead < 100;
            if (hasNext) {
                page.fetchSongPage(generation, nextCursor, rows, pagesRead + 1, shuffle);
                return;
            }
            page.songCache = rows;
            page.songsLoaded = true;
            page.songsLoading = false;
            page.startPlayback(rows, shuffle);
        });
    }

    function startPlayback(songs, shuffle) {
        const extras = {
            artworkUrl: page.artworkUrl,
            artistName: page.artistName,
            albumLanguage: ""
        };
        if (!player.playAll(page.publicId, page.artistName, songs, extras, shuffle)) {
            page.actionError = player.lastError;
            return;
        }
        page.statusMessage = "";
    }

    function playArtist(shuffle) {
        page.actionError = "";
        if (page.songsLoaded && page.songCache.length > 0) {
            page.startPlayback(page.songCache, shuffle);
            return;
        }
        if (page.songsLoading) return;
        page.songsLoading = true;
        const generation = ++page.songsGeneration;
        page.fetchSongPage(generation, "", [], 0, shuffle);
    }

    function toggleLove() {
        if (page.loveBusy || !page.loveKnown || page.publicId.length === 0) return;
        const target = !page.loved;
        page.loveBusy = true;
        page.actionError = "";
        page.statusMessage = "";
        const generation = ++page.loveGeneration;
        function finish(response) {
            if (generation !== page.loveGeneration) return;
            page.loveBusy = false;
            if (!helper.ok(response)) {
                page.actionError = helper.errorMessage(response, "Could not update Favorites. Try again.");
                return;
            }
            page.loved = target;
            page.statusMessage = target ? "Added to Favorites." : "Removed from Favorites.";
        }
        const path = "/api/user/artists/loved/" + encodeURIComponent(page.publicId);
        if (target) helper.put(path, {}, finish);
        else helper.remove(path, finish);
    }

    function openAlbum(album) {
        if (!album || !album.publicId) return;
        page.navigate("/music/albums/" + encodeURIComponent(String(album.publicId)));
    }

    Component.onCompleted: page.load()

    Connections {
        target: DesktopSelection
        function onSaved(kind, item) {
            if (kind === "album") helper.updateSaved(page, "albums", item);
            else if (kind === "artist" && item.publicId === page.publicId) page.artist = Object.assign({}, page.artist, item);
        }
    }

    MusicApi { id: helper; api: page.api }
    MusicPlayer { id: player; controller: page.controller; api: page.api }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Item {
        anchors.fill: parent
        anchors.margins: 24
        visible: page.state !== "ready"

        MusicStatePanel {
            id: stateView
            anchors.fill: parent
            state: page.state === "error" ? "error" : "loading"
            errorMessage: page.errorMessage
            loadingText: "Loading artist..."
            onRetryRequested: page.load()
        }
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 12
        visible: page.state === "ready"

        MusicPageHeader {
            id: header
            width: parent.width
            backVisible: true
            title: page.artistName
            subtitle: page.metaLine
            onBackRequested: page.goBack()

            DesktopButton {
                id: playButton
                objectName: "musicArtistPlay"
                text: "Play"
                iconName: "play"
                size: "sm"
                variant: "primary"
                enabled: !page.songsLoading
                onClicked: page.playArtist(false)
            }

            DesktopButton {
                id: shuffleButton
                objectName: "musicArtistShuffle"
                text: "Shuffle"
                iconName: "shuffle"
                size: "sm"
                variant: "secondary"
                enabled: !page.songsLoading
                onClicked: page.playArtist(true)
            }

            DesktopButton {
                id: loveButton
                objectName: "musicArtistLove"
                text: !page.loveKnown ? "Favorite" : (page.loved ? "Unfavorite" : "Favorite")
                iconName: "star"
                size: "sm"
                variant: page.loved ? "primary" : "outline"
                enabled: page.loveKnown && !page.loveBusy
                onClicked: page.toggleLove()
            }

            DesktopButton {
                objectName: "musicArtistEdit"
                visible: page.auth !== null && page.auth.isAdmin === true
                text: "Edit"
                iconName: "edit"
                size: "sm"
                variant: "outline"
                onClicked: DesktopSelection.edit("artist", page.publicId)
            }
        }

        DesktopText {
            visible: page.actionError.length > 0
            width: parent.width
            text: page.actionError
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            visible: page.statusMessage.length > 0
            width: parent.width
            text: page.statusMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.success
        }

        DesktopScrollArea {
            id: contentScroll
            width: parent.width
            height: parent.height - header.height - 64

            Column {
                width: Math.max(0, parent.width)
                spacing: 16

                Row {
                    width: parent.width
                    spacing: 16

                    DesktopArtwork {
                        width: 72
                        height: 72
                        radius: 36
                        source: page.artworkUrl
                        iconName: "artists"
                        iconSize: 30
                    }

                    Column {
                        width: Math.max(120, parent.width - 88)
                        anchors.verticalCenter: parent.verticalCenter
                        spacing: 4

                        DesktopText {
                            width: parent.width
                            text: page.artistName
                            typeRole: DesktopTheme.text.title
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopText {
                            visible: page.metaLine.length > 0
                            width: parent.width
                            text: page.metaLine
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopText {
                            visible: String(page.artist.biography || "").length > 0
                            width: parent.width
                            text: String(page.artist.biography || "")
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideRight
                            maximumLineCount: 3
                        }
                    }
                }

                Rectangle {
                    width: parent.width
                    height: 1
                    color: DesktopTheme.color.border
                }

                DesktopText {
                    visible: page.albums.length === 0
                    text: "No albums for this artist."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                Flow {
                    id: albumsFlow
                    objectName: "musicArtistAlbumsFlow"
                    width: parent.width
                    spacing: 16

                    Repeater {
                        model: page.albums

                        delegate: MusicCoverCard {
                            readonly property var album: modelData || ({})
                            objectName: "musicArtistAlbumCard-" + index
                            width: 168
                            height: implicitHeight
                            contextKind: "album"
                            contextItem: album
                            api: page.api
                            controller: page.controller
                            router: page.router
                            auth: page.auth
                            title: String(album.title || "Untitled")
                            subtitle: page.subtitleOf(album)
                            artworkSource: page.artworkOf(album)
                            iconName: "albums"
                            onActivated: page.openAlbum(album)
                        }
                    }
                }

                DesktopButton {
                    id: loadMoreButton
                    objectName: "musicArtistLoadMore"
                    visible: page.pageNumber < page.lastPage
                    text: page.loadingMore ? "Loading..." : "Load more"
                    size: "sm"
                    variant: "secondary"
                    enabled: !page.loadingMore
                    onClicked: page.loadMoreAlbums()
                }

                Item { width: 1; height: 8 }
            }
        }
    }
}
