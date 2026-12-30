import QtQuick
import Baander.Theme
import Baander.Components
import Baander.Desktop.Components
import "musicTiles.js" as Tiles

/**
 * The music and search part of the TV shell: a NavigationStack over the start page of the music, its lists, the pages of
 * an album, an artist and a playlist, Search and Now playing. The app shell calls openMusic() and openSearch() from its
 * rail; a rail entry can also be passed to handleRailEntry(). What plays goes on when Now playing is left, and that page
 * opens as it was.
 */
FocusScope {
    id: root
    /** The AppController, whose commands reach whatever plays. */
    property var controller: null
    /** The client core's names for the member who listens. */
    property var memberClient: null
    property var searchModel: null
    property var playbackQueue: null
    property var engine: null
    property var nowPlaying: ({})
    property var lyricsModel: null
    property bool autoOpenMusic: true

    readonly property bool musicPlaying: playbackQueue ? playbackQueue.playing === true : false
    /** The song that the player has. */
    readonly property string playingId: root.nowPlaying.kind === "song" ? root.nowPlaying.id || "" : ""

    property alias navigationStack: stack
    property alias currentScreen: stack.currentScreen
    readonly property alias player: player
    readonly property alias noticeText: noticeLabel
    readonly property alias notice: notice

    signal detailRequested(string kind, string publicId, var item)

    function currentScreenName() {
        return stack.currentScreen && stack.currentScreen.objectName
            ? stack.currentScreen.objectName : "";
    }

    /** Back leads from a page that the rail opened to the rail, and not through everything that was open before. */
    function openMusic() {
        if (currentScreenName() === "musicHomeScreen") return;
        stack.reset(homeComponent);
    }

    function openSearch() {
        if (currentScreenName() === "searchScreen") return;
        stack.reset(searchComponent);
    }

    /** One of the lists that the start page of the music leads to. */
    function openList(id) {
        if (id === "songs") stack.push(songsComponent);
        else if (id === "genres") stack.push(genresComponent);
        else if (id === "favorites") stack.push(favoritesComponent);
        else stack.push(gridComponent, { kind: id });
    }

    /** Films and series have their pages in another part of the shell, and a song plays. */
    function openItem(kind, publicId, item) {
        if (kind === "movie" || kind === "series") root.detailRequested(kind, publicId, item);
        else if (kind === "song") player.play({ kind: "song", item: Object.assign({}, item, { publicId: publicId }) });
        else stack.push(detailComponent, { kind: kind, publicId: publicId });
    }

    function openNowPlaying() {
        if (currentScreenName() === "nowPlayingScreen") return;
        stack.push(nowPlayingComponent);
    }

    function handleRailEntry(id) {
        if (id === "music") {
            root.openMusic();
            return true;
        }
        if (id === "search") {
            root.openSearch();
            return true;
        }
        if (id === "nowPlaying") {
            if (!root.playbackQueue || !root.playbackQueue.hasQueue) return false;
            root.openNowPlaying();
            return true;
        }
        return false;
    }

    function pop() {
        stack.pop();
    }

    /** Says for a moment what became of a press. */
    function tell(text) {
        notice.text = text;
        noticeRests.restart();
    }

    Component.onCompleted: {
        if (root.autoOpenMusic && stack.depth === 0) root.openMusic();
    }

    TvMusicPlayer {
        id: player
        client: root.memberClient
        queue: root.playbackQueue
        onStarted: {
            notice.text = "";
            root.openNowPlaying();
        }
        onTold: text => root.tell(text)
    }

    NavigationStack {
        id: stack
        objectName: "libraryNavigationStack"
        anchors.fill: parent
    }

    Rectangle {
        id: notice
        objectName: "libraryNotice"
        property string text: ""
        readonly property string shownText: player.busy && late.passed ? "Loading the songs…" : notice.text
        anchors.horizontalCenter: parent.horizontalCenter
        anchors.bottom: parent.bottom
        visible: notice.shownText.length > 0
        width: noticeLabel.width + 2 * Theme.space.md
        height: noticeLabel.height + 2 * Theme.space.sm
        radius: Theme.radius.md
        color: Theme.color.popover
        border.color: Theme.color.border
        border.width: 2
        Accessible.role: Accessible.AlertMessage
        Accessible.name: notice.shownText

        TypeText {
            id: noticeLabel
            anchors.centerIn: parent
            width: Math.min(implicitWidth, root.width - 4 * Theme.space.md)
            text: notice.shownText
            typeRole: Theme.text.body
            color: Theme.color.popoverForeground
            wrapMode: Text.Wrap
            maximumLineCount: 3
        }

        Timer {
            id: noticeRests
            interval: 4000
            onTriggered: notice.text = ""
        }

        Timer {
            id: late
            property bool passed: false
            interval: 1000
            running: player.busy
            onRunningChanged: if (late.running) late.passed = false
            onTriggered: late.passed = true
        }
    }

    Component {
        id: homeComponent
        MusicHomeScreen {
            client: root.memberClient
            onWayOpened: id => root.openList(id)
            onItemActivated: (kind, publicId, item) => root.openItem(kind, publicId, item)
        }
    }

    Component {
        id: gridComponent
        CatalogGridScreen {
            client: root.memberClient
            onItemActivated: (kind, publicId, item) => root.openItem(kind, publicId, item)
        }
    }

    Component {
        id: songsComponent
        SongsScreen {
            client: root.memberClient
            playingId: root.playingId
            onPlayRequested: wanted => player.play(wanted)
        }
    }

    Component {
        id: genresComponent
        GenresScreen {
            client: root.memberClient
            onGenreActivated: (slug, name) => stack.push(gridComponent, { kind: "albums", genre: slug, genreName: name })
        }
    }

    Component {
        id: favoritesComponent
        FavoritesScreen {
            client: root.memberClient
            playingId: root.playingId
            onPlayRequested: wanted => player.play(wanted)
            onItemActivated: (kind, publicId, item) => root.openItem(kind, publicId, item)
        }
    }

    Component {
        id: detailComponent
        CatalogDetailScreen {
            client: root.memberClient
            playingId: root.playingId
            onPlayRequested: wanted => player.play(wanted)
            onItemActivated: (kind, publicId, item) => root.openItem(kind, publicId, item)
        }
    }

    Component {
        id: searchComponent
        SearchScreen {
            searchModel: root.searchModel
            recent: Tiles.playedOnce(recentRead.rows)
            onItemActivated: function(kind, publicId, item) { root.openItem(kind, publicId, item); }

            ClientRead {
                id: recentRead
                client: root.memberClient
                name: "activity.recent"
                parameters: ({ mediaType: "music", limit: 20 })
            }
        }
    }

    Component {
        id: nowPlayingComponent
        NowPlayingPage {
            controller: root.controller
            playbackQueue: root.playbackQueue
            engine: root.engine
            nowPlaying: root.nowPlaying
            lyricsModel: root.lyricsModel
        }
    }
}
