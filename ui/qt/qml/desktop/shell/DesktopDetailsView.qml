import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

/**
 * The Details tab: the album, artist, song or movie last selected, or the playing track while
 * nothing is. The item is read when the tab is on screen, and again when the server reports a change.
 * While `editing`, an administrator sees the metadata form of an album, artist or song instead.
 */
Item {
    id: root
    property var api: null
    property var controller: null
    /** DesktopPlaybackState */
    property var playback: null
    property var live: null
    property bool isAdmin: false
    property bool editing: false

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
    readonly property alias draft: draft
    readonly property var matchDialog: editorLoader.item ? editorLoader.item.matchDialog : null
    readonly property bool editable: root.isAdmin && root.status === "ready" && draft.fields.has(root.kind)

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
        draft.leave();
        root.publicId = publicId;
        root.kind = kind;
        root.loadWanted();
    }

    function loadWanted() {
        if (root.wanted && root.status === "idle") root.load();
    }

    function clear() {
        ++root.serial;
        root.status = "idle";
        draft.leave();
        root.kind = "";
        root.publicId = "";
    }

    function load() {
        const serial = ++root.serial;
        root.status = "loading";
        root.item = ({});
        root.artworkSource = "";
        root.albumCount = -1;
        root.read(response => {
            if (!helper.ok(response)) {
                root.fail(response);
                return;
            }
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

    /** Takes the item from the server and then calls `done(response)`, unless another item is shown by then. */
    function read(done) {
        const serial = root.serial;
        helper.get(root.resource(root.kind, root.publicId), null, response => {
            if (serial !== root.serial) return;
            if (helper.ok(response)) root.take(helper.payload(response) || ({}));
            done(response);
        });
    }

    function take(item) {
        if (liveReload.differs(root.item, item)) root.item = item;
        if (root.kind !== "song") root.artworkSource = root.artworkOf(item);
        if (draft.fields.has(root.kind)) draft.receive(root.kind, root.publicId, item);
    }

    function fail(response) {
        root.errorMessage = helper.errorMessage(response, "The details could not be loaded.");
        root.status = "error";
    }

    /** Reads the shown item again in place. `done` receives false when the answer was not used. */
    function refresh(done) {
        if (root.status !== "ready") {
            done(true);
            return;
        }
        const { serial, kind, publicId } = root;
        const edition = draft.edition;
        helper.get(root.resource(kind, publicId), null, response => {
            if (serial !== root.serial) {
                done(true);
                return;
            }
            const ok = helper.ok(response) && edition === draft.edition;
            if (ok) root.take(helper.payload(response) || ({}));
            else if (liveReload.refused(response)) root.fail(response);
            done(ok || root.status === "error");
        });
    }

    /** Announces the shown item to the pages after the server changed it without a save here. */
    function matched() {
        root.refresh(ok => {
            if (ok && root.status === "ready") DesktopSelection.saved(root.kind, root.item);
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

    MetadataDraft {
        id: draft
        api: root.api
        onSaved: (kind, item) => {
            if (kind === root.kind && item.publicId === root.publicId && root.status === "ready") {
                root.item = Object.assign({}, root.item, item);
                if ("coverImage" in item) root.artworkSource = root.artworkOf(item);
            }
            DesktopSelection.saved(kind, item);
        }
    }

    DesktopLiveReload {
        id: liveReload
        live: root.live
        families: ["catalog"]
        // An idle or loading tab reads the item anyway.
        held: draft.writing || root.status !== "ready"
        reload: root.refresh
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

            DesktopFact { id: trackTitle; objectName: "contextDetailsTitle"; label: "Title"; value: root.playback.title }
            DesktopFact { id: trackArtist; objectName: "contextDetailsArtist"; label: "Artist"; value: root.playback.artist }
            DesktopFact { id: trackAlbum; objectName: "contextDetailsAlbum"; label: "Album"; value: root.playback.album }
            DesktopFact { id: trackSource; objectName: "contextDetailsSource"; label: "Source"; value: root.playback.sourceTitle }
            DesktopFact { id: trackOutput; objectName: "contextDetailsOutputMode"; label: "Output"; value: root.playback.outputModeText }
            DesktopFact {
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

            Row {
                anchors.right: parent.right

                DesktopButton {
                    objectName: "contextSelectionClear"
                    visible: root.playback.hasTrack
                    text: "Playing track"
                    size: "sm"
                    variant: "ghost"
                    typeRoleOverride: DesktopTheme.text.caption
                    onClicked: root.clear()
                }

                DesktopButton {
                    objectName: "contextSelectionEdit"
                    visible: root.editable
                    text: root.editing ? "Done" : "Edit"
                    iconName: root.editing ? "" : "edit"
                    size: "sm"
                    variant: "ghost"
                    typeRoleOverride: DesktopTheme.text.caption
                    onClicked: root.editing = !root.editing
                }
            }
        }

        Loader {
            id: editorLoader
            anchors.fill: parent
            anchors.topMargin: selectionHeader.height
            active: root.editable && root.editing
            sourceComponent: MetadataEditor {
                draft: root.draft
                artworkSource: root.artworkSource
                artistName: root.kind === "album" ? String((helper.arrayOf(root.item.artists)[0] || {}).name || "")
                    : String(root.item.artistName || "")
                onMatched: root.matched()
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
            visible: root.status === "ready" && !editorLoader.active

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
                    delegate: DesktopFact {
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
