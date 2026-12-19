import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Home page for a media type whose only web surface is the recent-items list read from
 * `/api/user/recent`. The server has no dedicated podcast, concert or ebook endpoints yet.
 */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property string routeName: ""
    property string title: "Media"
    property string subtitle: ""
    property string recentLabel: "Recently Played"
    property string emptyText: "No recent items yet"
    property string iconName: "browse"
    property string mediaType: "music"
    property int limit: 10

    property string state: "loading"
    property string errorMessage: ""
    property var items: []
    property int loadGeneration: 0

    readonly property alias header: header
    readonly property alias loadingSpinner: loadingSpinner
    readonly property alias errorState: errorState
    readonly property alias emptyState: emptyState
    readonly property alias itemsRepeater: itemsRepeater

    function focusInitial() { root.forceActiveFocus(); }

    function responseError(response) {
        if (!response) return "The request failed.";
        if (response.error && String(response.error).length > 0) return String(response.error);
        if (response.errorReason && String(response.errorReason).length > 0) return String(response.errorReason);
        if (response.status) return "The server answered with status " + response.status + ".";
        return "The request failed.";
    }

    function mapItem(item) {
        const title = item.songTitle || item.albumTitle || item.movieTitle || item.title || "Unknown";
        const subtitle = item.artistName || item.directorName || "";
        const cover = item.coverImage && item.coverImage.url ? String(item.coverImage.url) : "";
        const poster = item.posterImage && item.posterImage.url ? String(item.posterImage.url) : "";
        const isMovie = item.movieId !== undefined && item.movieId !== null
            || item.moviePublicId !== undefined && item.moviePublicId !== null
            || (item.movieTitle !== undefined && item.movieTitle !== null);
        return {
            title: String(title),
            subtitle: String(subtitle),
            thumbnailUrl: cover.length > 0 ? cover : poster,
            mediaType: isMovie ? "movies" : "music",
            publicId: isMovie
                ? String(item.moviePublicId || item.publicId || "")
                : String(item.songPublicId || item.publicId || ""),
            lastPlayedAt: item.lastPlayedAt ? String(item.lastPlayedAt) : ""
        };
    }

    function load() {
        if (!root.api) {
            root.state = "error";
            root.errorMessage = "The desktop API bridge is not connected.";
            return;
        }
        root.loadGeneration += 1;
        const generation = root.loadGeneration;
        root.state = "loading";
        root.errorMessage = "";
        const callback = function(response) {
            if (generation !== root.loadGeneration) return;
            if (!response || response.ok !== true) {
                root.state = "error";
                root.errorMessage = root.responseError(response);
                return;
            }
            const payload = response.data;
            const raw = payload && payload.data !== undefined ? payload.data : payload;
            const list = Array.isArray(raw) ? raw : [];
            const mapped = [];
            for (let i = 0; i < list.length; ++i) mapped.push(root.mapItem(list[i] || {}));
            root.items = mapped;
            root.state = "ready";
        };
        if (typeof root.api.getWithQuery === "function") {
            root.api.getWithQuery("/api/user/recent", { limit: root.limit, mediaType: root.mediaType }, callback);
        } else {
            root.api.get("/api/user/recent?limit=" + encodeURIComponent(String(root.limit))
                + "&mediaType=" + encodeURIComponent(root.mediaType), callback);
        }
    }

    function reload() { root.load(); }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        id: scroll
        anchors.fill: parent

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 20

            ExtrasPageHeader {
                id: header
                width: parent.width
                title: root.title
                subtitle: root.subtitle
                iconName: root.iconName
            }

            DesktopSpinner {
                id: loadingSpinner
                visible: root.state === "loading"
                running: root.state === "loading"
                anchors.horizontalCenter: parent.horizontalCenter
            }

            DesktopErrorState {
                id: errorState
                width: parent.width
                height: 220
                visible: root.state === "error"
                title: "Could not load " + root.title.toLowerCase()
                message: root.errorMessage
                onRetryRequested: root.reload()
            }

            DesktopEmptyState {
                id: emptyState
                width: parent.width
                height: 280
                visible: root.state === "ready" && root.items.length === 0
                title: root.emptyText
                description: root.mediaType === "podcasts"
                    ? "Play something from the server's recent items to see it here."
                    : (root.mediaType === "concerts"
                        ? "No concerts have been recorded in your recent activity."
                        : "No ebooks are in your recent activity yet.")
                iconName: root.iconName
            }

            Column {
                width: parent.width
                spacing: 12
                visible: root.state === "ready" && root.items.length > 0

                DesktopText {
                    width: parent.width
                    text: root.recentLabel
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.foreground
                }

                Flow {
                    width: parent.width
                    spacing: 14

                    Repeater {
                        id: itemsRepeater
                        model: root.items

                        delegate: Rectangle {
                            readonly property var itemData: modelData
                            width: 160
                            height: 218
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.width: 1
                            border.color: DesktopTheme.color.border

                            Column {
                                anchors.fill: parent
                                anchors.margins: 10
                                spacing: 8

                                DesktopArtwork {
                                    width: 140
                                    height: 150
                                    source: itemData && itemData.thumbnailUrl ? String(itemData.thumbnailUrl) : ""
                                    iconName: root.iconName
                                    iconSize: 26
                                }

                                DesktopText {
                                    width: parent.width
                                    text: itemData && itemData.title ? String(itemData.title) : "Unknown"
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopText {
                                    width: parent.width
                                    visible: itemData && itemData.subtitle && String(itemData.subtitle).length > 0
                                    text: itemData && itemData.subtitle ? String(itemData.subtitle) : ""
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: 8
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        radius: DesktopTheme.radius.md
        visible: root.activeFocus
        z: 1000
    }

    Component.onCompleted: root.load()
}
