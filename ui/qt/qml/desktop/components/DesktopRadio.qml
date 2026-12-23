pragma Singleton
import QtQuick

/**
 * The chosen radio station, for pages and the player bar. The desktop shell assigns the music engine's `radio` as
 * `host`; while there is none, there is no station.
 */
QtObject {
    id: root
    property var host: null

    /** The station as the client core describes it, or null. It stays after its last stream failed. */
    readonly property var station: root.host ? root.host.station : null
    readonly property string stationId: root.station ? String(root.station.publicId || "") : ""
    /** `connecting`, `playing`, `paused` or `failed`; empty without a station. */
    readonly property string state: root.host ? root.host.state : ""
    readonly property string statusText: root.host ? root.host.statusText : ""

    function play(station) {
        root.report(root.host ? root.host.play(station) : "Playback is not available.");
    }

    function stop() {
        if (root.host) root.host.stop();
    }

    /** Stops the station when it is the chosen one and still works, and plays it otherwise. */
    function toggle(station) {
        root.report(root.host ? root.host.toggle(station) : "Playback is not available.");
    }

    function report(error) {
        if (error.length > 0) DesktopToasts.error(error);
    }
}
