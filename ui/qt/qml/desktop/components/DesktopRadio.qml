pragma Singleton
import QtQuick

/**
 * The chosen radio station, for pages and the player bar. The desktop shell assigns its `DesktopRadioController` as
 * `host`; while no shell exists there is no station and the calls do nothing.
 */
QtObject {
    id: root
    property var host: null

    /** The station as the server describes it, or null. It stays after its last stream failed. */
    readonly property var station: root.host ? root.host.station : null
    readonly property string stationId: root.idOf(root.station)
    /** `connecting`, `playing`, `paused` or `failed`; empty without a station. */
    readonly property string state: root.host ? root.host.state : ""
    readonly property string statusText: {
        if (root.state === "failed") return "Unavailable";
        if (root.state === "playing") return "LIVE";
        if (root.state === "paused") return "Paused";
        if (root.state !== "connecting") return "";
        return root.host.streamIndex > 0 ? "Trying stream " + (root.host.streamIndex + 1) + "…" : "Connecting…";
    }

    function idOf(station) {
        return station && station.publicId ? String(station.publicId) : "";
    }

    /** Its country and first two genres. */
    function describe(station) {
        const genres = station && Array.isArray(station.genres) ? station.genres.slice(0, 2).join(", ") : "";
        return [station ? station.country : "", genres].filter(text => text).join(" · ");
    }

    function play(station) {
        if (root.host) root.host.play(station);
    }

    function stop() {
        if (root.host) root.host.stop();
    }

    /** Stops the station when it is the chosen one and still works, and plays it otherwise. */
    function toggle(station) {
        if (root.idOf(station) === root.stationId && root.state !== "failed") root.stop();
        else root.play(station);
    }
}
