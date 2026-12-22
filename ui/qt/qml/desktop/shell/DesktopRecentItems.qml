import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

/** The sidebar's five items played last in one media type. A row opens its album, song or movie. */
Item {
    id: root
    property var api: null
    property var live: null
    property string media: "music"

    /** Rows `{ title, subtitle, time, artwork, path }`. */
    property var items: []
    /** `loading`, `ready` or `error`. */
    property string status: "loading"
    property int serial: 0

    signal openRequested(string path)

    implicitHeight: column.implicitHeight

    onMediaChanged: root.restart()
    Component.onCompleted: root.restart()

    /** Reads the items again and drops the ones of another media type or account. */
    function restart() {
        root.items = [];
        root.status = "loading";
        root.load();
    }

    /** With `done`, a failed read keeps the items on screen. */
    function load(done) {
        if (!helper.available) return;
        const serial = ++root.serial;
        // The common endpoint leaves out the titles and ids of movies.
        const movies = root.media === "movies";
        const query = movies ? { limit: 5 } : { limit: 5, mediaType: root.media };
        helper.get(movies ? "/api/user/movies/recent" : "/api/user/recent", query, response => {
            const current = serial === root.serial;
            const usable = current && helper.ok(response);
            if (usable) {
                const items = helper.arrayOf(helper.payload(response)).map(movies ? root.movieRow : root.musicRow);
                if (reloader.differs(root.items, items)) root.items = items;
                root.status = "ready";
            } else if (current && root.status === "loading") {
                root.status = "error";
            }
            if (done) done(usable);
        });
    }

    function musicRow(item) {
        const album = String(item.albumPublicId || "");
        const song = String(item.songPublicId || "");
        return {
            title: String(item.songTitle || item.albumTitle || "Unknown"),
            subtitle: String(item.artistName || ""),
            time: root.relativeTime(item.lastPlayedAt),
            artwork: String((item.coverImage && item.coverImage.url) || ""),
            path: album.length > 0 ? "/music/albums/" + encodeURIComponent(album)
                : (song.length > 0 ? "/music/songs/" + encodeURIComponent(song) : "")
        };
    }

    function movieRow(item) {
        return {
            title: String(item.title || "Unknown"),
            subtitle: item.year ? String(item.year) : "",
            time: "",
            artwork: String(item.posterUrl || ""),
            path: "/movies/" + encodeURIComponent(String(item.publicId))
        };
    }

    function relativeTime(iso) {
        const then = iso ? Date.parse(String(iso)) : NaN;
        if (isNaN(then)) return "";
        const minutes = Math.floor((Date.now() - then) / 60000);
        if (minutes < 1) return "just now";
        if (minutes < 60) return minutes + "m ago";
        if (minutes < 24 * 60) return Math.floor(minutes / 60) + "h ago";
        if (minutes < 7 * 24 * 60) return Math.floor(minutes / (24 * 60)) + "d ago";
        return new Date(then).toLocaleDateString(Qt.locale(), Locale.ShortFormat);
    }

    MusicApi { id: helper; api: root.api }

    DesktopLiveReload {
        id: reloader
        live: root.live
        families: ["activity"]
        reload: done => root.load(done)
    }

    Column {
        id: column
        width: root.width
        spacing: 2

        Item {
            width: parent.width
            height: 24

            DesktopText {
                x: 12
                anchors.verticalCenter: parent.verticalCenter
                text: "RECENT"
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }
        }

        DesktopText {
            objectName: "sidebarRecentMessage"
            x: 12
            width: root.width - 24
            visible: root.items.length === 0
            text: root.status === "loading" ? "Loading recent items…"
                : (root.status === "error" ? "Recent items could not be loaded" : "Nothing played yet")
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        Repeater {
            model: root.items
            delegate: FocusScope {
                id: row
                readonly property string title: modelData.title
                readonly property string subtitle: modelData.subtitle
                readonly property string time: modelData.time
                objectName: "sidebarRecent-" + index
                x: 8
                width: root.width - 16
                height: 40
                enabled: modelData.path.length > 0
                activeFocusOnTab: true

                function activate() { root.openRequested(modelData.path); }

                Keys.onReturnPressed: row.activate()
                Keys.onEnterPressed: row.activate()
                Keys.onSpacePressed: row.activate()

                Rectangle {
                    anchors.fill: parent
                    radius: DesktopTheme.radius.md
                    color: rowMouse.containsMouse ? DesktopTheme.color.highlight : "transparent"
                    border.width: row.activeFocus ? DesktopTheme.focus.ringWidth : 0
                    border.color: DesktopTheme.focus.ringColor
                }

                DesktopArtwork {
                    id: thumbnail
                    x: 4
                    anchors.verticalCenter: parent.verticalCenter
                    width: 32
                    height: 32
                    radius: DesktopTheme.radius.sm
                    source: modelData.artwork
                    iconName: root.media === "movies" ? "movies" : "music"
                    iconSize: 14
                }

                Column {
                    anchors.left: thumbnail.right
                    anchors.leftMargin: 8
                    anchors.right: parent.right
                    anchors.rightMargin: 6
                    anchors.verticalCenter: parent.verticalCenter

                    DesktopText {
                        width: parent.width
                        text: row.title
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.sidebarForeground
                    }

                    Item {
                        width: parent.width
                        height: timeLabel.implicitHeight

                        DesktopText {
                            anchors.left: parent.left
                            anchors.right: timeLabel.left
                            anchors.rightMargin: timeLabel.width > 0 ? 6 : 0
                            text: row.subtitle
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopText {
                            id: timeLabel
                            anchors.right: parent.right
                            text: row.time
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }
                    }
                }

                MouseArea {
                    id: rowMouse
                    anchors.fill: parent
                    hoverEnabled: true
                    cursorShape: Qt.PointingHandCursor
                    onClicked: row.activate()
                }
            }
        }
    }
}
