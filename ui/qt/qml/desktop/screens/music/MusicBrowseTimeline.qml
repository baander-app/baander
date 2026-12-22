import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Every album of the library by decade and year, newest first. A decade can be collapsed. */
Item {
    id: root
    property var api: null
    property var controller: null
    property var router: null
    property var auth: null

    /** The labels of the collapsed decades. */
    property var collapsed: []

    readonly property alias read: albumsRead
    readonly property alias decadeRows: decadeRows
    readonly property var decades: root.group(albumsRead.rows)

    /** `[{ label, years: [{ label, albums }] }]`; albums without a year come last. */
    function group(albums) {
        const years = {};
        const undated = [];
        for (const album of albums) {
            const year = Number(album.year) || 0;
            if (year > 0) (years[year] = years[year] || []).push(album);
            else undated.push(album);
        }
        const result = [];
        for (const year of Object.keys(years).map(Number).sort((a, b) => b - a)) {
            const label = Math.floor(year / 10) * 10 + "s";
            if (result.length === 0 || result[result.length - 1].label !== label) result.push({ label: label, years: [] });
            result[result.length - 1].years.push({ label: String(year), albums: years[year] });
        }
        if (undated.length > 0) result.push({ label: "Unknown", years: [{ label: "Unknown", albums: undated }] });
        return result;
    }

    function toggle(label) {
        root.collapsed = root.collapsed.indexOf(label) >= 0
            ? root.collapsed.filter(other => other !== label) : root.collapsed.concat([label]);
    }

    DesktopPagedRead {
        id: albumsRead
        api: root.api
        path: "/api/albums/"
        query: ({ sort: "year", order: "asc" })
        whole: true
        families: ["catalog"]
        failure: "Could not load albums."
        Component.onCompleted: load()
    }

    MusicReadState {
        anchors.fill: parent
        read: albumsRead
        loadingText: "Loading albums…"
        emptyTitle: "No albums with year information"
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !albumsRead.loading
        visible: albumsRead.rows.length > 0

        Column {
            id: decadeColumn
            objectName: "musicBrowseTimeline"
            width: parent.width
            spacing: 20

            Repeater {
                id: decadeRows
                model: DesktopRowModel {
                    items: root.decades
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

                            Flow {
                                width: parent.width
                                spacing: 12

                                Repeater {
                                    model: DesktopRowModel { items: yearRow.year.albums }

                                    delegate: MusicCatalogCard {
                                        width: 112
                                        kind: "album"
                                        item: JSON.parse(model.json)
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
        }
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind, item) { if (kind === "album") albumsRead.merge(item); }
    }
}
