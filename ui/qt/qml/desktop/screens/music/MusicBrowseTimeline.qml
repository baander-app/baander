import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Every album of the library by decade and year, newest first. A decade can be collapsed. */
Item {
    id: root
    property var client: null
    property var controller: null
    property var router: null
    property var auth: null

    /** The labels of the collapsed decades. */
    property var collapsed: []

    readonly property alias read: albumsRead
    readonly property alias decadeRows: decadeRows

    function toggle(label) {
        root.collapsed = root.collapsed.indexOf(label) >= 0
            ? root.collapsed.filter(other => other !== label) : root.collapsed.concat([label]);
    }

    ClientRead {
        id: albumsRead
        client: root.client
        name: "library.timeline"
    }

    MusicReadState {
        id: stateView
        anchors.fill: parent
        read: albumsRead
        loadingText: "Loading albums…"
        emptyTitle: "No albums with year information"
    }

    /** Gives every card its height. */
    MusicCatalogCard {
        id: sample
        visible: false
        width: 112
        item: ({ title: "Title", artistName: "Artist" })
    }

    DesktopPageScrollArea {
        id: scroll
        anchors.fill: parent
        router: root.router
        ready: !albumsRead.loading
        visible: !stateView.visible

        Column {
            id: decadeColumn
            objectName: "musicBrowseTimeline"
            width: parent.width
            spacing: 20

            ArrowGroup { page: scroll.flickableItem }

            Repeater {
                id: decadeRows
                model: DesktopRowModel {
                    items: albumsRead.rows
                    keyField: "label"
                }

                delegate: Column {
                    id: decadeRow
                    readonly property var decade: JSON.parse(model.json)
                    readonly property bool open: root.collapsed.indexOf(decade.label) < 0
                    readonly property alias toggleButton: toggleButton
                    width: decadeColumn.width
                    spacing: 12

                    DesktopTextLink {
                        id: toggleButton
                        objectName: "musicTimelineDecade-" + decadeRow.decade.label
                        text: decadeRow.decade.label
                        iconName: decadeRow.open ? "chevron-down" : "chevron-right"
                        Accessible.description: decadeRow.open ? "Expanded" : "Collapsed"
                        onClicked: root.toggle(decadeRow.decade.label)
                    }

                    Repeater {
                        model: DesktopRowModel {
                            items: decadeRow.open ? decadeRow.decade.years : []
                            keyField: "label"
                        }

                        delegate: Column {
                            id: yearRow
                            readonly property var year: JSON.parse(model.json)
                            width: decadeColumn.width
                            spacing: 8

                            DesktopText {
                                text: yearRow.year.label
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            DesktopCardGrid {
                                width: parent.width
                                view: scroll.flickableItem
                                cellWidth: sample.width
                                cellHeight: sample.implicitHeight
                                spacing: 12
                                items: yearRow.year.albums

                                delegate: MusicCatalogCard {
                                    width: sample.width
                                    kind: "album"
                                    item: JSON.parse(model.json)
                                    client: root.client
                                    controller: root.controller
                                    router: root.router
                                    auth: root.auth
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind) { if (kind === "album") albumsRead.refresh(); }
    }
}
