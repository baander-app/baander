import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Shell
import "fake_now_playing.js" as FakeNowPlaying

/** What the shell shows of the engine's radio player, whose rules are those of the client core. */
TestCase {
    id: testCase
    name: "DesktopRadioPlayer"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: apiComponent
        QtObject {
            function get(path, callback) { callback({ ok: false, status: 404, error: "Not here" }); }
            function getWithQuery(path, query, callback) { get(path, callback); }
            function post(path, body, callback) { get(path, callback); }
            function put(path, body, callback) { get(path, callback); }
        }
    }

    Component {
        id: controllerComponent
        QtObject {
            readonly property var nowPlaying: FakeNowPlaying.of({ playbackSession: playbackSession, playbackQueue: playbackQueue, musicEngine: musicEngine })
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
                function togglePause() { state = state === "paused" ? "playing" : "paused"; }

                property QtObject radio: QtObject {
                    property var station: null
                    property string state: ""
                    property string statusText: ""
                    property int plays: 0
                    /** Why a station cannot be played, or empty. */
                    property string refusal: ""

                    function play(wanted) {
                        if (refusal.length > 0) return refusal;
                        plays += 1;
                        engine.radioActive = true;
                        engine.currentTrack = { publicId: "radio:" + wanted.publicId, title: wanted.name, artistName: "Radio",
                                                albumName: "Live radio", isRadio: true, stationId: wanted.publicId, artworkUrl: wanted.logo };
                        station = wanted;
                        show("connecting", "Connecting…");
                        return "";
                    }
                    function show(next, text) {
                        state = next;
                        statusText = text;
                        engine.state = next === "failed" ? "error" : (next === "connecting" ? "loading" : next);
                    }
                    function stop() {
                        station = null;
                        show("", "");
                        engine.radioActive = false;
                        engine.currentTrack = {};
                        engine.state = "idle";
                    }
                }
            }
        }
    }

    Component { id: shellComponent; DesktopShell { anchors.fill: parent } }

    readonly property var radioOne: ({
        publicId: "st-1", name: "Radio One", placeText: "DK · Pop, Rock", logo: "https://logo.baander.app/st-1"
    })

    function createShell() {
        const controller = createTemporaryObject(controllerComponent, testCase);
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, {
            controller: controller, auth: ({ authenticated: true })
        });
        return { engine: controller.musicEngine, radio: controller.musicEngine.radio, controller: controller, shell: shell, bar: shell.nowPlayingBar };
    }

    function test_the_station_and_its_stop_outlive_the_radio_page() {
        const f = createShell();
        f.shell.navigate("/music/radio");
        tryVerify(() => f.shell.routeView.currentScreen && f.shell.routeView.currentScreen.routeName === "music.radio");
        DesktopRadio.play(radioOne);
        f.radio.show("playing", "LIVE");

        f.shell.navigate("/music/genres");
        tryVerify(() => f.shell.routeView.currentScreen.routeName === "music.genres");
        compare(DesktopRadio.stationId, "st-1");
        compare(f.bar.titleText.text, "Radio One");
        compare(f.bar.radioStatus.text, "LIVE");
        verify(f.bar.stopRadioButton.visible);

        f.bar.stopRadioButton.activate();
        compare(f.engine.radioActive, false);
        compare(DesktopRadio.station, null);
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

    function test_a_station_that_failed_stays_until_play_or_stop() {
        const f = createShell();
        DesktopRadio.play(radioOne);
        f.engine.errorMessage = "The radio stream could not be played.";
        f.radio.show("failed", "Unavailable");
        compare(DesktopRadio.state, "failed");
        compare(f.bar.radioStatus.text, "Unavailable");
        compare(f.bar.artistText.text, "The radio stream could not be played.");

        f.bar.playPauseButton.activate();
        compare(f.radio.plays, 2);
        compare(DesktopRadio.state, "connecting");
        DesktopRadio.stop();
        compare(DesktopRadio.state, "");
    }

    function test_the_bar_pauses_a_station() {
        const f = createShell();
        DesktopRadio.play(radioOne);
        f.radio.show("playing", "LIVE");
        f.bar.playPauseButton.activate();
        compare(f.engine.state, "paused");
        compare(f.radio.plays, 1);
    }

    function test_a_station_that_cannot_be_played_says_why() {
        const f = createShell();
        f.radio.refusal = "Silent has no streams.";
        DesktopRadio.play({ publicId: "st-2", name: "Silent" });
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

    function test_a_station_plays_here_while_another_device_plays() {
        const f = createShell();
        f.controller.playbackSession = createTemporaryObject(sessionComponent, testCase);
        verify(f.bar.playbackState.remote);
        DesktopRadio.play(radioOne);
        compare(f.radio.plays, 1);
        verify(!f.bar.playbackState.remote);
    }
}
