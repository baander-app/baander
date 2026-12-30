import QtQuick
import Baander.Components

/** What plays: a song with its queue, or a book, an episode or a station, each with the screen of its kind. */
FocusScope {
    id: root
    objectName: "nowPlayingScreen"
    /** The AppController, which steers what plays. */
    property var controller: null
    property var playbackQueue: null
    property var engine: null
    property var nowPlaying: ({})
    property var lyricsModel: null

    readonly property bool besideMusic: root.nowPlaying.kind === "spoken" || root.nowPlaying.kind === "station"
    readonly property alias screen: loader.item

    function focusInitial() {
        loader.item.focusInitial();
    }

    Loader {
        id: loader
        anchors.fill: parent
        focus: true
        sourceComponent: root.besideMusic ? spokenComponent : songComponent
        // The other kind takes the place of the one that had the focus.
        onLoaded: if (root.activeFocus) loader.item.focusInitial()
    }

    Component {
        id: songComponent

        NowPlayingScreen {
            controller: root.controller
            playbackQueue: root.playbackQueue
            engine: root.engine
            nowPlaying: root.nowPlaying
            lyricsModel: root.lyricsModel
        }
    }

    Component {
        id: spokenComponent

        SpokenNowPlayingScreen {
            controller: root.controller
            client: root.controller?.memberClient ?? null
            engine: root.engine
        }
    }
}
