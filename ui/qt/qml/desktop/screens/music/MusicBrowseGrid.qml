import QtQuick
import Baander.Desktop.Components

/** The albums of the library as cards, page after page. */
Item {
    id: root
    property var client: null
    property var api: null
    property var controller: null
    property var router: null
    property var auth: null

    readonly property alias read: albumsRead
    readonly property alias cards: cards
    readonly property alias loadMore: footer
    readonly property alias stateView: stateView

    ClientRead {
        id: albumsRead
        client: root.client
        name: "library.albums"
        parameters: ({ sort: "title", order: "asc", limit: 24 })
    }

    MusicReadState {
        id: stateView
        anchors.fill: parent
        read: albumsRead
        loadingText: "Loading albums…"
        emptyTitle: "No albums found"
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !albumsRead.loading
        visible: !stateView.visible

        Column {
            width: parent.width
            spacing: 16

            Flow {
                objectName: "musicBrowseGrid"
                width: parent.width
                spacing: 16

                Repeater {
                    id: cards
                    model: DesktopRowModel { items: albumsRead.rows }

                    delegate: MusicCatalogCard {
                        kind: "album"
                        item: JSON.parse(model.json)
                        client: root.client
                        api: root.api
                        controller: root.controller
                        router: root.router
                        auth: root.auth
                    }
                }
            }

            MusicLoadMore {
                id: footer
                width: parent.width
                read: albumsRead
            }
        }
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind) { if (kind === "album") albumsRead.refresh(); }
    }
}
