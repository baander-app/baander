import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What the member played, grouped by how long ago it was. */
Item {
    id: root
    property var client: null
    property var api: null
    property var controller: null
    property var router: null
    property var auth: null

    readonly property alias read: historyRead
    readonly property alias loadMore: footer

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
        router: root.router
        ready: !historyRead.loading
        visible: !stateView.visible

        Column {
            id: groupColumn
            objectName: "musicBrowseActivity"
            width: parent.width
            spacing: 16

            Repeater {
                model: DesktopRowModel {
                    items: historyRead.rows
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
                            songData: entry.song
                            client: root.client
                            api: root.api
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
