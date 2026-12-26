import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What the member played, grouped by how long ago it was. */
Item {
    id: root
    property var client: null
    property var controller: null
    property var router: null
    property var auth: null

    readonly property alias read: historyRead
    readonly property alias loadMore: footer
    readonly property alias selection: selection

    MusicSongSelection {
        id: selection
        items: [].concat(...historyRead.rows.map(group => group.items))
        client: root.client
        controller: root.controller
        auth: root.auth
        songField: "song"
        rowAt: index => {
            for (let i = 0; i < groups.count; ++i) {
                const rows = groups.itemAt(i).rows;
                if (index < rows.count) return rows.itemAt(index);
                index -= rows.count;
            }
            return null;
        }
    }

    ClientRead {
        id: historyRead
        client: root.client
        name: "activity.periods"
        parameters: ({ utcOffset: -new Date().getTimezoneOffset() })
    }

    MusicReadState {
        id: stateView
        anchors.fill: parent
        read: historyRead
        loadingText: "Loading activity…"
        emptyTitle: "No listening activity yet"
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        anchors.bottomMargin: selectionBar.room
        router: root.router
        ready: !historyRead.loading
        visible: !stateView.visible

        Column {
            id: groupColumn
            objectName: "musicBrowseActivity"
            width: parent.width
            spacing: 16

            ArrowGroup {}

            Repeater {
                id: groups
                model: DesktopRowModel {
                    items: historyRead.rows
                    keyField: "label"
                }

                delegate: Column {
                    id: groupRow
                    readonly property var group: JSON.parse(model.json)
                    readonly property alias rows: rows
                    width: groupColumn.width
                    spacing: 4

                    DesktopText {
                        text: groupRow.group.label
                        heading: true
                        typeRole: DesktopTheme.text.label
                        color: DesktopTheme.color.mutedForeground
                    }

                    Repeater {
                        id: rows
                        model: DesktopRowModel { items: groupRow.group.items }

                        delegate: MusicTrackRow {
                            id: row
                            readonly property var entry: JSON.parse(model.json)
                            positionKey: entry.publicId
                            objectName: "musicActivityRow-" + entry.publicId
                            width: groupColumn.width
                            selection: root.selection
                            rowKey: entry.publicId
                            songData: entry.song
                            client: root.client
                            controller: root.controller
                            router: root.router
                            auth: root.auth
                            title: entry.title || "Unknown"
                            artworkSource: songData.artworkUrl
                            subtitle: [songData.artistName, songData.albumName].filter(name => name.length > 0).join(" · ")
                            durationText: DesktopRelativeTime.format(entry.playedAt)
                            detailText: entry.playsText
                            available: songData.available
                            badgeText: songData.available ? "" : "Unavailable"
                            onActivated: row.contextMenu.play("song", songData)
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

    MusicSelectionBar {
        id: selectionBar
        selection: selection
        anchors.bottom: parent.bottom
        width: parent.width
    }

    Connections {
        target: DesktopSelection
        // The entries hold the song's names, which the server fills in.
        function onSaved(kind) { if (kind === "song") historyRead.refresh(); }
    }
}
