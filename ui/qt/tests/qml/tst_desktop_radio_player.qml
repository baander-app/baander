import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Shell

TestCase {
    id: testCase
    name: "DesktopRadioPlayer"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: apiComponent
        QtObject {
            property var calls: []
            property var answers: ({})
            function record(method, path, body, callback) {
                calls = calls.concat([{ method: method, path: path, body: body }]);
                const data = answers[method + " " + path];
                callback(data !== undefined ? { ok: true, status: 200, data: { data: data } }
                                            : { ok: false, status: 404, error: "Not here" });
            }
            function get(path, callback) { record("GET", path, {}, callback); }
            function getWithQuery(path, query, callback) { record("GET", path, query, callback); }
            function post(path, body, callback) { record("POST", path, body, callback); }
            function put(path, body, callback) { record("PUT", path, body, callback); }
            function posted(path) { return calls.filter(call => call.method === "POST" && call.path === path).map(call => call.body); }
        }
    }

    /** Ends and starts radio as MusicEngine does. */
    Component {
        id: controllerComponent
        QtObject {
            property var playbackSession: null
            property QtObject playbackQueue: QtObject {
                property var queue: [{ title: "Track One", artistName: "ABBA", publicId: "song-1", length: 200 }]
                property int currentIndex: 0
                property var currentTrack: queue[0]
                property string sourceTitle: "Gold"
            }
            property QtObject lyricsModel: QtObject {
                property string songId: ""
                property string state: "idle"
                property var loaded: []
                function load(id) { songId = id; loaded = loaded.concat([id]); state = "ready"; }
                function clear() { songId = ""; state = "idle"; }
            }
            property QtObject musicEngine: QtObject {
                id: engine
                property bool radioActive: false
                property var currentTrack: ({})
                property string state: "idle"
                property string errorMessage: ""
                property real position: 0
                property real duration: 0
                property real volume: 1
                property var streams: []
                /** The engine keeps a start back, as in a party, until `release()`. */
                property bool holds: false
                property var held: null
                /** Addresses that cannot be played. */
                property var broken: []

                function playRadioStream(url, title, stationId, artworkUrl) {
                    if (holds) {
                        held = () => playRadioStream(url, title, stationId, artworkUrl);
                        return true;
                    }
                    streams = streams.concat([url]);
                    radioActive = true;
                    currentTrack = { publicId: "radio:" + stationId, title: title, artistName: "Radio", albumName: "Live radio",
                                     isRadio: true, stationId: stationId, artworkUrl: artworkUrl };
                    state = "loading";
                    if (broken.indexOf(url) < 0) return true;
                    fail();
                    return false;
                }
                function fail() { errorMessage = "The radio stream could not be played."; state = "error"; }
                function stopRadioStream() { leave({}, "idle"); }
                function playMusic() { leave({ publicId: "song-1", title: "Track One", artistName: "ABBA" }, "playing"); }
                function leave(track, next) { radioActive = false; currentTrack = track; state = next; }
                function release() { holds = false; held(); }
                function togglePause() { state = state === "paused" ? "playing" : "paused"; }
            }
        }
    }

    Component { id: shellComponent; DesktopShell { anchors.fill: parent } }

    function station(id, name, urls) {
        return {
            publicId: id, name: name, country: "DK", genres: ["Pop", "Rock", "News"], logo: "https://logo.baander.app/" + id,
            streams: urls.map((url, index) => ({ url: url, format: "mp3", bitrate: 128, reliability: index }))
        };
    }

    readonly property string best: "https://stream.baander.app/best"
    readonly property string spare: "https://stream.baander.app/spare"
    readonly property var radioOne: station("st-1", "Radio One", [spare, best])

    function createShell() {
        const api = createTemporaryObject(apiComponent, testCase, {
            answers: { "POST /api/radio/session/start": {}, "POST /api/radio/session/stop": {} }
        });
        const controller = createTemporaryObject(controllerComponent, testCase);
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, {
            controller: controller, api: api, auth: ({ authenticated: true })
        });
        return { api: api, engine: controller.musicEngine, controller: controller, shell: shell, bar: shell.nowPlayingBar };
    }

    function test_the_station_its_fallback_and_stop_outlive_the_radio_page() {
        const f = createShell();
        f.shell.navigate("/music/radio");
        tryVerify(() => f.shell.routeView.currentScreen && f.shell.routeView.currentScreen.routeName === "music.radio");
        DesktopRadio.play(radioOne);
        compare(f.engine.streams, [best]);
        f.engine.state = "playing";

        f.shell.navigate("/music/genres");
        tryVerify(() => f.shell.routeView.currentScreen.routeName === "music.genres");
        compare(DesktopRadio.stationId, "st-1");
        compare(f.bar.titleText.text, "Radio One");
        compare(f.bar.radioStatus.text, "LIVE");
        verify(f.bar.stopRadioButton.visible);

        f.engine.fail();
        tryCompare(f.engine, "streams", [best, spare]);
        compare(f.bar.radioStatus.text, "Trying stream 2…");
        f.engine.state = "playing";
        compare(f.api.posted("/api/radio/session/start"),
                [{ stationId: "st-1", streamUrl: best }, { stationId: "st-1", streamUrl: spare }]);

        f.bar.stopRadioButton.activate();
        compare(f.engine.radioActive, false);
        compare(DesktopRadio.station, null);
        compare(f.api.posted("/api/radio/session/stop").length, 1);
        verify(!f.bar.stopRadioButton.visible);
        compare(f.bar.titleText.text, "Track One");
    }

    function test_the_bar_shows_the_logo_country_and_genres() {
        const f = createShell();
        DesktopRadio.play(radioOne);
        compare(f.bar.artistText.text, "DK · Pop, Rock");
        compare(f.bar.artworkImage.source, "https://logo.baander.app/st-1");
        compare(f.bar.radioStatus.text, "Connecting…");
        verify(!f.bar.progressSlider.visible);
        verify(!f.bar.nextButton.enabled);
        compare(f.shell.contextPanel.nowPlayingTitle.text, "Radio One");
        // A station has no song whose lyrics could be read.
        wait(0);
        compare(f.controller.lyricsModel.loaded.indexOf("radio:st-1"), -1);
    }

    function test_a_station_without_a_working_stream_stays_until_play_or_stop() {
        const f = createShell();
        f.engine.broken = [best, spare];
        DesktopRadio.play(radioOne);
        tryCompare(DesktopRadio, "state", "failed");
        compare(f.engine.streams, [best, spare]);
        compare(f.bar.radioStatus.text, "Unavailable");
        compare(f.bar.artistText.text, "The radio stream could not be played.");
        compare(f.api.posted("/api/radio/session/start").length, 0);

        f.engine.broken = [];
        f.bar.playPauseButton.activate();
        compare(DesktopRadio.state, "connecting");
        compare(f.engine.streams.length, 3);
        DesktopRadio.stop();
        compare(DesktopRadio.state, "");
        // The server never heard of it.
        compare(f.api.posted("/api/radio/session/stop").length, 0);
    }

    function test_music_that_starts_ends_the_station() {
        const f = createShell();
        DesktopRadio.play(radioOne);
        f.engine.state = "playing";
        f.engine.playMusic();
        compare(DesktopRadio.station, null);
        compare(f.bar.titleText.text, "Track One");
        compare(f.api.posted("/api/radio/session/stop").length, 1);
    }

    function test_a_paused_station_is_reported_once() {
        const f = createShell();
        DesktopRadio.play(radioOne);
        f.engine.state = "playing";
        f.bar.playPauseButton.activate();
        compare(f.bar.radioStatus.text, "Paused");
        f.bar.playPauseButton.activate();
        compare(f.bar.radioStatus.text, "LIVE");
        compare(f.api.posted("/api/radio/session/start").length, 1);
    }

    function test_a_station_without_streams_leaves_the_music_playing() {
        const f = createShell();
        f.engine.playMusic();
        DesktopRadio.play(station("st-2", "Silent", []));
        compare(f.engine.streams.length, 0);
        compare(DesktopRadio.station, null);
        compare(f.shell.toasts.toastModel.get(0).toastText, "Silent has no streams.");
    }

    Component {
        id: sessionComponent
        QtObject {
            property bool remote: true
            property bool playing: true
            property string remoteKind: "song"
            property real position: 12
            property real duration: 200
            property real volume: 0.5
            signal failed(string message)
        }
    }

    function test_a_station_that_waits_for_the_partys_answer_is_not_shown_yet() {
        const f = createShell();
        f.engine.playMusic();
        f.engine.holds = true;
        DesktopRadio.play(radioOne);
        compare(DesktopRadio.stationId, "");
        compare(DesktopRadio.state, "");
        compare(f.bar.titleText.text, "Track One");

        f.engine.release();
        compare(DesktopRadio.stationId, "st-1");
        compare(f.bar.titleText.text, "Radio One");
    }

    function test_a_station_plays_here_while_another_device_plays() {
        const f = createShell();
        f.controller.playbackSession = createTemporaryObject(sessionComponent, testCase);
        verify(f.bar.playbackState.remote);
        DesktopRadio.play(radioOne);
        compare(f.engine.streams, [best]);
        verify(!f.bar.playbackState.remote);
    }
}
