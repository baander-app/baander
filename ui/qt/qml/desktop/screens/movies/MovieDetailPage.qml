import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Movie detail: metadata, versions, play/resume/start over, disc menu, watched and favorite
 * actions, add to collection, genres/franchise links, extras, credits and viewing progress. The
 * watched and Favorites buttons and the action menu share the state of one `DesktopVideoMenu`.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "movies.movie"
    property string title: root.displayTitle

    readonly property alias movie: movieRead.value
    readonly property alias loading: movieRead.loading
    readonly property alias notFound: movieRead.notFound
    readonly property string errorMessage: root.notFound ? "" : movieRead.errorMessage
    property string selectedVideoId: ""
    readonly property alias credits: creditsRead.rows

    readonly property string movieId: root.param("publicId")
    readonly property var videos: root.movie && root.movie.videos ? root.movie.videos : []
    readonly property var selectedVideo: root.resolveSelectedVideo()
    readonly property string unplayableReason: root.selectedVideo ? root.selectedVideo.unavailableText : ""
    readonly property bool unplayable: root.unplayableReason.length > 0
    readonly property var discMenus: root.selectedVideo && root.selectedVideo.discMenus ? root.selectedVideo.discMenus : []
    readonly property bool resumable: root.resumeSeconds > 0
    readonly property real resumeSeconds: {
        if (!root.selectedVideo) return 0;
        const value = Number(root.selectedVideo.positionSeconds);
        return isFinite(value) && value > 0 ? value : 0;
    }
    readonly property string resumeNotice: root.resumable
        ? "Resume from " + root.selectedVideo.positionText : ""
    readonly property bool favorite: videoMenu.favorite
    readonly property bool favoriteKnown: videoMenu.favoriteKnown
    readonly property bool isWatched: videoMenu.isWatched
    readonly property bool hasMovie: root.movie !== null && root.movie !== undefined
    readonly property string displayTitle: root.hasMovie && root.movie.title
        ? String(root.movie.title) : (root.notFound ? "Movie unavailable" : "Movie")
    readonly property string runtimeText: root.hasMovie ? root.movie.runtimeText : ""
    readonly property string metadataText: root.hasMovie ? root.movie.detailLine : ""
    readonly property string overviewText: root.hasMovie
        ? String(root.movie.overview || root.movie.summary || "") : ""
    readonly property string genresText: root.hasMovie ? root.movie.genreLine : ""
    /** The genres with a page to link to. */
    readonly property var movieGenres: (root.movie && root.movie.genres || []).filter(genre => genre && genre.slug && genre.name)
    readonly property var extras: root.movie && root.movie.extras ? root.movie.extras : []
    readonly property real progressFraction: root.hasMovie && root.movie.progress
        ? Math.max(0, Math.min(1, Number(root.movie.progress))) : 0
    readonly property int tmdbCollectionId: root.hasMovie && root.movie.tmdbCollectionId !== undefined
        && root.movie.tmdbCollectionId !== null ? Number(root.movie.tmdbCollectionId) : 0
    readonly property bool canEditMovie: root.auth !== null && root.auth.isAdmin === true
    readonly property bool empty: !root.loading && root.errorMessage.length === 0 && (root.notFound || !root.hasMovie)
    readonly property string emptyText: root.notFound ? "This movie is no longer in your library."
        : "Could not load this movie."

    readonly property alias stateView: stateViewItem
    readonly property alias playButton: playButtonItem
    readonly property alias startOverButton: startOverButtonItem
    readonly property alias discMenuButton: discMenuButtonItem
    readonly property alias discMenuDropdown: discMenuDropdownItem
    readonly property alias watchedButton: watchedButtonItem
    readonly property alias favoriteButton: favoriteButtonItem
    readonly property alias addToCollectionButton: addToCollectionButtonItem
    readonly property alias editButton: editButtonItem
    readonly property alias editDialog: editDialogItem
    readonly property alias versionCombo: versionComboItem
    readonly property alias menu: videoMenu
    readonly property alias details: detailsSection
    readonly property alias extrasRow: extrasRowItem
    readonly property alias creditsList: creditsListControl
    readonly property alias addDialog: addDialogItem

    focus: false
    anchors.fill: parent

    function param(name) {
        if (!root.params || root.params[name] === undefined) return "";
        return String(root.params[name]);
    }

    function focusInitial() { root.forceActiveFocus(); }

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

    function navigate(path) {
        if (root.router && typeof root.router.navigate === "function") root.router.navigate(path);
    }

    function resolveSelectedVideo() {
        const byId = id => root.videos.find(video => video.publicId === id) || null;
        return byId(root.selectedVideoId) || (root.hasMovie ? byId(root.movie.playsVideoId) : null);
    }

    function playSelected() { videoMenu.play(); }

    function startOver() { videoMenu.playFrom(0); }

    function openDiscMenu(index) {
        const video = root.selectedVideo;
        const disc = root.discMenus[index];
        if (!video || !disc) return;
        if (!root.controller || typeof root.controller.openDiscMenu !== "function") {
            DesktopToasts.error("Playback is unavailable.");
            return;
        }
        root.controller.openDiscMenu({
            titleKind: "movie",
            titleId: root.movieId,
            videoId: String(video.publicId),
            title: root.displayTitle,
            positionSeconds: root.resumeSeconds,
            discVideoId: String(disc.videoId),
            format: String(disc.format),
            // The menu can start a title the movie lists as an extra, which has its own progress.
            extras: root.extras
                .filter(extra => extra && extra.videoPublicId && extra.placementPublicId)
                .map(extra => ({ videoId: String(extra.videoPublicId), titleId: String(extra.placementPublicId) }))
        });
    }

    function toggleWatched() { videoMenu.markWatched(!root.isWatched); }

    function toggleFavorite() { videoMenu.setFavorite(!root.favorite); }

    function openAddDialog() {
        if (!root.hasMovie) return;
        root.addDialog.openFor(root.movieId, root.displayTitle);
    }

    function openEditDialog() {
        if (!root.hasMovie || !root.canEditMovie) return;
        root.editDialog.openFor(root.movie);
    }

    function openGenre(genre) {
        if (!genre) return;
        root.navigate("/movies/browse?genre=" + root.encode(genre.slug));
    }

    function openFranchise() {
        if (root.tmdbCollectionId <= 0) return;
        root.navigate("/movies/franchises/" + root.tmdbCollectionId);
    }

    function openPerson(publicId) {
        if (!publicId) return;
        root.navigate("/people/" + root.encode(publicId));
    }

    function versionOptions() {
        return root.videos.filter(video => video.publicId).map(video => ({ value: video.publicId, label: video.label }));
    }

    ClientRead {
        id: movieRead
        client: root.client
        name: "movies.movie"
        parameters: ({ movieId: root.movieId })
        held: videoMenu.busy || editDialogItem.saving || editDialogItem.artworkBusy
        onChanged: {
            if (root.videos.some(video => String(video.publicId) === root.selectedVideoId)) return;
            root.selectedVideoId = root.selectedVideo ? String(root.selectedVideo.publicId) : "";
        }
    }

    ClientRead {
        id: creditsRead
        client: root.client
        name: "movies.credits"
        parameters: ({ movieId: root.movieId })
    }

    Connections {
        target: root.controller
        ignoreUnknownSignals: true
        function onPlayerOpenChanged() { if (root.controller.playerOpen !== true) movieRead.playerClosed(); }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !movieRead.loading && !creditsRead.loading

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 18

            RowLayout {
                width: parent.width
                spacing: 10

                DesktopButton {
                    objectName: "movieBackButton"
                    Layout.alignment: Qt.AlignVCenter
                    text: "Back"
                    iconName: "chevron-left"
                    variant: "ghost"
                    size: "sm"
                    onClicked: {
                        if (root.router && typeof root.router.canGoBack === "boolean" && root.router.canGoBack
                                && typeof root.router.back === "function") root.router.back();
                        else root.navigate("/movies/browse");
                    }
                }

                DesktopText {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    Layout.alignment: Qt.AlignVCenter
                    text: root.displayTitle
                    typeRole: DesktopTheme.text.hero
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.empty
                emptyTitle: root.notFound ? "Movie unavailable" : "Movie"
                emptyDescription: root.emptyText
                loadingText: "Loading movie…"
                onRetryRequested: {
                    movieRead.retry();
                    creditsRead.retry();
                }
            }

            Column {
                width: parent.width
                spacing: 18
                visible: root.hasMovie && !root.loading && root.errorMessage.length === 0

                Flow {
                    width: parent.width
                    spacing: 8

                    DesktopButton {
                        id: playButtonItem
                        objectName: "moviePlayButton"
                        text: root.resumable ? "Resume" : "Play"
                        iconName: "play"
                        variant: "primary"
                        size: "md"
                        enabled: videoMenu.playable
                        onClicked: root.playSelected()
                    }

                    DesktopButton {
                        id: startOverButtonItem
                        objectName: "movieStartOverButton"
                        text: "Start Over"
                        variant: "secondary"
                        size: "md"
                        visible: root.resumable
                        enabled: videoMenu.playable
                        onClicked: root.startOver()
                    }

                    DesktopButton {
                        id: discMenuButtonItem
                        objectName: "movieDiscMenuButton"
                        text: "Disc menu"
                        iconName: "disc"
                        variant: "outline"
                        size: "md"
                        visible: root.discMenus.length === 1
                        onClicked: root.openDiscMenu(0)
                    }

                    DesktopDropdown {
                        id: discMenuDropdownItem
                        objectName: "movieDiscMenuDropdown"
                        label: "Disc menu"
                        // Disc names are file names, often long.
                        menuWidth: 360
                        iconName: "disc"
                        variant: "outline"
                        visible: root.discMenus.length > 1
                        model: root.discMenus.map((disc, index) => ({ id: String(index), label: String(disc.name) }))
                        onTriggered: id => root.openDiscMenu(Number(id))
                    }

                    DesktopComboBox {
                        id: versionComboItem
                        objectName: "movieVersionCombo"
                        accessibleName: "Version"
                        visible: root.videos.length > 1
                        width: 190
                        options: root.versionOptions()
                        value: root.selectedVideoId
                        onOptionSelected: function(value) { root.selectedVideoId = value; }
                    }

                    DesktopButton {
                        id: watchedButtonItem
                        objectName: "movieWatchedButton"
                        text: root.isWatched ? "Mark as unwatched" : "Mark as watched"
                        iconName: root.isWatched ? "close" : "check"
                        variant: "secondary"
                        size: "md"
                        enabled: !videoMenu.busy
                        onClicked: root.toggleWatched()
                    }

                    DesktopButton {
                        id: favoriteButtonItem
                        objectName: "movieFavoriteButton"
                        text: root.favorite ? "Remove from Favorites" : "Add to Favorites"
                        iconName: "favorites"
                        variant: "secondary"
                        size: "md"
                        enabled: !videoMenu.busy
                        onClicked: root.toggleFavorite()
                    }

                    DesktopButton {
                        id: addToCollectionButtonItem
                        objectName: "movieAddToCollectionButton"
                        text: "Add to collection"
                        iconName: "plus"
                        variant: "secondary"
                        size: "md"
                        onClicked: root.openAddDialog()
                    }

                    DesktopButton {
                        objectName: "movieDownloadButton"
                        visible: videoMenu.download.available
                        text: "Download…"
                        iconName: "download"
                        variant: "secondary"
                        size: "md"
                        onClicked: videoMenu.trigger("download")
                    }

                    DesktopButton {
                        id: editButtonItem
                        objectName: "movieEditButton"
                        visible: root.canEditMovie
                        text: "Edit metadata"
                        iconName: "edit"
                        variant: "secondary"
                        size: "md"
                        onClicked: root.openEditDialog()
                    }

                    DesktopIconButton {
                        id: menuButtonItem
                        objectName: "movieMenuButton"
                        iconName: "more"
                        tooltip: "Options for " + root.displayTitle
                        variant: "ghost"
                        enabled: !videoMenu.busy
                        onClicked: videoMenu.openAt(menuButtonItem, 0, menuButtonItem.height + 4)
                    }
                }

                Rectangle {
                    width: parent.width
                    height: 220
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.muted
                    clip: true

                    DesktopArtwork {
                        anchors.fill: parent
                        source: root.movie && (root.movie.backdropUrl || root.movie.posterUrl)
                            ? String(root.movie.backdropUrl || root.movie.posterUrl) : ""
                        iconName: "movies"
                        iconSize: 42
                    }
                }

                Item {
                    id: movieHeaderArea
                    objectName: "movieHeaderArea"
                    width: parent.width
                    height: movieInfoRow.height

                    Keys.onPressed: event => {
                        if (!DesktopKeys.opensMenu(event)) return;
                        videoMenu.openAt(movieHeaderArea, movieHeaderArea.width / 2, movieHeaderArea.height / 2);
                        event.accepted = true;
                    }

                    MouseArea {
                        anchors.fill: parent
                        acceptedButtons: Qt.RightButton
                        onPressed: function(mouse) { videoMenu.openAt(movieHeaderArea, mouse.x, mouse.y); }
                    }

                    RowLayout {
                        id: movieInfoRow
                        width: parent.width
                        spacing: 22

                        readonly property real posterWidth: Math.min(200, Math.max(120, width * 0.3))

                        Rectangle {
                            Layout.preferredWidth: movieInfoRow.posterWidth
                            Layout.preferredHeight: movieInfoRow.posterWidth * 1.5
                            Layout.alignment: Qt.AlignTop
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.muted
                            clip: true

                            DesktopArtwork {
                                anchors.fill: parent
                                source: root.movie && root.movie.posterUrl ? String(root.movie.posterUrl) : ""
                                iconName: "movies"
                                iconSize: 38
                            }
                        }

                        Column {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 0
                            Layout.alignment: Qt.AlignTop
                            spacing: 10

                            DesktopText {
                                width: parent.width
                                text: root.displayTitle
                                typeRole: DesktopTheme.text.title
                                color: DesktopTheme.color.foreground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            DesktopText {
                                width: parent.width
                                visible: text.length > 0
                                text: root.metadataText
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }

                            DesktopText {
                                objectName: "movieTagline"
                                width: parent.width
                                visible: root.hasMovie && !!root.movie.tagline
                                text: visible ? "“" + root.movie.tagline + "”" : ""
                                typeRole: DesktopTheme.text.body
                                font.italic: true
                                color: DesktopTheme.color.mutedForeground
                                fit: "wrap"
                            }

                            DesktopText {
                                width: parent.width
                                visible: root.isWatched
                                text: "Watched"
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.success
                            }

                            Rectangle {
                                width: Math.min(320, parent.width)
                                height: 6
                                radius: 3
                                visible: !root.isWatched && root.progressFraction > 0
                                color: DesktopTheme.color.muted

                                Rectangle {
                                    width: parent.width * root.progressFraction
                                    height: parent.height
                                    radius: 3
                                    color: DesktopTheme.color.primary
                                }
                            }

                            DesktopText {
                                width: parent.width
                                visible: root.resumeNotice.length > 0
                                text: root.resumeNotice
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }

                            DesktopText {
                                width: parent.width
                                visible: root.unplayable
                                text: root.unplayableReason
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.warning
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            DesktopText {
                                width: parent.width
                                text: root.overviewText
                                visible: text.length > 0
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.cardForeground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            Flow {
                                width: parent.width
                                spacing: 16

                                DesktopTextLink {
                                    objectName: "movieFranchiseLink"
                                    visible: root.tmdbCollectionId > 0
                                    text: root.movie && root.movie.collectionName
                                        ? String(root.movie.collectionName) : "View franchise"
                                    onClicked: root.openFranchise()
                                }

                                Repeater {
                                    model: DesktopRowModel { items: root.movieGenres; keyField: "slug" }
                                    delegate: DesktopTextLink {
                                        readonly property var genre: JSON.parse(model.json)
                                        text: String(genre.name)
                                        onClicked: root.openGenre(genre)
                                    }
                                }
                            }

                            DesktopMetadataAttribution {
                                objectName: "movieAttribution"
                                width: parent.width
                                provider: root.hasMovie ? String(root.movie.metadataSource || "") : ""
                            }
                        }
                    }
                }

                MovieDetailsSection {
                    id: detailsSection
                    width: parent.width
                    movie: root.movie
                    runtimeText: root.runtimeText
                    versions: root.videos
                }

                DesktopExtrasRow {
                    id: extrasRowItem
                    width: parent.width
                    client: root.client
                    extras: root.extras
                    ownerTitle: root.displayTitle
                    onPlayRequested: function(extra) { root.controller.playViewingItem(extra); }
                }

                DesktopCreditsList {
                    id: creditsListControl
                    width: parent.width
                    read: creditsRead
                    onPersonRequested: function(publicId) { root.openPerson(publicId); }
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    DesktopVideoMenu {
        id: videoMenu
        client: root.client
        controller: root.controller
        router: root.router
        // The id is known before the movie, and the favorite state is read by it.
        item: root.movie || ({ publicId: root.movieId })
        videoId: root.selectedVideoId
        showOpenDetails: false
        showsFavorite: true
        onChanged: movieRead.refresh()
        onAddToCollectionRequested: root.openAddDialog()
    }

    DesktopAddToCollectionDialog {
        id: addDialogItem
        client: root.client
        onCreateCollectionRequested: root.navigate("/movies/collections")
    }

    DesktopMovieEditDialog {
        id: editDialogItem
        client: root.client
        movie: root.movie
        onMovieUpdated: movieRead.refresh()
        onSaved: movieRead.refresh()
    }
}
