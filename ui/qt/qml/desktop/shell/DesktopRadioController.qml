import QtQuick
import Baander.Desktop.Components

/**
 * Plays a radio station on the music engine, whatever page is open: goes on to the station's next stream when one
 * fails, and tells the server which station the account listens to. `DesktopRadio` hands it to pages and the bar.
 */
QtObject {
    id: root
    property var api: null
    property var controller: null

    /** The station the engine plays; one that waits for an answer, as in a party, is only `chosen`. */
    property var station: null
    property var chosen: null
    property int streamIndex: 0
    property bool failed: false
    /** The stream the server was last told about; empty while no radio session is open there. */
    property string reportedStream: ""

    readonly property var engine: root.controller && root.controller.musicEngine ? root.controller.musicEngine : null
    readonly property string state: {
        if (root.station === null) return "";
        if (root.failed) return "failed";
        return root.engine.state === "playing" || root.engine.state === "paused" ? root.engine.state : "connecting";
    }

    /** The streams that have an address, the most reliable first. */
    function streamsOf(station) {
        const streams = station && Array.isArray(station.streams) ? station.streams : [];
        return streams.filter(stream => stream && stream.url)
            .sort((a, b) => Number(b.reliability || 0) - Number(a.reliability || 0));
    }

    function play(station) {
        if (root.streamsOf(station).length === 0) {
            DesktopToasts.error(station.name + " has no streams.");
            return;
        }
        if (!root.engine) {
            DesktopToasts.error("Playback is not available.");
            return;
        }
        root.chosen = station;
        root.playStream(0);
    }

    function playStream(index) {
        root.streamIndex = index;
        root.failed = false;
        root.engine.playRadioStream(String(root.streamsOf(root.chosen)[index].url), String(root.chosen.name || "Radio"),
                                    String(root.chosen.publicId || ""), String(root.chosen.logo || ""));
    }

    function stop() {
        if (root.station !== null) root.engine.stopRadioStream();
    }

    function tryNextStream() {
        if (root.station === null || root.engine.state !== "error") return;
        if (root.streamIndex + 1 < root.streamsOf(root.station).length) root.playStream(root.streamIndex + 1);
        else root.failed = true;
    }

    /** Playback does not depend on the answers: a session the server missed is corrected by the next station. */
    function report() {
        const url = String(root.streamsOf(root.station)[root.streamIndex].url);
        if (url === root.reportedStream) return;
        root.reportedStream = url;
        root.api.post("/api/radio/session/start", { stationId: root.station.publicId, streamUrl: url }, () => {});
    }

    function leave() {
        root.station = null;
        root.streamIndex = 0;
        root.failed = false;
        if (root.reportedStream.length === 0) return;
        root.reportedStream = "";
        root.api.post("/api/radio/session/stop", {}, () => {});
    }

    property QtObject engineConnection: Connections {
        target: root.engine
        function onCurrentTrackChanged() {
            // Music that starts and a stop from any surface end the radio in the engine.
            if (root.engine.radioActive === true) root.station = root.chosen;
            else if (root.station !== null) root.leave();
        }
        function onStateChanged() {
            if (root.station === null || root.engine.radioActive !== true) return;
            // The engine reports a failure while it is still handling it.
            if (root.engine.state === "error") Qt.callLater(root.tryNextStream);
            else if (root.engine.state === "playing" && root.api) root.report();
        }
    }
}
