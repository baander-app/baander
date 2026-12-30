import QtQuick
import Baander.Theme
import Baander.Components
import Baander.Desktop.Components
import "musicTiles.js" as Tiles

/**
 * The music and search part of the TV shell: a NavigationStack over the start page of the music, its lists, the pages of
 * an album, an artist and a playlist, and Search. The app shell calls openMusic() and openSearch() from its rail; a rail
 * entry can also be passed to handleRailEntry().
 */
FocusScope {
    id: root
    /** The client core's names for the member who listens. */
    property var memberClient: null
    property var playbackQueue: null
    /** The RadioPlayer of the music engine. */
    property var radio: null
    property var nowPlaying: ({})
    property bool autoOpenMusic: true

    readonly property bool musicPlaying: playbackQueue ? playbackQueue.playing === true : false
    /** The song that the player has. */
    readonly property string playingId: root.nowPlaying.kind === "song" ? root.nowPlaying.id || "" : ""
    readonly property bool stationFailed: root.radio !== null && root.radio.state === "failed"

    property alias navigationStack: stack
    property alias currentScreen: stack.currentScreen
    readonly property alias player: player
    readonly property alias noticeText: noticeLabel
    readonly property alias notice: notice

    signal detailRequested(string kind, string publicId, var item)
    /** What was chosen on one of these pages plays. */
    signal nowPlayingRequested()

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

    /** A song, a station and an episode play. What this part has no page for is opened by the shell. */
    function openItem(kind, publicId, item) {
        if (["album", "artist", "playlist"].includes(kind)) stack.push(detailComponent, { kind: kind, publicId: publicId });
        else if (kind === "song") player.play({ kind: "song", item: Object.assign({}, item, { publicId: publicId }) });
        else if (kind === "episode") starts.start(publicId);
        else if (kind === "station") root.playStation(item);
        else root.detailRequested(kind, publicId, item);
    }

    function playStation(station) {
        const refusal = root.radio ? root.radio.play(station) : "";
        if (refusal.length > 0) root.tell(refusal);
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

    onStationFailedChanged: if (root.stationFailed && root.visible) root.tell(root.radio.station.name + " cannot be played now.")

    SpokenStart {
        id: starts
        client: root.memberClient
        onStarted: if (root.visible) root.nowPlayingRequested()
        onRefusalChanged: if (starts.refusal.length > 0) root.tell(starts.refusal)
    }

    TvMusicPlayer {
        id: player
        client: root.memberClient
        queue: root.playbackQueue
        onStarted: {
            notice.text = "";
            // Somebody may have gone on to another part while the songs were read.
            if (root.visible) root.nowPlayingRequested();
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
        readonly property bool waits: player.busy || starts.awaited.length > 0
        readonly property string shownText: !notice.waits || !late.passed ? notice.text : player.busy ? "Loading the songs…" : "Loading…"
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
            running: notice.waits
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
            client: root.memberClient
            playingId: root.radio !== null && root.radio.station ? String(root.radio.station.publicId || "") : ""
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

}
