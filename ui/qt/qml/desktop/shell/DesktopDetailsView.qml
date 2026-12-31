import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

/**
 * The Details tab: the album, artist, song, movie, book, show, episode or issue last selected, or the playing track while
 * nothing is. The item is read when the tab is on screen, and again when the server reports a change.
 * While `editing`, an administrator sees the metadata form of an album, artist or song instead.
 */
Item {
    id: root
    property var client: null
    property var controller: null
    /** DesktopPlaybackState */
    property var playback: null
    property bool isAdmin: false
    property bool editing: false

    /**
     * `album`, `artist`, `song`, `movie`, `audiobook`, `podcastShow`, `podcastEpisode`, `issue`, `book` or empty. Those from
     * `audiobook` on are read and shown by parts of their own.
     */
    property string kind: ""
    property string publicId: ""
    /** The item has been on screen since it was selected, so it is read; its tab may be hidden again. */
    property bool opened: false

    /** `idle`, `loading`, `ready` or `error`. */
    readonly property string status: itemRead.loading ? "loading"
        : (itemRead.errorMessage.length > 0 ? "error" : (itemRead.value !== null ? "ready" : "idle"))
    readonly property alias errorMessage: itemRead.errorMessage
    readonly property var item: itemRead.value || ({})
    readonly property string artworkSource: String(root.item.artworkUrl || root.item.posterUrl || "")

    readonly property alias trackTitle: trackTitle
    readonly property alias trackArtist: trackArtist
    readonly property alias trackAlbum: trackAlbum
    readonly property alias trackSource: trackSource
    readonly property alias trackOutput: trackOutput
    readonly property alias draft: draft
    /** Null while no issue is selected. */
    readonly property Item issueDetails: issueLoader.item
    /** The part for a book, a show or an episode; null while none is selected. */
    readonly property Item spokenDetails: spokenLoader.item
    readonly property var matchDialog: editorLoader.item ? editorLoader.item.matchDialog : null
    readonly property bool editable: root.isAdmin && root.status === "ready" && draft.fields.has(root.kind)

    readonly property bool wanted: root.visible && root.kind.length > 0
    readonly property string title: String(root.item.title || root.item.name || "")
    readonly property var songs: root.item.songs || []
    readonly property string caption: {
        const parts = root.kind === "album" ? [root.item.artistName, root.item.year, root.item.label]
            : root.kind === "artist" ? [root.item.disambiguation]
            : root.kind === "song" ? [root.item.artistName]
            : [root.item.year, root.item.runtime ? root.item.runtime + " min" : ""];
        return parts.filter(part => part).join(" · ");
    }
    readonly property var facts: {
        const brief = { album: ["tracks", "duration", "type", "language"] }[root.kind];
        const known = (root.item.facts || []).filter(fact => !brief || brief.includes(fact.code));
        const albums = root.kind === "artist" && !albumsRead.loading && albumsRead.errorMessage.length === 0
            ? [{ label: "Albums", value: String(albumsRead.total) }] : [];
        return albums.concat(known, root.kind === "movie" ? [] : [{ label: "ID", value: root.publicId }]);
    }
    /** The page of the item; a song's is that of its album. */
    readonly property string path: {
        const albumId = root.kind === "song" ? String(root.item.albumId || "") : "";
        if (albumId.length > 0) return "/music/albums/" + encodeURIComponent(albumId);
        const roots = { album: "/music/albums/", artist: "/music/artists/", song: "/music/songs/", movie: "/movies/" };
        return root.kind.length > 0 ? roots[root.kind] + encodeURIComponent(root.publicId) : "";
    }

    signal navigateRequested(string path)

    onWantedChanged: if (root.wanted) root.opened = true

    function show(kind, publicId) {
        if (root.kind === kind && root.publicId === publicId && root.status !== "error") return;
        root.clear();
        root.publicId = publicId;
        root.kind = kind;
    }

    function clear() {
        root.opened = false;
        draft.leave();
        root.kind = "";
        root.publicId = "";
    }

    /** Announces the item, which the server has changed without a save here. */
    function matched() {
        itemRead.refresh();
        DesktopSelection.saved(root.kind);
    }

    function play(shuffle) {
        player.play({ kind: root.kind, item: root.item, shuffle: shuffle });
    }

    function playTrack(index) {
        player.play({ kind: "album", item: root.item, index: index });
    }

    ClientRead {
        id: itemRead
        client: root.client
        active: root.opened
        name: ({ album: "library.album", artist: "library.artist", song: "library.song", movie: "movies.movie" })[root.kind] || ""
        parameters: root.kind === "movie" ? { movieId: root.publicId } : { publicId: root.publicId }
        held: draft.writing
        onChanged: if (itemRead.value !== null && draft.fields.has(root.kind)) draft.receive(root.kind, root.publicId, itemRead.value)
    }

    ClientRead {
        id: albumsRead
        client: root.client
        active: root.opened
        name: root.kind === "artist" ? "library.albums" : ""
        parameters: ({ artistId: root.publicId, limit: 1 })
    }

    MusicPlayer {
        id: player
        client: root.client
        controller: root.controller
    }

    MetadataDraft {
        id: draft
        client: root.client
        onSaved: (kind, item) => {
            if (kind === root.kind && item.publicId === root.publicId) itemRead.refresh();
            DesktopSelection.saved(kind);
        }
    }

    DesktopScrollArea {
        id: trackArea
        anchors.fill: parent
        visible: root.kind.length === 0
        readable: true
        Accessible.role: Accessible.Grouping
        Accessible.name: "Details of the playing track"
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
            height: DesktopTheme.scaled(28)

            DesktopText {
                anchors.verticalCenter: parent.verticalCenter
                text: ({ podcastShow: "PODCAST", podcastEpisode: "EPISODE" })[root.kind] || root.kind.toUpperCase()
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
                    id: editButton
                    objectName: "contextSelectionEdit"
                    visible: root.editable
                    text: root.editing ? "Done" : "Edit"
                    size: "sm"
                    variant: "ghost"
                    typeRoleOverride: DesktopTheme.text.caption
                    onClicked: root.editing = !root.editing
                }
            }
        }

        Loader {
            id: issueLoader
            anchors.fill: parent
            anchors.topMargin: selectionHeader.height
            active: root.kind === "issue"
            sourceComponent: IssueDetails {
                client: root.client
                issueId: root.publicId
                active: root.opened
                onNavigateRequested: path => root.navigateRequested(path)
            }
        }

        Loader {
            id: spokenLoader
            anchors.fill: parent
            anchors.topMargin: selectionHeader.height
            sourceComponent: ({ audiobook: audiobookDetails, book: bookDetails, podcastShow: showDetails, podcastEpisode: episodeDetails })[root.kind] || null
        }

        Component {
            id: bookDetails

            BookDetails {
                client: root.client
                isAdmin: root.isAdmin
                bookId: root.publicId
                active: root.opened
                onNavigateRequested: path => root.navigateRequested(path)
            }
        }

        Component {
            id: audiobookDetails

            AudiobookDetails {
                client: root.client
                controller: root.controller
                isAdmin: root.isAdmin
                bookId: root.publicId
                active: root.opened
                onNavigateRequested: path => root.navigateRequested(path)
            }
        }

        Component {
            id: showDetails

            PodcastShowDetails {
                client: root.client
                isAdmin: root.isAdmin
                showId: root.publicId
                active: root.opened
                onNavigateRequested: path => root.navigateRequested(path)
            }
        }

        Component {
            id: episodeDetails

            PodcastEpisodeDetails {
                client: root.client
                controller: root.controller
                isAdmin: root.isAdmin
                episodeId: root.publicId
                active: root.opened
                onNavigateRequested: path => root.navigateRequested(path)
            }
        }

        Loader {
            id: editorLoader
            anchors.fill: parent
            anchors.topMargin: selectionHeader.height
            active: root.editable && root.editing
            // The core keeps the edits, as with "Done".
            Keys.onEscapePressed: DesktopKeys.closeForm(editorLoader, () => editButton, () => root.editing = false)
            sourceComponent: MetadataEditor {
                draft: root.draft
                artworkSource: root.artworkSource
                artistName: root.kind === "album" && root.item.artists && root.item.artists.length > 0
                    ? String(root.item.artists[0].name || "") : String(root.item.artistName || "")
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
            onRetryRequested: itemRead.retry()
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
                        heading: true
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
                        size: "sm"
                        variant: "primary"
                        onClicked: root.play(false)
                    }

                    DesktopButton {
                        objectName: "contextSelectionShuffle"
                        visible: root.kind === "album" || root.kind === "artist"
                        text: "Shuffle"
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

                    ArrowGroup {}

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
                            trailingText: modelData.lengthText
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
