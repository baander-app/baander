import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The music and search part of the TV shell: a NavigationStack over the Music home,
 * A–Z grids, album/artist/playlist/song detail, Search and Now playing. The app shell
 * calls openMusic() and openSearch() from its rail; the models and PlaybackQueue come
 * from the client core, and a future player engine drives PlaybackQueue.
 */
FocusScope {
    id: root
    property var homeModel: null
    property var gridModel: null
    property var detailModel: null
    property var searchModel: null
    property var playbackQueue: null
    property bool autoOpenMusic: true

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

    function openNowPlaying() {
        if (currentScreenName() === "nowPlayingScreen") return;
        stack.push(nowPlayingComponent);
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
            onItemActivated: function(kind, publicId, item) {
                if (kind === "movie" || kind === "series") root.detailRequested(kind, publicId, item);
                else root.openDetail(kind, publicId);
            }
        }
    }

    Component {
        id: gridComponent
        CatalogGridScreen {
            gridModel: root.gridModel
            onItemActivated: function(kind, publicId, item) {
                if (kind === "movie" || kind === "series") root.detailRequested(kind, publicId, item);
                else root.openDetail(kind, publicId);
            }
        }
    }

    Component {
        id: detailComponent
        CatalogDetailScreen {
            detailModel: root.detailModel
            onBackRequested: root.pop()
            onNowPlayingRequested: root.openNowPlaying()
            onItemActivated: function(kind, publicId, item) {
                root.detailRequested(kind, publicId, item);
            }
        }
    }

    Component {
        id: searchComponent
        SearchScreen {
            searchModel: root.searchModel
            onItemActivated: function(kind, publicId, item) {
                if (kind === "movie" || kind === "series") root.detailRequested(kind, publicId, item);
                else root.openDetail(kind, publicId);
            }
        }
    }

    Component {
        id: nowPlayingComponent
        NowPlayingScreen {
            playbackQueue: root.playbackQueue
        }
    }
}
