import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The recommendations of the server, one row of cards for each album or artist they come from. */
Item {
    id: root
    property var api: null
    property var controller: null
    property var router: null
    property var auth: null

    readonly property alias read: recommendationsRead
    readonly property alias clusterRows: clusterRows
    readonly property var clusters: root.group(recommendationsRead.rows)

    function group(recommendations) {
        const clusters = [];
        for (const item of recommendations) {
            if (!item.source_type || !item.source_id) continue;
            const key = item.source_type + ":" + item.source_id;
            let cluster = clusters.find(other => other.key === key);
            if (!cluster) {
                cluster = { key: key, sourceType: item.source_type, sourceName: item.source_id, items: [] };
                clusters.push(cluster);
            }
            if (item.sourceName) cluster.sourceName = item.sourceName;
            cluster.items.push(item);
        }
        for (const cluster of clusters) cluster.items.sort((a, b) => (a.position || 0) - (b.position || 0));
        return clusters;
    }

    function targetOf(item) {
        const name = String(item.targetTitle || item.target_id);
        return {
            publicId: String(item.target_id || ""),
            title: name,
            name: name,
            artistName: String(item.targetArtistName || ""),
            artists: item.targetArtistName ? [{ name: String(item.targetArtistName) }] : [],
            coverImage: { url: String(item.coverImageUrl || "") }
        };
    }

    DesktopLiveRead {
        id: recommendationsRead
        api: root.api
        path: "/api/recommendations/"
        query: ({ limit: 200 })
        families: ["recommendations"]
        failure: "Could not load recommendations."
        Component.onCompleted: load()
    }

    MusicReadState {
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
        visible: recommendationsRead.rows.length > 0

        Column {
            id: clusterColumn
            objectName: "musicBrowseDiscover"
            width: parent.width
            spacing: 24

            Repeater {
                id: clusterRows
                model: DesktopRowModel {
                    items: root.clusters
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
                        text: (clusterRow.cluster.sourceType === "album" ? "Because you listened to "
                            : (clusterRow.cluster.sourceType === "artist" ? "Similar to " : "")) + clusterRow.cluster.sourceName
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
                            item: root.targetOf(recommendation)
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
