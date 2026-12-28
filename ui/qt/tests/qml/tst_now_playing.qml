import QtQuick
import QtTest
import Baander.Theme
import Baander.Components
import Baander.Screens
import "fake_now_playing.js" as FakeNowPlaying

TestCase {
    id: testCase
    name: "NowPlaying"
    when: windowShown
    width: 1728
    height: 972

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function pressKey(key) {
        keyClick(key);
        wait(0);
    }

    function activeFocusLeaves(item) {
        let count = 0;
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) count += activeFocusLeaves(children[i]);
        if (item.activeFocus === true && count === 0) count = 1;
        return count;
    }

    function visibleFocusRings(item) {
        let count = 0;
        if (item.focusRing !== undefined && item.focusRing !== null && item.focusRing.visible === true) count += 1;
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) count += visibleFocusRings(children[i]);
        return count;
    }

    function sampleTracks() {
        return [
            {
                kind: "song",
                publicId: "song-1",
                title: "Track One",
                subtitle: "ABBA",
                artistName: "ABBA",
                albumName: "Gold",
                length: 200,
                artworkUrl: "/api/images/cover-1/file"
            },
            {
                kind: "song",
                publicId: "song-2",
                title: "Track Two",
                subtitle: "ABBA",
                artistName: "ABBA",
                albumName: "Arrival",
                length: 180,
                artworkUrl: "/api/images/cover-2/file"
            },
            {
                kind: "song",
                publicId: "song-3",
                title: "Track Three",
                subtitle: "ABBA",
                artistName: "ABBA",
                albumName: "Voyage",
                length: 160,
                artworkUrl: "/api/images/cover-3/file"
            }
        ];
    }

    Component {
        id: fakeQueueComponent

        QtObject {
            id: queueObject
            property var queue: []
            property int currentIndex: 0
            property bool playing: false
            property string sourceId: ""
            property string sourceTitle: ""
            property string currentTitle: ""
            property string currentSubtitle: ""
            property var currentTrack: ({})
            property bool hasQueue: queue.length > 0
            property int playAtCount: 0
            property int lastPlayedIndex: -1
            property int toggleCount: 0

            function updateCurrent() {
                if (currentIndex >= 0 && currentIndex < queue.length) {
                    currentTrack = queue[currentIndex];
                    currentTitle = queue[currentIndex].title || "";
                    currentSubtitle = queue[currentIndex].subtitle || "";
                } else {
                    currentTrack = {};
                    currentTitle = "";
                    currentSubtitle = "";
                }
            }

            function startPlaylist(playlistId, name, tracks) {
                sourceId = playlistId;
                sourceTitle = name;
                queue = tracks;
                currentIndex = 0;
                playing = true;
                updateCurrent();
            }

            function playAt(index) {
                if (index < 0 || index >= queue.length) return;
                currentIndex = index;
                playing = true;
                playAtCount += 1;
                lastPlayedIndex = index;
                updateCurrent();
            }

            function next() {
                if (currentIndex + 1 < queue.length) {
                    currentIndex += 1;
                    updateCurrent();
                }
            }

            function previous() {
                if (currentIndex > 0) {
                    currentIndex -= 1;
                    updateCurrent();
                }
            }

            function togglePlaying() {
                if (queue.length === 0) return;
                playing = !playing;
                toggleCount += 1;
            }
        }
    }

    Component {
        id: fakeEngineComponent

        QtObject {
            property var queue: null
            property var currentTrack: queue && queue.currentTrack ? queue.currentTrack : ({})
            property int currentIndex: queue ? queue.currentIndex : 0
            property real position: 0
            property real duration: 200
            property bool paused: false
            property string state: "playing"
            property string outputMode: "processed"
            property bool bitPerfect: false
            property real volume: 1.0
            property int toggleCount: 0
            property int playAtCount: 0
            property int lastPlayedIndex: -1

            function togglePause() {
                paused = !paused;
                toggleCount += 1;
            }

            function playAt(index) {
                playAtCount += 1;
                lastPlayedIndex = index;
                if (queue) queue.playAt(index);
            }

            function next() {
                if (queue) queue.next();
            }

            function previous() {
                if (queue) queue.previous();
            }

            function setVolume(value) {
                volume = Math.max(0, Math.min(1, value));
            }
        }
    }

    Component {
        id: fakeLyricsComponent

        QtObject {
            property string songId: ""
            property string state: "idle"
            property string plainLyrics: ""
            property var lines: []
            property bool instrumental: false
            property string source: ""
            property real position: 0
            property int currentLine: -1
            property int loadCount: 0
            property var loadedIds: []
            property int setPositionCount: 0

            function load(id) {
                loadCount += 1;
                loadedIds.push(id);
                songId = id;
                if (state === "idle") state = "ready";
            }

            function lineIndexForPosition(seconds) {
                let found = -1;
                for (let i = 0; i < lines.length; ++i) {
                    const timestamp = lines[i].timestamp;
                    if (typeof timestamp === "number" && timestamp <= seconds) found = i;
                    else break;
                }
                return found;
            }

            function setPosition(seconds) {
                position = seconds;
                setPositionCount += 1;
                currentLine = lineIndexForPosition(seconds);
            }
        }
    }

    Component {
        id: nowPlayingComponent

        NowPlayingScreen {
            width: 1600
            height: 900
            nowPlaying: FakeNowPlaying.of({ playbackQueue: playbackQueue, musicEngine: engine })
        }
    }

    Component {
        id: libraryRootComponent

        LibraryRoot {
            width: 1728
            height: 972
            nowPlaying: FakeNowPlaying.of({ playbackQueue: playbackQueue, musicEngine: engine })
        }
    }

    function test_synced_lyrics_highlight_follows_position_and_shows_track() {
        const queue = create(fakeQueueComponent);
        queue.startPlaylist("album-1", "Gold", sampleTracks());
        const engine = create(fakeEngineComponent, {
            queue: queue,
            position: 12,
            duration: 100,
            outputMode: "processed"
        });
        const lyrics = create(fakeLyricsComponent, {
            lines: [
                { timestamp: 10, content: "First line" },
                { timestamp: 20, content: "Second line" },
                { timestamp: 30, content: "Chorus line" }
            ]
        });
        const screen = create(nowPlayingComponent, {
            playbackQueue: queue,
            engine: engine,
            lyricsModel: lyrics
        });
        verify(screen !== null);
        wait(0);

        compare(screen.titleText.text, "Track One");
        compare(screen.subtitleText.text, "ABBA");
        compare(screen.albumText.text, "Gold");
        compare(screen.artworkImage.source, "/api/images/cover-1/file");
        compare(screen.progressFraction, 0.12);
        compare(screen.positionLabel.text, "00:12");
        compare(screen.durationLabel.text, "01:40");
        compare(screen.outputModeIndicator.text, "Processed");
        verify(!screen.bitPerfect);
        compare(lyrics.loadCount, 1);
        compare(lyrics.loadedIds[0], "song-1");

        compare(screen.lyricsRepeater.count, 3);
        compare(screen.activeLyricIndex, 0);
        verify(screen.lyricsRepeater.itemAt(0).active);
        verify(screen.lyricsRepeater.itemAt(0).highlighted);
        verify(!screen.lyricsRepeater.itemAt(1).active);
        verify(!screen.plainLyricsView.visible);
        verify(screen.lyricsFlickable.visible);

        engine.position = 25;
        wait(0);
        compare(screen.activeLyricIndex, 1);
        verify(!screen.lyricsRepeater.itemAt(0).active);
        verify(screen.lyricsRepeater.itemAt(1).active);
        verify(!screen.lyricsRepeater.itemAt(2).active);
        verify(lyrics.setPositionCount >= 1);
        compare(lyrics.currentLine, 1);

        engine.position = 35;
        wait(0);
        compare(screen.activeLyricIndex, 2);
        verify(screen.lyricsRepeater.itemAt(2).active);
    }

    function test_plain_lyrics_give_way_to_synced_lines() {
        const queue = create(fakeQueueComponent);
        queue.startPlaylist("album-1", "Gold", sampleTracks());
        const engine = create(fakeEngineComponent, { queue: queue, position: 8 });
        const lyrics = create(fakeLyricsComponent, {
            plainLyrics: "Line one\nLine two"
        });
        const screen = create(nowPlayingComponent, {
            playbackQueue: queue,
            engine: engine,
            lyricsModel: lyrics
        });
        verify(screen !== null);
        wait(0);

        verify(screen.plainLyricsView.visible);
        compare(screen.plainLyricsView.text, "Line one\nLine two");
        compare(screen.lyricsRepeater.count, 0);
        verify(!screen.lyricsFlickable.visible);
        verify(!screen.lyricsStatusView.visible);

        lyrics.plainLyrics = "";
        lyrics.lines = [{ timestamp: 5, content: "First from text" }, { timestamp: 10, content: "Second from text" }];
        lyrics.state = "ready";
        wait(0);
        compare(screen.lyricsRepeater.count, 2);
        verify(screen.lyricsFlickable.visible);
        verify(!screen.plainLyricsView.visible);
        compare(screen.activeLyricIndex, 0);
        verify(screen.lyricsRepeater.itemAt(0).active);
        verify(!screen.lyricsRepeater.itemAt(1).active);

        lyrics.lines = [];
        lyrics.state = "empty";
        wait(0);
        verify(screen.lyricsStatusView.visible);
        compare(screen.lyricsStatusView.text, "No lyrics");
    }

    function test_ok_on_queue_entry_plays_it() {
        const queue = create(fakeQueueComponent);
        queue.startPlaylist("album-1", "Gold", sampleTracks());
        const engine = create(fakeEngineComponent, { queue: queue });
        const lyrics = create(fakeLyricsComponent);
        const screen = create(nowPlayingComponent, {
            playbackQueue: queue,
            engine: engine,
            lyricsModel: lyrics
        });
        verify(screen !== null);
        wait(0);
        compare(screen.queueList.count, 3);

        screen.focusQueue(1);
        wait(0);
        verify(screen.queueList.rowAt(1).activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);

        pressKey(Qt.Key_Return);
        compare(engine.lastPlayedIndex, 1);
        compare(engine.playAtCount, 1);
        compare(queue.currentIndex, 1);
        compare(queue.currentTitle, "Track Two");
        compare(screen.titleText.text, "Track Two");
        compare(screen.artworkImage.source, "/api/images/cover-2/file");
        compare(screen.queueList.rowAt(1).current, true);
        verify(lyrics.loadCount >= 2);
        compare(lyrics.loadedIds[lyrics.loadedIds.length - 1], "song-2");

        pressKey(Qt.Key_Down);
        verify(screen.queueList.rowAt(2).activeFocus);
        pressKey(Qt.Key_Return);
        compare(engine.lastPlayedIndex, 2);
        compare(queue.currentIndex, 2);
        compare(screen.titleText.text, "Track Three");
    }

    function test_play_pause_toggles_from_any_part_of_screen() {
        const queue = create(fakeQueueComponent);
        queue.startPlaylist("album-1", "Gold", sampleTracks());
        const engine = create(fakeEngineComponent, { queue: queue });
        const lyrics = create(fakeLyricsComponent);
        const screen = create(nowPlayingComponent, {
            playbackQueue: queue,
            engine: engine,
            lyricsModel: lyrics
        });
        verify(screen !== null);
        wait(0);
        compare(screen.playPauseButton.text, "Pause");
        compare(engine.toggleCount, 0);

        screen.focusQueue(0);
        wait(0);
        pressKey(Qt.Key_Space);
        compare(engine.toggleCount, 1);
        compare(screen.playPauseButton.text, "Play");
        verify(screen.paused);

        screen.focusQueue(1);
        wait(0);
        pressKey(Qt.Key_MediaTogglePlayPause);
        compare(engine.toggleCount, 2);
        compare(screen.playPauseButton.text, "Pause");
        verify(screen.playing);

        screen.playPauseButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        compare(engine.toggleCount, 3);
        compare(screen.playPauseButton.text, "Play");

        screen.backButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_MediaPlay);
        compare(engine.toggleCount, 4);
        verify(screen.playing);
        pressKey(Qt.Key_MediaPlay);
        compare(engine.toggleCount, 4);
        pressKey(Qt.Key_MediaPause);
        compare(engine.toggleCount, 5);
        verify(screen.paused);

        const queueOnly = create(fakeQueueComponent);
        queueOnly.startPlaylist("album-1", "Gold", sampleTracks());
        const queueOnlyScreen = create(nowPlayingComponent, {
            playbackQueue: queueOnly,
            lyricsModel: create(fakeLyricsComponent)
        });
        wait(0);
        queueOnlyScreen.focusQueue(0);
        wait(0);
        pressKey(Qt.Key_Space);
        compare(queueOnly.toggleCount, 1);
        verify(!queueOnly.playing);
        compare(queueOnlyScreen.playPauseButton.text, "Play");
    }

    function test_back_keeps_playing_and_rail_reopens_with_queue_intact() {
        const queue = create(fakeQueueComponent);
        queue.startPlaylist("playlist-1", "Road Trip", sampleTracks());
        const engine = create(fakeEngineComponent, { queue: queue });
        const lyrics = create(fakeLyricsComponent);
        const root = create(libraryRootComponent, {
            playbackQueue: queue,
            engine: engine,
            lyricsModel: lyrics
        });
        verify(root !== null);
        wait(0);
        verify(root.musicPlaying);
        compare(root.currentScreen.objectName, "musicHomeScreen");

        verify(root.handleRailEntry("nowPlaying"));
        wait(0);
        compare(root.currentScreen.objectName, "nowPlayingScreen");
        let nowPlaying = root.currentScreen;
        compare(nowPlaying.queueList.count, 3);
        compare(nowPlaying.titleText.text, "Track One");
        compare(activeFocusLeaves(root), 1);

        pressKey(Qt.Key_Escape);
        wait(0);
        compare(root.currentScreen.objectName, "musicHomeScreen");
        verify(root.musicPlaying);
        verify(queue.playing);
        compare(engine.toggleCount, 0);
        compare(queue.queue.length, 3);
        compare(queue.currentTitle, "Track One");
        verify(engine.currentTrack.publicId === "song-1");

        verify(root.handleRailEntry("nowPlaying"));
        wait(0);
        compare(root.currentScreen.objectName, "nowPlayingScreen");
        nowPlaying = root.currentScreen;
        compare(nowPlaying.queueList.count, 3);
        compare(nowPlaying.titleText.text, "Track One");
        compare(nowPlaying.sourceText.text, "Road Trip");
        compare(nowPlaying.queueText.text, "3 tracks in the queue");
        verify(root.musicPlaying);
        verify(queue.playing);
        compare(lyrics.loadCount, 1);
        compare(activeFocusLeaves(root), 1);
        compare(visibleFocusRings(root), 1);
    }

    function test_arrows_move_focus_between_controls_and_queue() {
        const queue = create(fakeQueueComponent);
        queue.startPlaylist("album-1", "Gold", sampleTracks());
        const engine = create(fakeEngineComponent, { queue: queue });
        const screen = create(nowPlayingComponent, {
            playbackQueue: queue,
            engine: engine,
            lyricsModel: create(fakeLyricsComponent)
        });
        verify(screen !== null);
        wait(0);

        verify(screen.playPauseButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);
        pressKey(Qt.Key_Left);
        verify(screen.backButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.playPauseButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.queueList.rowAt(0).activeFocus);
        pressKey(Qt.Key_Down);
        verify(screen.queueList.rowAt(1).activeFocus);
        pressKey(Qt.Key_Left);
        verify(screen.playPauseButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);
    }

    function test_output_mode_indicator_reflects_engine_mode() {
        const queue = create(fakeQueueComponent);
        queue.startPlaylist("album-1", "Gold", sampleTracks());
        const engine = create(fakeEngineComponent, { queue: queue, outputMode: "processed" });
        const screen = create(nowPlayingComponent, {
            playbackQueue: queue,
            engine: engine,
            lyricsModel: create(fakeLyricsComponent)
        });
        verify(screen !== null);
        wait(0);
        compare(screen.outputMode, "processed");
        verify(!screen.bitPerfect);
        compare(screen.outputModeIndicator.text, "Processed");
        verify(screen.outputModeIndicator.visible);

        engine.outputMode = "bit-perfect";
        wait(0);
        compare(screen.outputMode, "bit-perfect");
        verify(screen.bitPerfect);
        compare(screen.outputModeIndicator.text, "Bit-perfect");
    }

    function test_volume_controls_show_and_adjust_engine_volume() {
        const queue = create(fakeQueueComponent);
        queue.startPlaylist("album-1", "Gold", sampleTracks());
        const engine = create(fakeEngineComponent, { queue: queue, volume: 0.5 });
        const screen = create(nowPlayingComponent, {
            playbackQueue: queue,
            engine: engine,
            lyricsModel: create(fakeLyricsComponent)
        });
        verify(screen !== null);
        wait(0);
        let backs = 0;
        screen.backRequested.connect(function() { backs += 1; });

        compare(screen.volumeTextLabel.text, "Volume 50%");
        verify(screen.playPauseButton.activeFocus);
        pressKey(Qt.Key_Up);
        verify(screen.backButton.activeFocus);
        pressKey(Qt.Key_Down);
        verify(screen.queueList.rowAt(0).activeFocus);
        screen.focusPlayPause();
        wait(0);
        pressKey(Qt.Key_Up);
        pressKey(Qt.Key_Up);
        verify(screen.volumeDownButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);

        pressKey(Qt.Key_Return);
        fuzzyCompare(engine.volume, 0.45, 0.0001);
        compare(screen.volumeTextLabel.text, "Volume 45%");

        pressKey(Qt.Key_Right);
        verify(screen.volumeUpButton.activeFocus);
        pressKey(Qt.Key_Return);
        fuzzyCompare(engine.volume, 0.5, 0.0001);
        compare(screen.volumeTextLabel.text, "Volume 50%");

        pressKey(Qt.Key_VolumeDown);
        fuzzyCompare(engine.volume, 0.45, 0.0001);
        compare(screen.volumeTextLabel.text, "Volume 45%");
        pressKey(Qt.Key_VolumeUp);
        fuzzyCompare(engine.volume, 0.5, 0.0001);

        screen.focusQueue(0);
        wait(0);
        pressKey(Qt.Key_Escape);
        compare(backs, 1);

        engine.volume = 0.98;
        wait(0);
        pressKey(Qt.Key_VolumeUp);
        fuzzyCompare(engine.volume, 1.0, 0.0001);
        compare(screen.volumeTextLabel.text, "Volume 100%");
        pressKey(Qt.Key_VolumeDown);
        pressKey(Qt.Key_VolumeDown);
        fuzzyCompare(engine.volume, 0.9, 0.0001);
        compare(screen.volumeTextLabel.text, "Volume 90%");
    }

    function test_another_queue_keeps_the_place_and_the_focus() {
        const track = (name, i) => ({ kind: "song", publicId: name + i, title: name + " " + i, subtitle: "ABBA" });
        const tracks = (name, count) => Array.from({ length: count }, (_, i) => track(name, i));
        const queue = create(fakeQueueComponent);
        queue.startPlaylist("album-1", "Gold", tracks("old", 60));
        const screen = create(nowPlayingComponent, { playbackQueue: queue, engine: create(fakeEngineComponent, { queue: queue }), lyricsModel: create(fakeLyricsComponent) });
        screen.focusQueue(30);
        const place = screen.queueList.flickable.contentY;
        verify(place > 0);

        // As after a song was added on another device.
        queue.queue = tracks("new", 61);
        waitForRendering(screen);
        verify(screen.queueList.rowAt(30).activeFocus);
        compare(screen.queueFocusIndex, 30);
        compare(screen.queueList.flickable.contentY, place);
        pressKey(Qt.Key_Down);
        verify(screen.queueList.rowAt(31).activeFocus);

        queue.queue = tracks("few", 4);
        waitForRendering(screen);
        verify(screen.queueList.rowAt(3).activeFocus);
        compare(screen.queueFocusIndex, 3);

        queue.queue = [];
        waitForRendering(screen);
        verify(screen.playPauseButton.activeFocus, "the focus does not stay in an empty list");

        // While something else has the focus, the queue does not take it.
        queue.queue = tracks("last", 10);
        waitForRendering(screen);
        verify(screen.playPauseButton.activeFocus);
    }
}
