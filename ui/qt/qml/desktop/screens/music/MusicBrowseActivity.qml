import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What the member played, grouped by how long ago it was. */
Item {
    id: root
    property var api: null
    property var controller: null
    property var router: null
    property var auth: null

    readonly property alias read: historyRead
    readonly property alias loadMore: footer
    readonly property var groups: root.group(historyRead.rows)

    /** A play between two pages moves entries to the next one, which then holds some of them again. */
    function group(entries) {
        const seen = new Set();
        const groups = ["Today", "Yesterday", "This Week", "This Month", "Older"].map(label => ({ label: label, items: [] }));
        for (const entry of entries) {
            // The history also holds films.
            if (seen.has(entry.publicId) || entry.movieId) continue;
            seen.add(entry.publicId);
            groups.find(group => group.label === root.period(entry.lastPlayedAt || entry.createdAt)).items.push(entry);
        }
        return groups.filter(group => group.items.length > 0);
    }

    function period(timestamp) {
        const played = new Date(timestamp);
        const now = new Date();
        const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
        const before = days => new Date(today.getFullYear(), today.getMonth(), today.getDate() - days);
        if (played >= today) return "Today";
        if (played >= before(1)) return "Yesterday";
        if (played >= before(today.getDay())) return "This Week";
        if (played >= new Date(now.getFullYear(), now.getMonth(), 1)) return "This Month";
        return "Older";
    }

    function songOf(entry) {
        return {
            publicId: String(entry.songId || ""),
            title: String(entry.songTitle || entry.songId || "Unknown"),
            artistName: String(entry.artistName || ""),
            artistId: String(entry.artistId || ""),
            albumName: String(entry.albumTitle || entry.albumName || ""),
            albumId: String(entry.albumId || ""),
            available: entry.songAvailable !== false && !!entry.songId
        };
    }

    DesktopPagedRead {
        id: historyRead
        api: root.api
        path: "/api/activity/history"
        paging: "offset"
        limit: 50
        families: ["activity"]
        failure: "Could not load your listening activity."
        moreFailure: "Could not load more activity."
        Component.onCompleted: load()
    }

    MusicReadState {
        anchors.fill: parent
        read: historyRead
        loadingText: "Loading activity…"
        emptyTitle: "No listening activity yet"
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !historyRead.loading
        visible: historyRead.rows.length > 0

        Column {
            id: groupColumn
            objectName: "musicBrowseActivity"
            width: parent.width
            spacing: 16

            Repeater {
                model: DesktopRowModel {
                    items: root.groups
                    keyField: "label"
                }

                delegate: Column {
                    id: groupRow
                    readonly property var group: JSON.parse(model.json)
                    width: groupColumn.width
                    spacing: 4

                    DesktopText {
                        text: groupRow.group.label
                        typeRole: DesktopTheme.text.label
                        color: DesktopTheme.color.mutedForeground
                    }

                    Repeater {
                        model: DesktopRowModel { items: groupRow.group.items }

                        delegate: MusicTrackRow {
                            id: row
                            readonly property var entry: JSON.parse(model.json)
                            positionKey: entry.publicId
                            objectName: "musicActivityRow-" + entry.publicId
                            width: groupColumn.width
                            selects: true
                            songData: root.songOf(entry)
                            api: root.api
                            controller: root.controller
                            router: root.router
                            auth: root.auth
                            title: songData.title
                            artworkSource: entry.coverImage && entry.coverImage.url ? String(entry.coverImage.url) : ""
                            subtitle: [songData.artistName, songData.albumName].filter(name => name.length > 0).join(" · ")
                            durationText: DesktopRelativeTime.format(entry.lastPlayedAt || entry.createdAt)
                            detailText: entry.playCount > 0 ? entry.playCount + (entry.playCount === 1 ? " play" : " plays") : ""
                            available: songData.available
                            badgeText: songData.available ? "" : "Unavailable"
                            showDetails: songData.publicId.length > 0
                            onActivated: row.contextMenu.play("song", songData)
                            onDetailsRequested: {
                                root.router.navigate("/music/songs/" + encodeURIComponent(songData.publicId));
                            }
                        }
                    }
                }
            }

            MusicLoadMore {
                id: footer
                width: parent.width
                read: historyRead
            }

            Item { width: 1; height: 8 }
        }
    }

    Connections {
        target: DesktopSelection
        // The entries hold the song's names, which the server fills in.
        function onSaved(kind) { if (kind === "song") historyRead.refresh(); }
    }
}
