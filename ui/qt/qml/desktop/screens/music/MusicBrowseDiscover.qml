import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The recommendations of the server, one row of cards for each album or artist they come from. */
Item {
    id: root
    property var client: null
    property var api: null
    property var controller: null
    property var router: null
    property var auth: null

    readonly property alias read: recommendationsRead
    readonly property alias clusterRows: clusterRows

    ClientRead {
        id: recommendationsRead
        client: root.client
        name: "recommendations.bySource"
        parameters: ({ limit: 200 })
    }

    MusicReadState {
        id: stateView
        anchors.fill: parent
        read: recommendationsRead
        loadingText: "Loading recommendations…"
        emptyTitle: "No recommendations yet"
        emptyDescription: "Listen to more music to get personalized suggestions."
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !recommendationsRead.loading
        visible: !stateView.visible

        Column {
            id: clusterColumn
            objectName: "musicBrowseDiscover"
            width: parent.width
            spacing: 24

            Repeater {
                id: clusterRows
                model: DesktopRowModel {
                    items: recommendationsRead.rows
                    keyField: "key"
                }

                delegate: Column {
                    id: clusterRow
                    readonly property var cluster: JSON.parse(model.json)
                    readonly property alias cards: cards
                    width: clusterColumn.width
                    spacing: 8

                    DesktopText {
                        width: parent.width
                        text: clusterRow.cluster.title
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    MusicCardRow {
                        id: cards
                        width: parent.width
                        items: clusterRow.cluster.items
                        keyField: "public_id"
                        delegate: MusicCatalogCard {
                            readonly property var recommendation: JSON.parse(model.json)
                            positionKey: recommendation.public_id
                            width: 138
                            kind: String(recommendation.target_type)
                            item: recommendation.target
                            client: root.client
                            api: root.api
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
