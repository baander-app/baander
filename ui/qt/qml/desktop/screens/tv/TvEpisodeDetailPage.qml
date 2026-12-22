import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * TV episode detail with play/resume, watched action, intro-segment hint and credits. The watched
 * button and the action menu share the state of one `DesktopVideoMenu`.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "tv.episode"
    property string title: root.displayTitle

    property var episode: null
    property bool loading: false
    property string errorMessage: ""
    property bool notFound: false
    property var credits: []
    property var creditsMeta: ({})
    property bool creditsLoading: false
    property string creditsError: ""
    property int creditsPage: 1
    property var introSegments: []

    readonly property string episodeId: root.param("publicId")
    readonly property bool hasEpisode: root.episode !== null && root.episode !== undefined
    readonly property string seriesPublicId: root.hasEpisode && root.episode.seriesPublicId
        ? String(root.episode.seriesPublicId) : ""
    readonly property string seriesName: root.hasEpisode && root.episode.seriesName
        ? String(root.episode.seriesName) : "TV series"
    readonly property string displayTitle: root.notFound ? "Episode unavailable"
        : (root.hasEpisode && root.episode.name ? String(root.episode.name) : "Episode")
    readonly property var videos: root.hasEpisode && root.episode.videos ? root.episode.videos : []
    readonly property var selectedVideo: root.resolveSelectedVideo()
    readonly property real resumeSeconds: {
        if (!root.selectedVideo) return 0;
        const value = Number(root.selectedVideo.positionSeconds);
        return isFinite(value) && value > 0 ? value : 0;
    }
    readonly property bool resumable: root.resumeSeconds > 0
    readonly property bool isWatched: videoMenu.isWatched
    readonly property real progressFraction: root.hasEpisode && root.episode.progress
        ? Math.max(0, Math.min(1, Number(root.episode.progress))) : 0
    readonly property string metadataText: root.buildMetadata()
    readonly property string overviewText: root.hasEpisode && root.episode.overview
        ? String(root.episode.overview) : ""
    readonly property bool empty: !root.loading && root.errorMessage.length === 0
        && (root.notFound || !root.hasEpisode)
    readonly property string emptyText: root.notFound ? "This episode is unavailable."
        : "Could not load this episode."

    readonly property alias stateView: stateViewItem
    readonly property alias playButton: playButtonItem
    readonly property alias watchedButton: watchedButtonItem
    readonly property alias menu: videoMenu
    readonly property alias image: stillArt
    readonly property alias creditsList: creditsListControl

    focus: false
    activeFocusOnTab: true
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
        if (!root.hasEpisode || root.videos.length === 0) return null;
        const preferred = root.episode.defaultVideoPublicId ? String(root.episode.defaultVideoPublicId) : "";
        for (let i = 0; i < root.videos.length; ++i) {
            if (String(root.videos[i].publicId) === preferred) return root.videos[i];
        }
        return root.videos[0];
    }

    function buildMetadata() {
        if (!root.hasEpisode) return "";
        const parts = [];
        if (root.episode.seasonNumber !== undefined && root.episode.seasonNumber !== null) {
            parts.push("Season " + root.episode.seasonNumber);
        }
        const number = root.episode.episodeNumber !== undefined && root.episode.episodeNumber !== null
            ? root.episode.episodeNumber : root.episode.absoluteNumber;
        if (number !== undefined && number !== null) parts.push("Episode " + number);
        else if (root.episode.airDate) parts.push(String(root.episode.airDate));
        return parts.join(" · ");
    }

    function load() {
        root.episode = null;
        root.notFound = false;
        root.errorMessage = "";
        root.credits = [];
        root.creditsMeta = {};
        root.creditsError = "";
        root.introSegments = [];
        if (!root.api || typeof root.api.get !== "function" || root.episodeId.length === 0) {
            root.loading = false;
            return;
        }
        root.loading = true;
        root.readEpisode(function(response) {
            if (root.hasEpisode) {
                root.loadCredits(1);
                root.loadIntroSegments();
            } else if (response && response.status === 404) {
                root.notFound = true;
            } else {
                root.errorMessage = response && response.error ? String(response.error) : "Failed to load episode.";
            }
            root.loading = false;
        });
    }

    /** Takes over the episode of an answer that carries one; the page keeps the one it has otherwise. */
    function readEpisode(done) {
        root.api.get("/api/tv/episodes/" + root.encode(root.episodeId), function(response) {
            const data = response && response.ok === true && response.data ? response.data.data : null;
            if (data && typeof data === "object") root.episode = data;
            done(response);
        });
    }

    function reload() { root.load(); }

    function loadCredits(page) {
        root.creditsPage = Math.max(1, Number(page) || 1);
        if (!root.api || typeof root.api.getWithQuery !== "function" || root.episodeId.length === 0) {
            root.creditsLoading = false;
            root.creditsError = "";
            return;
        }
        root.creditsLoading = true;
        root.creditsError = "";
        const requested = root.creditsPage;
        root.api.getWithQuery("/api/tv/episodes/" + root.encode(root.episodeId) + "/credits",
                              { page: requested, limit: 50 }, function(response) {
            if (root.creditsPage !== requested) return;
            root.creditsLoading = false;
            if (!response || response.ok !== true) {
                root.creditsError = response && response.error ? String(response.error)
                    : "Unable to load results. Try again.";
                root.credits = [];
                return;
            }
            const body = response.data || {};
            root.credits = Array.isArray(body.data) ? body.data : [];
            root.creditsMeta = body.meta && typeof body.meta === "object" ? body.meta : {};
            root.creditsError = "";
        });
    }

    function loadIntroSegments() {
        const video = root.selectedVideo;
        if (!root.api || typeof root.api.get !== "function" || !video || !video.publicId) {
            root.introSegments = [];
            return;
        }
        root.api.get("/api/tv/episodes/" + root.encode(root.episodeId) + "/videos/"
                     + root.encode(video.publicId) + "/intro-segments", function(response) {
            if (!response || response.ok !== true) {
                root.introSegments = [];
                return;
            }
            const body = response.data || {};
            root.introSegments = Array.isArray(body.data && body.data.segments)
                ? body.data.segments : [];
        });
    }

    function playEpisode() { videoMenu.play(); }

    function toggleWatched() { videoMenu.markWatched(!root.isWatched); }

    function backToSeries() {
        if (root.seriesPublicId.length > 0) {
            root.navigate("/tv/series/" + root.encode(root.seriesPublicId));
        } else {
            root.navigate("/tv/shows");
        }
    }

    function openPerson(publicId) {
        if (!publicId) return;
        root.navigate("/people/" + root.encode(publicId));
    }

    Component.onCompleted: root.load()

    // Closing the player leaves a new position behind.
    Connections {
        target: root.controller
        ignoreUnknownSignals: true
        function onPlayerOpenChanged() {
            if (root.controller.playerOpen !== true && root.hasEpisode) root.readEpisode(function() {});
        }
    }

    DesktopVideoMenu {
        id: videoMenu
        api: root.api
        controller: root.controller
        router: root.router
        auth: root.auth
        kind: "episode"
        item: root.hasEpisode ? Object.assign({}, root.episode, { title: root.displayTitle }) : null
        showOpenDetails: false
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !root.loading && !root.creditsLoading

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 18

            DesktopButton {
                objectName: "episodeBackButton"
                text: root.hasEpisode ? root.seriesName : "TV shows"
                iconName: "chevron-left"
                variant: "link"
                size: "sm"
                onClicked: root.backToSeries()
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.empty
                emptyTitle: "Episode unavailable"
                emptyDescription: root.emptyText
                loadingText: "Loading title…"
                onRetryRequested: root.load()
            }

            Column {
                width: parent.width
                spacing: 18
                visible: root.hasEpisode && !root.loading && root.errorMessage.length === 0

                Item {
                    id: episodeHeaderArea
                    objectName: "episodeHeaderArea"
                    width: parent.width
                    height: episodeHeaderRow.height

                RowLayout {
                    id: episodeHeaderRow
                    width: parent.width
                    spacing: 20

                    Rectangle {
                        Layout.preferredWidth: Math.min(320, Math.max(140, parent.width * 0.45))
                        Layout.preferredHeight: Math.round(Layout.preferredWidth * 9 / 16)
                        Layout.alignment: Qt.AlignTop
                        radius: DesktopTheme.radius.lg
                        color: DesktopTheme.color.muted
                        clip: true

                        DesktopArtwork {
                            id: stillArt
                            anchors.fill: parent
                            source: root.episode && root.episode.stillUrl
                                ? String(root.episode.stillUrl) : ""
                            iconName: "tv"
                            iconSize: 32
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
                            typeRole: DesktopTheme.text.hero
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
                            spacing: 10

                            DesktopButton {
                                id: playButtonItem
                                objectName: "episodePlayButton"
                                text: root.resumable ? "Resume" : "Play"
                                iconName: "play"
                                variant: "primary"
                                size: "md"
                                enabled: videoMenu.playable
                                onClicked: root.playEpisode()
                            }

                            DesktopButton {
                                id: watchedButtonItem
                                objectName: "episodeWatchedButton"
                                text: root.isWatched ? "Mark as unwatched" : "Mark as watched"
                                iconName: root.isWatched ? "close" : "check"
                                variant: "secondary"
                                size: "md"
                                enabled: !videoMenu.busy
                                onClicked: root.toggleWatched()
                            }

                            DesktopButton {
                                objectName: "episodeDownloadButton"
                                visible: videoMenu.download.available
                                text: "Download…"
                                iconName: "download"
                                variant: "secondary"
                                size: "md"
                                onClicked: videoMenu.trigger("download")
                            }

                            DesktopIconButton {
                                id: menuButtonItem
                                objectName: "episodeMenuButton"
                                iconName: "more"
                                tooltip: "Options for " + root.displayTitle
                                variant: "ghost"
                                enabled: !videoMenu.busy
                                onClicked: videoMenu.openAt(menuButtonItem, 0, menuButtonItem.height + 4)
                            }
                        }

                        DesktopText {
                            width: parent.width
                            visible: root.isWatched
                            text: "Watched"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.success
                        }

                        Rectangle {
                            width: Math.min(300, parent.width)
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
                            visible: root.introSegments.length > 0
                            text: "Skip Intro is available during playback."
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopMetadataAttribution {
                            objectName: "episodeAttribution"
                            width: parent.width
                            provider: root.hasEpisode ? String(root.episode.metadataSource || "") : ""
                        }
                    }
                    }

                    MouseArea {
                        id: episodeHeaderContextArea
                        anchors.fill: parent
                        acceptedButtons: Qt.RightButton
                        z: 100
                        onPressed: function(mouse) {
                            if (mouse.button !== Qt.RightButton) return;
                            videoMenu.openAt(episodeHeaderArea, mouse.x, mouse.y);
                            mouse.accepted = true;
                        }
                    }
                }

                DesktopCreditsList {
                    id: creditsListControl
                    width: parent.width
                    credits: root.credits
                    loading: root.creditsLoading
                    errorMessage: root.creditsError
                    meta: root.creditsMeta
                    title: "Credits"
                    onRetryRequested: root.loadCredits(root.creditsPage)
                    onPageRequested: function(page) { root.loadCredits(page); }
                    onPersonRequested: function(publicId) { root.openPerson(publicId); }
                }
            }

            Item { width: 1; height: 24 }
        }
    }
}
