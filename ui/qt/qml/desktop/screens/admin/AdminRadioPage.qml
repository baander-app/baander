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
    readonly property alias total: stationsRead.total
    readonly property var countries: countriesRead.rows
    readonly property bool loading: stationsRead.loading
    readonly property string loadError: stationsRead.errorMessage
    readonly property string countriesError: countriesRead.errorMessage
    property string countryFilter: ""
    property string searchText: ""

    readonly property bool filtersActive: searchText.length > 0 || countryFilter.length > 0
    readonly property alias complete: stationsRead.complete
    readonly property string statsCountries: root.complete
        ? String(new Set(root.stations.map(station => station.country || "")).size) : ""
    readonly property string statsWithLogo: root.complete ? String(root.stations.filter(station => station.logo).length) : ""
    readonly property var countryOptions: [{ label: "All countries", value: "" }]
        .concat(root.countries.map(country => ({ label: country.label, value: country.code })))
    readonly property var stationRows: root.stations.map(station => [
        String(station.name || "—"), station.countryText, station.genreText, station.bitrateText, String(station.streamCount),
        station.lastCheckedAt ? fmt.relative(station.lastCheckedAt) : "—"
    ])

    ClientRead { id: stationsRead; client: root.client; name: "adminRadio.stations" }
    ClientRead { id: countriesRead; client: root.client; name: "adminRadio.countries" }
    OpsFormat { id: fmt }

    Component.onCompleted: {
        const query = root.router && root.router.query ? root.router.query : ({})
        if (query.q) searchField.text = String(query.q)
        if (query.country) root.countryFilter = String(query.country)
        root.loadStations()
    }

    function loadStations() {
        root.searchText = searchField.text.trim()
        stationsRead.parameters = Object.assign({},
            root.countryFilter.length > 0 ? { country: root.countryFilter } : {},
            root.searchText.length > 0 ? { q: root.searchText } : {})
        stationsRead.retry()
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
                    accessibleName: "Country"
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
                onActionActivated: countriesRead.retry()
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
                height: Math.max(180, Math.min(560, fittedHeight))
                accessibleName: "Radio stations"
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
