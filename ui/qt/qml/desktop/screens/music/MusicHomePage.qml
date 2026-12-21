import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

FocusScope {
    id: page
    objectName: "musicHomePage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.home"
    property string title: "Music"
    property string subtitle: "Recently played, new music and playlists."

    property string state: "loading"
    property string errorMessage: ""
    property string actionError: ""
    property var rows: []
    property int generation: 0
    property int pending: 0
    property int failures: 0

    readonly property alias apiHelper: helper
    readonly property alias player: player
    readonly property alias contentScroll: contentScroll
    readonly property alias rowsColumn: rowsColumn
    readonly property alias stateView: stateView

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

    function albumArtwork(album) {
        const cover = album && album.coverImage;
        return cover && cover.url ? String(cover.url) : "";
    }

    function albumSubtitle(album) {
        const artists = album && Array.isArray(album.artists) ? album.artists : [];
        const names = [];
        for (let i = 0; i < artists.length; ++i) {
            const artist = artists[i];
            if (artist && artist.name) names.push(String(artist.name));
            else if (typeof artist === "string" && artist.length > 0) names.push(artist);
        }
        if (names.length > 0) return names.join(", ");
        if (album && album.year) return String(album.year);
        return album && album.type ? String(album.type) : "";
    }

    function albumItem(album) {
        return {
            kind: "album",
            publicId: String(album && album.publicId ? album.publicId : ""),
            title: String(album && album.title ? album.title : "Untitled"),
            subtitle: page.albumSubtitle(album),
            subtitle2: album && album.year ? String(album.year) : "",
            artwork: page.albumArtwork(album),
            badge: "",
            contextKind: album && album.publicId ? "album" : "",
            contextItem: album || ({})
        };
    }

    function recentItem(entry) {
        const songTitle = entry && entry.songTitle ? String(entry.songTitle) : "";
        const albumTitle = entry && entry.albumTitle ? String(entry.albumTitle) : "";
        const artistName = entry && entry.artistName ? String(entry.artistName) : "";
        const cover = entry && entry.coverImage;
        return {
            kind: "recent",
            publicId: String(entry && (entry.songPublicId || entry.albumPublicId || entry.publicId) || ""),
            songPublicId: String(entry && entry.songPublicId ? entry.songPublicId : ""),
            albumPublicId: String(entry && entry.albumPublicId ? entry.albumPublicId : ""),
            songTitle: songTitle,
            artistName: artistName,
            available: entry ? entry.songAvailable !== false : false,
            title: songTitle.length > 0 ? songTitle : (albumTitle.length > 0 ? albumTitle : "Unknown"),
            subtitle: artistName.length > 0 ? artistName : albumTitle,
            subtitle2: albumTitle.length > 0 && artistName.length > 0 ? albumTitle : "",
            artwork: cover && cover.url ? String(cover.url) : "",
            badge: entry && entry.songAvailable === false ? "Unavailable" : "",
            contextKind: entry && entry.songPublicId ? "song" : "",
            contextItem: ({
                publicId: String(entry && entry.songPublicId ? entry.songPublicId : ""),
                title: songTitle,
                artistName: artistName,
                albumName: albumTitle,
                albumId: String(entry && entry.albumPublicId ? entry.albumPublicId : ""),
                available: entry ? entry.songAvailable !== false : false
            })
        };
    }

    function playlistItem(playlist) {
        const description = playlist && playlist.description ? String(playlist.description) : "";
        const count = playlist && playlist.songCount !== undefined ? Number(playlist.songCount) : 0;
        return {
            kind: "playlist",
            publicId: String(playlist && playlist.publicId ? playlist.publicId : ""),
            title: String(playlist && playlist.name ? playlist.name : "Playlist"),
            subtitle: description.length > 0 ? description : (count === 1 ? "1 song" : count + " songs"),
            subtitle2: "",
            artwork: "",
            badge: playlist && playlist.isSmart === true ? "Smart" : ""
        };
    }

    function forYouItem(entry) {
        const song = entry && entry.song ? entry.song : {};
        return {
            kind: "forYou",
            publicId: String(song.public_id || ""),
            title: String(song.title || "Unknown"),
            subtitle: String(entry && entry.explanation ? entry.explanation : "Recommended for you"),
            subtitle2: "",
            artwork: "",
            available: song.available === true,
            badge: song.available === true ? "" : "Unavailable",
            contextKind: song.public_id ? "song" : "",
            contextItem: ({
                publicId: String(song.public_id || ""),
                title: String(song.title || "Unknown"),
                artistName: String(song.artistName || ""),
                albumName: String(song.albumName || ""),
                albumId: String(song.albumId || song.albumPublicId || ""),
                available: song.available === true
            })
        };
    }

    function load() {
        const generation = ++page.generation;
        page.state = "loading";
        page.errorMessage = "";
        page.actionError = "";
        page.rows = [];
        page.pending = 4;
        page.failures = 0;

        let albums = [];
        let recentlyPlayed = [];
        let playlists = [];
        let forYou = [];

        function finishRow(success, response, fallback) {
            if (generation !== page.generation) return;
            if (!success) {
                page.failures += 1;
                if (page.errorMessage.length === 0) page.errorMessage = helper.errorMessage(response, fallback);
            }
            page.pending -= 1;
            if (page.pending > 0) return;
            if (page.failures > 0) {
                page.state = "error";
                return;
            }
            const nextRows = [];
            if (recentlyPlayed.length > 0) {
                nextRows.push({
                    id: "recentlyPlayed",
                    title: "Recently Played",
                    actionRoute: "/music/browse?view=activity",
                    items: recentlyPlayed
                });
            }
            if (forYou.length > 0) {
                nextRows.push({
                    id: "forYou",
                    title: "For You",
                    actionRoute: "/music/browse?view=discover",
                    items: forYou
                });
            }
            if (albums.length > 0) {
                nextRows.push({
                    id: "recentlyAdded",
                    title: "Recently Added",
                    actionRoute: "/music/albums",
                    items: albums.slice(0, 8)
                });
            }
            if (playlists.length > 0) {
                nextRows.push({
                    id: "playlists",
                    title: "Playlists",
                    actionRoute: "/music/playlists",
                    items: playlists
                });
            }
            if (albums.length > 0) {
                nextRows.push({
                    id: "albums",
                    title: "Albums",
                    actionRoute: "/music/albums",
                    items: albums.slice(0, 16)
                });
            }
            page.rows = nextRows;
            page.state = nextRows.length === 0 ? "empty" : "ready";
        }

        helper.get("/api/albums/", { page: 1, limit: 20, sort: "title", order: "asc" }, function(response) {
            if (generation !== page.generation) return;
            if (helper.ok(response)) {
                const raw = helper.arrayOf(helper.payload(response));
                for (let i = 0; i < raw.length; ++i) albums.push(page.albumItem(raw[i]));
                finishRow(true, response, "");
            } else {
                finishRow(false, response, "Recently added albums could not be loaded.");
            }
        });

        helper.get("/api/activity/history", { limit: 10, offset: 0 }, function(response) {
            if (generation !== page.generation) return;
            if (helper.ok(response)) {
                const raw = helper.arrayOf(helper.payload(response));
                for (let i = 0; i < raw.length; ++i) {
                    const item = page.recentItem(raw[i]);
                    if (item.title.length > 0 && item.title !== "Unknown") recentlyPlayed.push(item);
                }
                finishRow(true, response, "");
            } else {
                finishRow(false, response, "Recently played could not be loaded.");
            }
        });

        helper.get("/api/playlists/", { limit: 100, offset: 0 }, function(response) {
            if (generation !== page.generation) return;
            if (helper.ok(response)) {
                const raw = helper.arrayOf(helper.payload(response));
                for (let i = 0; i < raw.length; ++i) playlists.push(page.playlistItem(raw[i]));
                finishRow(true, response, "");
            } else {
                finishRow(false, response, "Playlists could not be loaded.");
            }
        });

        helper.get("/api/recommendations/for-you", { limit: 12 }, function(response) {
            if (generation !== page.generation) return;
            if (helper.ok(response)) {
                const raw = helper.arrayOf(helper.payload(response));
                for (let i = 0; i < raw.length; ++i) {
                    const item = page.forYouItem(raw[i]);
                    if (item.publicId.length > 0) forYou.push(item);
                }
                finishRow(true, response, "");
            } else {
                finishRow(false, response, "Recommendations could not be loaded.");
            }
        });
    }

    function activateItem(item) {
        if (!item) return;
        page.actionError = "";
        if (item.kind === "album") {
            page.navigate("/music/albums/" + encodeURIComponent(item.publicId));
        } else if (item.kind === "playlist") {
            page.navigate("/music/playlists/" + encodeURIComponent(item.publicId));
        } else if (item.kind === "recent") {
            if (item.albumPublicId.length > 0) page.navigate("/music/albums/" + encodeURIComponent(item.albumPublicId));
            else if (item.songPublicId.length > 0) page.navigate("/music/songs/" + encodeURIComponent(item.songPublicId));
        } else if (item.kind === "forYou") {
            if (!item.available) {
                page.actionError = "This recommended song is unavailable.";
                return;
            }
            if (!player.playTrack({ publicId: item.publicId, title: item.title, available: true })) {
                page.actionError = player.lastError;
            }
        }
    }

    function playItem(item) {
        if (!item) return;
        page.actionError = "";
        if (item.kind === "recent" && item.songPublicId.length > 0) {
            if (!item.available) {
                page.actionError = "This song is unavailable.";
                return;
            }
            if (!player.playTrack({
                publicId: item.songPublicId,
                title: item.songTitle,
                artistName: item.artistName,
                available: true
            })) {
                page.actionError = player.lastError;
            }
        } else if (item.kind === "forYou") {
            page.activateItem(item);
        } else if (item.kind === "album") {
            page.activateItem(item);
        }
    }

    Component.onCompleted: page.load()

    MusicApi {
        id: helper
        api: page.api
    }

    MusicPlayer {
        id: player
        controller: page.controller
        api: page.api
    }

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
            state: page.state === "empty" ? "empty" : (page.state === "error" ? "error" : "loading")
            errorMessage: page.errorMessage
            loadingText: "Loading your music..."
            emptyTitle: "Your library is empty"
            emptyDescription: "Add your music library to get started."
            onRetryRequested: page.load()
        }
    }

    DesktopScrollArea {
        id: contentScroll
        anchors.fill: parent
        anchors.topMargin: 24
        visible: page.state === "ready"

        Column {
            x: 24
            width: Math.max(0, contentScroll.availableWidth - 48)
            spacing: 22

            Item {
                width: parent.width
                height: Math.max(48, headerContent.implicitHeight)

                MusicPageHeader {
                    id: headerContent
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.verticalCenter: parent.verticalCenter
                    title: page.title
                    subtitle: page.subtitle

                    DesktopButton {
                        text: "Albums"
                        size: "sm"
                        variant: "secondary"
                        onClicked: page.navigate("/music/albums")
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
            }

            Column {
                id: rowsColumn
                width: parent.width
                spacing: 22

                Repeater {
                    model: page.rows

                    delegate: Column {
                        readonly property var row: modelData || ({ items: [] })
                        width: rowsColumn.width
                        spacing: 8

                        Item {
                            width: parent.width
                            height: 28

                            DesktopText {
                                anchors.left: parent.left
                                anchors.verticalCenter: parent.verticalCenter
                                text: String(row.title || "")
                                typeRole: DesktopTheme.text.subtitle
                                color: DesktopTheme.color.foreground
                            }

                            DesktopButton {
                                anchors.right: parent.right
                                anchors.verticalCenter: parent.verticalCenter
                                visible: String(row.actionRoute || "").length > 0
                                text: "See all"
                                size: "sm"
                                variant: "ghost"
                                onClicked: page.navigate(String(row.actionRoute))
                            }
                        }

                        ListView {
                            id: rowList
                            objectName: "musicHomeRow-" + String(row.id || "")
                            width: parent.width
                            height: 252
                            orientation: ListView.Horizontal
                            spacing: 14
                            clip: true
                            model: row.items || []
                            boundsBehavior: Flickable.StopAtBounds

                            delegate: MusicCoverCard {
                                objectName: "musicHomeCard-" + String(row.id || "") + "-" + index
                                width: 164
                                height: implicitHeight
                                contextKind: String(modelData.contextKind || "")
                                contextItem: modelData.contextItem || ({})
                                api: page.api
                                controller: page.controller
                                router: page.router
                                auth: page.auth
                                title: String(modelData.title || "")
                                subtitle: String(modelData.subtitle || "")
                                subtitle2: String(modelData.subtitle2 || "")
                                artworkSource: String(modelData.artwork || "")
                                iconName: modelData.kind === "playlist" ? "playlists"
                                    : (modelData.kind === "forYou" ? "sparkles" : "albums")
                                badgeText: String(modelData.badge || "")
                                dimmed: modelData.available === false
                                onActivated: page.activateItem(modelData)
                                onPlayRequested: page.playItem(modelData)
                            }
                        }
                    }
                }
                Item { width: 1; height: 12 }
            }
        }
    }
}
