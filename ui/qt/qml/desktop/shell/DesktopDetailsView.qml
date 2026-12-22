import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

/**
 * The Details tab: the album, artist, song or movie last selected, or the playing track while
 * nothing is. The item is read when the tab is on screen.
 */
Item {
    id: root
    property var api: null
    property var controller: null
    /** DesktopPlaybackState */
    property var playback: null

    /** `album`, `artist`, `song`, `movie` or empty. */
    property string kind: ""
    property string publicId: ""
    /** `idle`, `loading`, `ready` or `error`. */
    property string status: "idle"
    property string errorMessage: ""
    property var item: ({})
    property string artworkSource: ""
    property int albumCount: -1
    property int serial: 0

    readonly property alias trackTitle: trackTitle
    readonly property alias trackArtist: trackArtist
    readonly property alias trackAlbum: trackAlbum
    readonly property alias trackSource: trackSource
    readonly property alias trackOutput: trackOutput

    readonly property bool wanted: root.visible && root.kind.length > 0
    readonly property string title: String(root.item.title || root.item.name || "")
    readonly property var songs: root.kind === "album" && root.item.songs ? helper.arrayOf(root.item.songs) : []
    readonly property string artistNames: helper.arrayOf(root.item.artists).map(artist => String(artist.name || "")).join(", ")
    readonly property string caption: {
        const parts = root.kind === "album" ? [root.artistNames, root.item.year, root.item.label]
            : root.kind === "artist" ? [root.item.disambiguation]
            : root.kind === "song" ? [root.item.artistName]
            : [root.item.year, root.item.runtime ? root.item.runtime + " min" : ""];
        return parts.filter(part => part).join(" · ");
    }
    readonly property var facts: {
        const item = root.item;
        const facts = [];
        const add = (label, value) => { if (value) facts.push({ label: label, value: String(value) }); };
        if (root.kind === "album") {
            add("Tracks", root.songs.length);
            add("Duration", player.formatDuration(root.songs.reduce((sum, song) => sum + (Number(song.length) || 0), 0)));
            add("Type", item.type);
            add("Language", item.language);
        } else if (root.kind === "artist") {
            if (root.albumCount >= 0) add("Albums", String(root.albumCount));
            add("Type", item.type);
            add("Country", item.country);
        } else if (root.kind === "song") {
            add("Album", item.albumName);
            add("Track", item.track);
            add("Duration", player.formatDuration(item.length));
            if (Number(item.bitrate) > 0) add("Bitrate", Math.round(item.bitrate / 1000) + " kbps");
            add("Explicit", item.explicit === true ? "Yes" : "");
            add("Year", item.year);
            add("Available", item.available === false ? "No" : "");
        }
        if (root.kind !== "movie") add("ID", root.publicId);
        return facts;
    }
    /** The page of the item; a song's is that of its album. */
    readonly property string path: {
        const albumId = root.kind === "song" ? String(root.item.albumId || "") : "";
        if (albumId.length > 0) return "/music/albums/" + encodeURIComponent(albumId);
        const roots = { album: "/music/albums/", artist: "/music/artists/", song: "/music/songs/", movie: "/movies/" };
        return root.kind.length > 0 ? roots[root.kind] + encodeURIComponent(root.publicId) : "";
    }

    signal navigateRequested(string path)

    onWantedChanged: root.loadWanted()

    function show(kind, publicId) {
        if (root.kind === kind && root.publicId === publicId && root.status !== "error") return;
        ++root.serial;
        root.status = "idle";
        root.publicId = publicId;
        root.kind = kind;
        root.loadWanted();
    }

    function loadWanted() {
        if (root.wanted && root.status === "idle") root.load();
    }

    function clear() {
        ++root.serial;
        root.kind = "";
        root.publicId = "";
        root.status = "idle";
    }

    function load() {
        const serial = ++root.serial;
        root.status = "loading";
        root.item = ({});
        root.artworkSource = "";
        root.albumCount = -1;
        helper.get(root.resource(root.kind, root.publicId), null, response => {
            if (serial !== root.serial) return;
            if (!helper.ok(response)) {
                root.errorMessage = helper.errorMessage(response, "The details could not be loaded.");
                root.status = "error";
                return;
            }
            root.item = helper.payload(response) || ({});
            root.artworkSource = root.artworkOf(root.item);
            root.status = "ready";
            if (root.kind === "song" && root.item.albumId) {
                helper.get(root.resource("album", root.item.albumId), null, album => {
                    if (serial === root.serial) root.artworkSource = root.artworkOf(helper.payload(album) || ({}));
                });
            } else if (root.kind === "artist") {
                helper.get("/api/albums/", { artistId: root.publicId, limit: 1 }, albums => {
                    if (serial === root.serial && helper.ok(albums)) root.albumCount = Number(helper.meta(albums).total) || 0;
                });
            }
        });
    }

    function resource(kind, publicId) {
        return "/api/" + kind + "s/" + encodeURIComponent(publicId);
    }

    function artworkOf(item) {
        return String((item.coverImage && item.coverImage.url) || item.posterUrl || "");
    }

    function play(shuffle) {
        if (root.kind === "album") actions.playAlbum(shuffle);
        else if (root.kind === "artist") actions.playArtist(shuffle);
        else if (root.kind === "song") actions.playSong();
    }

    function playTrack(index) {
        const extras = {
            artworkUrl: root.artworkSource, albumName: root.title, albumId: root.publicId,
            albumLanguage: String(root.item.language || ""), artistName: root.artistNames
        };
        if (!player.playSongFromList(root.publicId, root.title, root.songs, index, extras)) DesktopToasts.error(player.lastError);
    }

    MusicApi { id: helper; api: root.api }
    MusicPlayer { id: player; controller: root.controller; api: root.api }

    /** Plays the item as the item's right-click menu does. */
    DesktopItemContextMenu {
        id: actions
        api: root.api
        controller: root.controller
        kind: root.kind
        contextItem: root.item
        artworkUrl: root.artworkSource
    }

    component Fact: Column {
        id: fact
        property string label: ""
        property string value: ""
        readonly property string text: fact.value

        width: parent ? parent.width : 0
        spacing: 2

        DesktopText {
            text: fact.label.toUpperCase()
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }
        DesktopText {
            width: parent.width
            text: fact.value.length > 0 ? fact.value : "—"
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.foreground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }

    DesktopScrollArea {
        anchors.fill: parent
        visible: root.kind.length === 0

        Column {
            x: 12
            width: Math.max(0, root.width - 24)
            topPadding: 4
            bottomPadding: 12
            spacing: 12

            Fact { id: trackTitle; objectName: "contextDetailsTitle"; label: "Title"; value: root.playback.title }
            Fact { id: trackArtist; objectName: "contextDetailsArtist"; label: "Artist"; value: root.playback.artist }
            Fact { id: trackAlbum; objectName: "contextDetailsAlbum"; label: "Album"; value: root.playback.album }
            Fact { id: trackSource; objectName: "contextDetailsSource"; label: "Source"; value: root.playback.sourceTitle }
            Fact { id: trackOutput; objectName: "contextDetailsOutputMode"; label: "Output"; value: root.playback.outputModeText }
            Fact {
                label: "Queue"
                value: root.playback.queueCount > 0 && root.playback.currentIndex >= 0
                    ? (root.playback.currentIndex + 1) + " of " + root.playback.queueCount
                    : (root.playback.queueCount + " tracks")
            }
        }
    }

    Item {
        anchors.fill: parent
        visible: root.kind.length > 0

        Item {
            id: selectionHeader
            x: 12
            width: parent.width - 20
            height: 28

            DesktopText {
                anchors.verticalCenter: parent.verticalCenter
                text: root.kind.toUpperCase()
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }

            DesktopButton {
                objectName: "contextSelectionClear"
                anchors.right: parent.right
                visible: root.playback.hasTrack
                text: "Playing track"
                size: "sm"
                variant: "ghost"
                typeRoleOverride: DesktopTheme.text.caption
                onClicked: root.clear()
            }
        }

        DesktopSpinner {
            anchors.centerIn: parent
            visible: root.status === "loading"
            width: 20
            height: 20
        }

        DesktopErrorState {
            objectName: "contextSelectionError"
            anchors.fill: parent
            anchors.margins: 16
            visible: root.status === "error"
            title: "Details unavailable"
            message: root.errorMessage
            onRetryRequested: root.load()
        }

        DesktopScrollArea {
            id: selectionScroll
            anchors.fill: parent
            anchors.topMargin: selectionHeader.height
            visible: root.status === "ready"

            Column {
                id: selection
                x: 12
                width: Math.max(0, root.width - 24)
                topPadding: 4
                bottomPadding: 12
                spacing: 12

                DesktopArtwork {
                    anchors.horizontalCenter: parent.horizontalCenter
                    width: root.kind === "movie" ? 120 : 140
                    height: root.kind === "movie" ? 180 : (root.kind === "artist" ? 96 : 140)
                    radius: DesktopTheme.radius.lg
                    source: root.artworkSource
                    iconName: root.kind === "movie" ? "movies" : (root.kind === "artist" ? "artists" : "music")
                    iconSize: 42
                }

                Column {
                    width: parent.width
                    spacing: 2

                    DesktopText {
                        objectName: "contextSelectionTitle"
                        width: parent.width
                        text: root.title
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                        horizontalAlignment: Text.AlignHCenter
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.caption.length > 0
                        text: root.caption
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        horizontalAlignment: Text.AlignHCenter
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }

                Row {
                    anchors.horizontalCenter: parent.horizontalCenter
                    spacing: 6

                    DesktopButton {
                        objectName: "contextSelectionPlay"
                        visible: root.kind !== "movie"
                        enabled: root.item.available !== false
                        text: "Play"
                        iconName: "play"
                        size: "sm"
                        variant: "primary"
                        onClicked: root.play(false)
                    }

                    DesktopButton {
                        objectName: "contextSelectionShuffle"
                        visible: root.kind === "album" || root.kind === "artist"
                        text: "Shuffle"
                        iconName: "shuffle"
                        size: "sm"
                        onClicked: root.play(true)
                    }

                    DesktopButton {
                        objectName: "contextSelectionOpen"
                        text: root.kind === "song" ? "Open album" : "Open"
                        size: "sm"
                        variant: "outline"
                        onClicked: root.navigateRequested(root.path)
                    }
                }

                DesktopText {
                    objectName: "contextSelectionOverview"
                    width: parent.width
                    visible: text.length > 0
                    text: root.kind === "movie" ? String(root.item.overview || root.item.summary || "") : ""
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.foreground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Column {
                    width: parent.width
                    visible: root.songs.length > 0

                    Repeater {
                        model: root.songs
                        delegate: DesktopListRow {
                            objectName: "contextSelectionTrack-" + index
                            width: selection.width
                            enabled: modelData.available !== false
                            opacity: enabled ? 1 : 0.5
                            title: String(modelData.title || "Unknown")
                            subtitle: enabled ? "" : "Unavailable"
                            iconName: selected ? "play" : ""
                            selected: String(modelData.publicId) === root.playback.trackId
                            trailingText: player.formatDuration(modelData.length)
                            onClicked: root.playTrack(index)
                        }
                    }
                }

                Repeater {
                    model: root.facts
                    delegate: Fact {
                        objectName: "contextSelectionFact-" + modelData.label
                        width: selection.width
                        label: modelData.label
                        value: modelData.value
                    }
                }
            }
        }
    }
}
