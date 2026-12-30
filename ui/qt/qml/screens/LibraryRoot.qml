import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The music and search part of the TV shell: a NavigationStack over the Music home,
 * A–Z grids, album/artist/playlist/song detail, Search and Now playing. The app shell
 * calls openMusic() and openSearch() from its rail; a rail entry can also be passed to
 * handleRailEntry(). The models, PlaybackQueue, MusicEngine and LyricsModel come from
 * the client core, and the same instances keep the queue and lyrics across leaving and
 * reopening Now playing.
 */
FocusScope {
    id: root
    /** The AppController, for what plays beside the music. */
    property var controller: null
    property var homeModel: null
    property var gridModel: null
    property var detailModel: null
    property var searchModel: null
    property var playbackQueue: null
    property var engine: null
    property var nowPlaying: ({})
    property var lyricsModel: null
    property bool autoOpenMusic: true

    readonly property bool musicPlaying: playbackQueue ? playbackQueue.playing === true : false

    property alias navigationStack: stack
    property alias currentScreen: stack.currentScreen

    signal detailRequested(string kind, string publicId, var item)

    function currentScreenName() {
        return stack.currentScreen && stack.currentScreen.objectName
            ? stack.currentScreen.objectName : "";
    }

    function openMusic() {
        if (currentScreenName() === "musicHomeScreen") return;
        stack.push(homeComponent);
    }

    function openSearch() {
        if (currentScreenName() === "searchScreen") return;
        stack.push(searchComponent);
    }

    function openGrid(kind) {
        stack.push(gridComponent, { kind: kind });
    }

    function openDetail(kind, publicId) {
        stack.push(detailComponent, { kind: kind, publicId: publicId });
    }

    /** Films and series have their pages in another part of the shell. */
    function openItem(kind, publicId, item) {
        if (kind === "movie" || kind === "series") root.detailRequested(kind, publicId, item);
        else root.openDetail(kind, publicId);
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

    Component.onCompleted: {
        if (root.autoOpenMusic && stack.depth === 0) root.openMusic();
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    NavigationStack {
        id: stack
        objectName: "libraryNavigationStack"
        anchors.fill: parent
    }

    Component {
        id: homeComponent
        MusicHomeScreen {
            homeModel: root.homeModel
            onGridRequested: function(kind) { root.openGrid(kind); }
            onItemActivated: function(kind, publicId, item) { root.openItem(kind, publicId, item); }
        }
    }

    Component {
        id: gridComponent
        CatalogGridScreen {
            gridModel: root.gridModel
            onItemActivated: function(kind, publicId, item) { root.openItem(kind, publicId, item); }
        }
    }

    Component {
        id: detailComponent
        CatalogDetailScreen {
            detailModel: root.detailModel
            onBackRequested: root.pop()
            onNowPlayingRequested: root.openNowPlaying()
            onItemActivated: function(kind, publicId, item) { root.openItem(kind, publicId, item); }
        }
    }

    Component {
        id: searchComponent
        SearchScreen {
            searchModel: root.searchModel
            recent: (root.homeModel?.rows || []).find(row => row.id === "recentlyPlayed")?.items || []
            onItemActivated: function(kind, publicId, item) { root.openItem(kind, publicId, item); }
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
