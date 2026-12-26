import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test
import "fake_now_playing.js" as FakeNowPlaying

TestCase {
    id: testCase
    name: "DesktopEqualizerLyricsOverlay"
    when: windowShown
    width: 1440
    height: 900

    property int closeRequests: 0

    Component {
        id: fakeControllerComponent
        QtObject {
            property QtObject musicEngine: QtObject {
                property string state: "playing"
                property string errorMessage: ""
                property real position: 20
                property real duration: 240
                property bool paused: false
                property real volume: 0.8
                property int currentIndex: 0
                property var currentTrack: ({ title: "Track", artistName: "Artist", albumName: "Album", publicId: "song-1", length: 240 })
                property string outputMode: "processed"
                property bool bitPerfect: false
                property string filterGraph: ""
                property real normalizationGainDb: 0
                property var unavailableSettings: []
                property bool crossfadeActive: false
                property real crossfadeProgress: 0
                property int toggleCount: 0
                property int previousCount: 0
                property int nextCount: 0
                property int seekCount: 0
                property real lastSeek: -1
                function refreshPreferences() {}
                function togglePause() { toggleCount += 1; paused = !paused }
                function previous() { previousCount += 1 }
                function next() { nextCount += 1 }
                function seek(seconds) { seekCount += 1; lastSeek = seconds; position = seconds }
                function setVolume(value) { volume = value }
            }
            property QtObject playbackQueue: QtObject {
                property var queue: [{ title: "Track", artistName: "Artist", albumName: "Album", publicId: "song-1", length: 240 }]
                property int currentIndex: 0
                property var currentTrack: queue[0]
                property string currentTitle: "Track"
                property string currentSubtitle: "Artist"
                property bool playing: true
                function togglePlaying() { playing = !playing }
                function seek(seconds) {}
                function previous() {}
                function next() {}
            }
            property QtObject lyricsModel: QtObject {
                property string songId: ""
                property string state: "ready"
                property string errorMessage: ""
                property var lines: [{ timestamp: 0, content: "First line" }, { timestamp: 20, content: "Second line" }]
                property string plainLyrics: ""
                property bool instrumental: false
                property int currentLine: 1
                property int position: 20
                property int loadCount: 0
                property int reloadCount: 0
                property int lineIndex: 1
                function load(id) { songId = id; loadCount += 1 }
                function setPosition(value) { position = value }
                function lineIndexForPosition(value) { return lineIndex }
                function reload() { reloadCount += 1 }
            }
            readonly property var nowPlaying: FakeNowPlaying.of({ playbackQueue: playbackQueue, musicEngine: musicEngine })
            property bool playerOpen: false
        }
    }

    Component {
        id: overlayComponent
        DesktopLyricsOverlay {
            anchors.fill: parent
            onCloseRequested: testCase.closeRequests += 1
        }
    }

    Component {
        id: shellComponent
        DesktopShell {
            anchors.fill: parent
        }
    }

    Component { id: clientComponent; ScriptedClient {} }

    /** A client whose account has nothing saved. */
    function createClient() {
        return createTemporaryObject(clientComponent, testCase, { server: {
            request: (method, path, body, query, callback) => callback({ ok: true, status: 204, data: null })
        } });
    }

    /** Around a page or a layer the shell scrolls by key. */
    Component {
        id: shellKeys
        FocusScope {
            id: keys
            anchors.fill: parent
            Keys.onPressed: event => event.accepted = DesktopKeys.scrolls(event, keys)
        }
    }

    function test_fullscreen_lyrics_overlay_synced_plain_states_and_transport() {
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const overlay = createTemporaryObject(overlayComponent, createTemporaryObject(shellKeys, testCase.Window.window.contentItem), {
            controller: controller, client: createClient()
        });
        wait(0);
        wait(0);
        verify(overlay !== null);
        compare(overlay.titleText.text, "Track");
        compare(overlay.artistText.text, "Artist");
        compare(overlay.albumText.text, "Album");
        compare(overlay.lyricsList.count, 2);
        compare(overlay.effectivePlayback.activeLyricIndex, 1);
        verify(overlay.lyricsList.visible);
        compare(overlay.errorState.visible, false);
        compare(overlay.emptyState.visible, false);

        // Clickable timed lines seek the engine.
        overlay.seekToLine(0);
        compare(controller.musicEngine.seekCount, 1);
        compare(controller.musicEngine.lastSeek, 0);
        overlay.seekToLine(1);
        compare(controller.musicEngine.lastSeek, 20);

        // Transport controls and progress.
        compare(overlay.positionLabel.text, "0:20");
        compare(overlay.durationLabel.text, "4:00");
        compare(overlay.progressSlider.to, 240);
        overlay.playPauseButton.activate();
        compare(controller.musicEngine.toggleCount, 1);
        overlay.nextButton.activate();
        compare(controller.musicEngine.nextCount, 1);
        overlay.previousButton.activate();
        compare(controller.musicEngine.previousCount, 1);
        overlay.effectivePlayback.seekTo(50);
        compare(controller.musicEngine.lastSeek, 50);

        // Visualizer modes are selectable, also without an analysis.
        compare(overlay.visualizer.liveAudioAnalysisAvailable, false);
        compare(overlay.modeRepeater.count, 7);
        overlay.modeRepeater.itemAt(4).activate();
        wait(0);
        compare(overlay.effectiveModel.visualizerMode, "circular");
        compare(overlay.visualizer.activeMode, "circular");

        // Loading, error/retry, plain lyrics and empty states.
        controller.lyricsModel.state = "loading";
        wait(0);
        compare(overlay.loadingState.visible, true);
        compare(overlay.errorState.visible, false);
        compare(overlay.emptyState.visible, false);

        controller.lyricsModel.state = "error";
        controller.lyricsModel.errorMessage = "Lyrics service unavailable";
        wait(0);
        compare(overlay.errorState.visible, true);
        compare(overlay.lyricsList.visible, false);
        overlay.errorState.retryButton.activate();
        compare(controller.lyricsModel.reloadCount, 1);

        controller.lyricsModel.state = "ready";
        controller.lyricsModel.lines = [];
        controller.lyricsModel.plainLyrics = "";
        wait(0);
        compare(overlay.emptyState.visible, true);
        compare(overlay.emptyState.titleText.text, "No lyrics available");

        controller.lyricsModel.instrumental = true;
        wait(0);
        compare(overlay.emptyState.titleText.text, "Instrumental");

        controller.lyricsModel.instrumental = false;
        controller.lyricsModel.plainLyrics = "Plain lyric line one\nPlain lyric line two";
        wait(0);
        compare(overlay.emptyState.visible, false);
        compare(overlay.lyricsScroll.visible, true);

        // More lines than fit are a Tab stop that the arrow keys scroll.
        controller.lyricsModel.plainLyrics = Array(100).fill("Plain lyric line").join("\n");
        tryCompare(overlay.lyricsScroll, "activeFocusOnTab", true);
        overlay.lyricsScroll.forceActiveFocus();
        keyClick(Qt.Key_Down);
        verify(overlay.lyricsScroll.flickableItem.contentY > 0);

        overlay.closeButton.activate();
        compare(testCase.closeRequests, 1);
    }

    function luminance(color) {
        const linear = part => part <= 0.04045 ? part / 12.92 : Math.pow((part + 0.055) / 1.055, 2.4);
        return 0.2126 * linear(color.r) + 0.7152 * linear(color.g) + 0.0722 * linear(color.b);
    }

    function test_lines_that_are_not_sung_can_be_read_over_the_visualizer_in_every_theme() {
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const overlay = createTemporaryObject(overlayComponent, testCase.Window.window.contentItem, {
            controller: controller, client: createClient()
        });
        tryVerify(() => findChild(overlay, "lyricsFullscreenLine-0") !== null);
        const line = findChild(overlay, "lyricsFullscreenLine-0");
        compare(overlay.effectivePlayback.activeLyricIndex, 1);
        compare(line.opacity, 1);
        for (const mood of DesktopTheme.moodNames) {
            for (const accent of DesktopTheme.accentNames) {
                DesktopTheme.applyTheme(mood, accent);
                const page = Qt.color(DesktopTheme.color.background);
                for (const ink of ["accentText", "primary", "foreground"]) {
                    const drawn = Qt.tint(page, Qt.alpha(DesktopTheme.color[ink], overlay.visualizer.opacity));
                    const below = Qt.tint(drawn, Qt.alpha(page, overlay.veil));
                    const lights = [luminance(line.color), luminance(below)].sort((a, b) => b - a);
                    verify((lights[0] + 0.05) / (lights[1] + 0.05) >= 4.5, [mood, accent, ink].join(" "));
                }
            }
        }
        DesktopTheme.applyTheme("dark", "violet");
    }

    function test_shell_opens_fullscreen_lyrics_from_context_panel_and_shortcut() {
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, {
            controller: controller, client: createClient(),
            auth: ({ authenticated: true })
        });
        wait(0);
        wait(0);
        verify(shell !== null);
        compare(shell.lyricsFullscreenOpen, false);
        verify(shell.lyricsOverlay !== null);
        compare(shell.lyricsOverlay.visible, false);

        shell.contextPanel.showTab("lyrics");
        wait(0);
        compare(shell.contextPanel.activeTab, "lyrics");
        compare(findChild(shell.contextPanel, "contextLyricLine-0").text, "First line");
        compare(findChild(shell.contextPanel, "contextLyricLine-1").text, "Second line");
        verify(shell.contextPanel.fullscreenLyricsButton !== null);
        shell.contextPanel.fullscreenLyricsButton.activate();
        wait(0);
        compare(shell.lyricsFullscreenOpen, true);
        compare(shell.lyricsOverlay.visible, true);
        compare(shell.lyricsOverlay.titleText.text, "Track");
        compare(shell.lyricsOverlay.lyricsList.count, 2);

        shell.lyricsOverlay.closeButton.activate();
        wait(0);
        compare(shell.lyricsFullscreenOpen, false);
        compare(shell.lyricsOverlay.visible, false);

        shell.toggleFullscreenLyrics();
        wait(0);
        compare(shell.lyricsFullscreenOpen, true);
        shell.closeFullscreenLyrics();
        compare(shell.lyricsFullscreenOpen, false);
    }

    function test_visualizer_pauses_hidden_and_static_modes() {
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const overlay = createTemporaryObject(overlayComponent, testCase.Window.window.contentItem, {
            controller: controller, client: createClient()
        });
        wait(0);
        const visualizer = overlay.visualizer;
        verify(visualizer !== null);
        compare(visualizer.active, true);
        compare(visualizer.animationTimer.running, false);

        visualizer.setMode("particles");
        wait(0);
        compare(visualizer.activeMode, "particles");
        compare(visualizer.animationTimer.running, true);

        overlay.visible = false;
        wait(0);
        compare(visualizer.active, false);
        compare(visualizer.animationTimer.running, false);

        overlay.visible = true;
        wait(0);
        compare(visualizer.active, true);
        compare(visualizer.animationTimer.running, true);
    }
}
