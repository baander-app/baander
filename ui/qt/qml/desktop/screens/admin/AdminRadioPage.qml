import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import "ops"

OpsPage {
    id: root
    routeName: "admin.radio"
    title: "Radio"
    subtitle: "Station catalog and source management."
    iconName: "admin"
    requiresSuperAdmin: false

    readonly property var stations: stationsRead.rows
    readonly property int total: stationsRead.meta.total !== undefined ? Number(stationsRead.meta.total) : root.stations.length
    readonly property var countries: countriesRead.rows
    readonly property bool loading: stationsRead.loading
    readonly property string loadError: stationsRead.errorMessage
    readonly property string countriesError: countriesRead.errorMessage
    property string countryFilter: ""
    property string searchText: ""

    readonly property bool filtersActive: searchText.length > 0 || countryFilter.length > 0
    readonly property bool complete: root.stations.length >= root.total
    readonly property string statsCountries: {
        if (!root.complete) return ""
        const seen = {}
        const list = root.stations
        for (let i = 0; i < list.length; ++i) seen[String(list[i].country || "")] = true
        return String(Object.keys(seen).length)
    }
    readonly property string statsWithLogo: {
        if (!root.complete) return ""
        let count = 0
        for (let i = 0; i < root.stations.length; ++i) if (root.stations[i].logo) count += 1
        return String(count)
    }
    readonly property var countryOptions: {
        const options = [{ label: "All countries", value: "" }]
        for (let i = 0; i < root.countries.length; ++i) {
            const c = root.countries[i] || ({})
            options.push({ label: (c.name ? String(c.name) + " (" + String(c.code || "") + ")" : String(c.code || "")), value: String(c.code || "") })
        }
        return options
    }
    readonly property var stationRows: {
        const rows = []
        for (let i = 0; i < root.stations.length; ++i) {
            const s = root.stations[i] || ({})
            const genres = Array.isArray(s.genres) ? s.genres.slice(0, 2).join(", ") : ""
            const streams = Array.isArray(s.streams) ? s.streams : []
            const bitrate = streams.length > 0 && streams[0] && streams[0].bitrate ? String(streams[0].bitrate) + "k" : "—"
            rows.push([
                String(s.name || "—"),
                String(s.country || "—"),
                genres.length > 0 ? genres : "—",
                bitrate,
                String(streams.length),
                s.lastCheckedAt ? fmt.relative(s.lastCheckedAt) : "—"
            ])
        }
        return rows
    }

    DesktopLiveRead {
        id: stationsRead
        api: root.effectiveApi
        path: "/api/radio/stations"
        query: ({ limit: 500, offset: 0 })
        families: ["radio"]
    }
    DesktopLiveRead {
        id: countriesRead
        api: root.effectiveApi
        path: "/api/radio/countries"
        families: ["radio"]
    }
    OpsFormat { id: fmt }

    Component.onCompleted: {
        const query = root.router && root.router.query ? root.router.query : ({})
        if (query.q) searchField.text = String(query.q)
        if (query.country) root.countryFilter = String(query.country)
        countriesRead.load()
        root.loadStations()
    }

    function loadStations() {
        root.searchText = searchField.text.trim()
        const query = { limit: 500, offset: 0 }
        if (root.countryFilter.length > 0) query.country = root.countryFilter
        if (root.searchText.length > 0) query.q = root.searchText
        stationsRead.query = query
        stationsRead.load()
    }

    function applyFilters() {
        root.loadStations()
    }

    function clearFilters() {
        searchField.text = ""
        countryField.value = ""
        root.countryFilter = ""
        root.searchText = ""
        root.loadStations()
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            Flow {
                width: parent.width
                spacing: 16
                visible: !root.loading
                OpsStatCard {
                    objectName: "radioStationsStat"
                    width: 180
                    label: "Stations"
                    value: root.loadError.length === 0 ? String(root.total) : "—"
                }
                OpsStatCard {
                    objectName: "radioCountriesStat"
                    visible: root.complete && root.statsCountries.length > 0
                    width: 180
                    label: "Countries"
                    value: root.statsCountries
                }
                OpsStatCard {
                    objectName: "radioWithLogoStat"
                    visible: root.complete && root.statsWithLogo.length > 0
                    width: 180
                    label: "With Logo"
                    value: root.statsWithLogo
                }
            }

            Flow {
                width: parent.width
                spacing: 8

                DesktopTextField {
                    id: searchField
                    objectName: "radioSearchField"
                    width: Math.min(240, parent.width)
                    placeholderText: "Search stations..."
                    onAccepted: root.applyFilters()
                }

                DesktopComboBox {
                    id: countryField
                    objectName: "radioCountryFilter"
                    width: Math.min(220, parent.width)
                    options: root.countryOptions
                    value: root.countryFilter
                    placeholderText: "All countries"
                    onOptionSelected: function(value) {
                        root.countryFilter = value
                        root.loadStations()
                    }
                }

                DesktopButton {
                    objectName: "radioApplyFilters"
                    text: "Search"
                    size: "sm"
                    variant: "secondary"
                    onClicked: root.applyFilters()
                }

                DesktopButton {
                    objectName: "radioClearFilters"
                    text: "Clear"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.clearFilters()
                }
            }

            OpsNotice {
                objectName: "radioCountriesError"
                width: parent.width
                visible: root.countriesError.length > 0
                text: root.countriesError.length > 0 ? "Failed to load country filter: " + root.countriesError : ""
                kind: "warning"
                actionText: "Retry"
                onActionActivated: countriesRead.load()
            }

            Row {
                visible: root.loading
                spacing: 8
                DesktopSpinner { width: 16; height: 16 }
                DesktopText { text: "Loading radio stations..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
            }

            OpsNotice {
                objectName: "radioLoadError"
                width: parent.width
                visible: root.loadError.length > 0
                text: root.loadError.length > 0 ? "Failed to load radio stations: " + root.loadError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: root.loadStations()
            }

            DesktopTable {
                objectName: "radioStationsTable"
                width: parent.width
                visible: !root.loading && root.loadError.length === 0
                height: Math.max(180, Math.min(560, root.stationRows.length * 36 + 40))
                columns: ["Name", "Country", "Genre", "Bitrate", "Streams", "Checked"]
                rows: root.stationRows
                emptyText: root.filtersActive ? "No stations match filters." : "No radio stations configured."
            }

            DesktopText {
                objectName: "radioPartialNote"
                width: parent.width
                visible: !root.loading && root.loadError.length === 0 && root.total > root.stations.length
                text: "Showing the first " + String(root.stations.length) + " of " + String(root.total)
                    + " stations. Filter by country or search to narrow the list."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Item { width: 1; height: 16 }
        }
    }
}
