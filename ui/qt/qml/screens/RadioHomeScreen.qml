import QtQuick
import Baander.Components
import Baander.Desktop.Components

/** The starred stations, and those of each country that the member has chosen. A press on a station plays it. */
StartPage {
    id: root
    objectName: "radioHomeScreen"
    /** The names of the client core for the member who listens. */
    property var client: null
    /** The RadioPlayer of the music engine. */
    property var radio: null

    readonly property var countries: countriesRead.value || ({})
    readonly property var chosen: countriesRead.rows.filter(country => country.subscribed)
    readonly property bool waiting: starred.loading || countriesRead.loading
    property bool settled: false
    /** A list for each of the chosen countries, by its code. */
    property var stations: ({})
    readonly property bool failed: root.radio !== null && root.radio.state === "failed"
    /** Why the pressed station does not play. */
    property string refusal: ""

    /** Which countries are chosen cannot be told, or a list cannot be read. */
    readonly property string readFailure: starred.errorMessage || countriesRead.errorMessage || root.countries.subscriptionsFailure
        || root.chosen.map(country => root.stations[country.code]?.errorMessage || "").find(message => message.length > 0) || ""

    function play(station) {
        root.refusal = root.radio ? root.radio.play(station) : "";
    }

    function refresh() {
        if (root.failed) root.play(root.radio.station);
        else root.refusal = "";
        if (starred.errorMessage.length > 0) starred.retry();
        if (countriesRead.errorMessage.length > 0 || root.countries.subscriptionsFailure) countriesRead.retry();
        for (const country of root.chosen) if (root.stations[country.code]?.errorMessage) root.stations[country.code].retry();
    }

    /** Why a chosen country has no row. */
    function missingText(country) {
        const read = root.stations[country.code];
        if (!read || !read.empty) return "";
        return (root.countries.awaited || []).includes(country.code)
            ? "Your server is fetching the stations of " + country.name + ". They appear here when they are there."
            : "Your server has no stations of " + country.name + ".";
    }

    onWaitingChanged: if (!root.waiting) root.settled = true

    title: "Radio"
    ways: [{ id: "countries", label: "Countries" }]
    emptyWay: "countries"
    playingId: root.radio !== null && root.radio.station ? String(root.radio.station.publicId || "") : ""
    loading: !root.settled || root.rows.length === 0 && root.chosen.some(country => root.stations[country.code]?.loading ?? true)
    errorMessage: root.failed ? root.radio.station.name + " cannot be played now." : root.refusal || root.readFailure
    emptyHeading: root.chosen.length > 0 ? "There are no stations yet" : "Choose a country"
    emptyMessage: root.note || "Your server then fetches its stations."
    rests: root.chosen.reduce((rests, country) => Object.assign(rests, { [country.code]: root.stations[country.code]?.missing.text ?? "" }), {})
    note: root.chosen.map(root.missingText).filter(text => text.length > 0).join("\n")
    rows: !root.settled ? [] : [
        { id: "starred", title: "Starred", shape: "station", items: starred.rows.map(ListeningTiles.station) },
        ...root.chosen.map(country => ({
            id: country.code, title: country.name, shape: "station", items: (root.stations[country.code]?.rows || []).map(ListeningTiles.station)
        }))
    ].filter(row => row.items.length > 0)

    onActivated: function(rowId, index, item) { root.play(item.source); }
    onEndNeared: function(rowId) { root.stations[rowId]?.more(); }
    onRestRequested: function(rowId) { root.stations[rowId]?.missing.readOn(); }
    onRefreshRequested: root.refresh()

    ClientRead {
        id: starred
        client: root.client
        name: "radio.starredStations"
    }

    ClientRead {
        id: countriesRead
        client: root.client
        name: "radio.countries"
    }

    Repeater {
        model: DesktopRowModel {
            items: root.chosen
            keyField: "code"
        }

        ClientRead {
            id: stationsRead
            required property string json
            readonly property string code: JSON.parse(stationsRead.json).code
            readonly property MissingPart missing: MissingPart { reads: [stationsRead] }
            client: root.client
            name: "radio.stations"
            parameters: ({ country: stationsRead.code })
            // After an error the core reads again what is there, and the end may still be near.
            onProgressChanged: if (!stationsRead.loadingMore && stationsRead.moreError.length === 0) root.askForMore(stationsRead.code)
            Component.onCompleted: root.stations = Object.assign({}, root.stations, { [stationsRead.code]: stationsRead })
        }
    }
}
