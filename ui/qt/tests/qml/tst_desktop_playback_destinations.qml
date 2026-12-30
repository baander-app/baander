import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Shell
import "fake_now_playing.js" as FakeNowPlaying

TestCase {
    id: testCase
    name: "DesktopPlaybackDestinations"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: sessionComponent
        QtObject {
            property bool connected: true
            property var destinations: [
                { incarnationId: "here", name: "artemis", kind: "browser", local: true, active: true, compatible: true },
                { incarnationId: "kitchen", name: "Kitchen", kind: "browser", local: false, active: false, compatible: true },
                { incarnationId: "speaker", name: "Speaker", kind: "browser", local: false, active: false, compatible: false }
            ]
            property bool remote: false
            property string activeName: ""
            property string remoteKind: ""
            property string videoTitle: ""
            property bool playing: false
            property real position: 0
            property real duration: 0
            property real volume: -1
            property string transferState: ""
            property bool transferTargetGone: false
            property bool unconfirmed: false
            property bool overridable: false
            property bool resumable: false
            property bool busy: false
            property string message: ""
            property string recoveryMessage: ""
            property bool recoveryRetryable: false
            property var calls: []
            signal changed()
            signal failed(string message)
            function record(call) { calls = calls.concat([call]) }
            function transferTo(id) { record("transferTo " + id) }
            function playHere() { record("playHere") }
            function checkDestination() { record("checkDestination") }
            function playHereAnyway() { record("playHereAnyway"); busy = true }
            function retryRecovery() { record("retryRecovery") }
            function takeAway() {
                remote = true;
                activeName = "Kitchen";
                remoteKind = "song";
                playing = true;
                position = 61;
                duration = 180;
                volume = 0.25;
                destinations = destinations.map(entry => Object.assign({}, entry,
                    { active: entry.incarnationId === "kitchen" }));
                changed();
            }
        }
    }

    Component {
        id: controllerComponent
        QtObject {
            property var playbackSession: null
            property var party: null
            property QtObject playbackQueue: QtObject {
                property var queue: [{ title: "Kitchen Song", artistName: "ABBA", publicId: "song-1", length: 180 }]
                property int currentIndex: 0
                property var currentTrack: queue[0]
                property bool playing: false
            }
            // This device's own engine is idle while another one plays.
            property QtObject musicEngine: QtObject {
                property var currentTrack: ({})
                property int currentIndex: -1
                property string state: "idle"
                property real position: 0
                property real duration: 0
                property real volume: 0.9
                property bool muted: false
                property bool shuffle: false
                property string repeat: "off"
                property bool recovering: false
                property var calls: []
                function record(call) { calls = calls.concat([call]) }
                function togglePause() { record("togglePause") }
                function toggleMute() { record("toggleMute") }
                function previous() { record("previous") }
                function next() { record("next") }
                function seek(seconds) { record("seek " + seconds) }
                function setVolume(level) { record("setVolume " + level) }
            }
            property QtObject videoEngine: QtObject {
                property string title: ""
                property string state: "idle"
            }
            property QtObject lyricsModel: QtObject {
                property real position: -1
                function setPosition(seconds) { position = seconds }
            }
            readonly property var nowPlaying: FakeNowPlaying.of({ playbackSession: playbackSession, party: party, playbackQueue: playbackQueue, musicEngine: musicEngine })
            property bool playerOpen: false
        }
    }

    Component {
        id: toastHostComponent
        QtObject {
            property var messages: []
            property string actionText: ""
            property var action: null
            function notify(text, kind, offered, call) {
                messages = messages.concat([kind + ": " + text]);
                actionText = offered || "";
                action = call || null;
            }
        }
    }

    Component {
        id: barComponent
        DesktopNowPlayingBar { width: testCase.width; y: testCase.height - height }
    }

    Component {
        id: partyComponent
        QtObject {
            property bool playsHere: false
            signal message(string text, string kind)
            signal refused(string reason, string message)
        }
    }

    property var session: null
    property var controller: null
    property var bar: null
    readonly property var menu: bar ? bar.destinationMenu.menu : null

    function init() {
        session = createTemporaryObject(sessionComponent, testCase);
        controller = createTemporaryObject(controllerComponent, testCase, { playbackSession: session });
        bar = createTemporaryObject(barComponent, testCase.Window.window.contentItem, { controller: controller });
        verify(bar);
        verify(waitForPolish(testCase.Window.window));
    }

    function openMenu() {
        mouseClick(bar.destinationMenu);
        tryCompare(menu, "opened", true);
        verify(waitForPolish(testCase.Window.window));
    }

    function entry(name) {
        return findChild(bar.destinationMenu.entries, name);
    }

    function test_choosing_a_destination_moves_playback() {
        openMenu();
        compare(entry("playbackDestination-artemis").text, "This computer — Active");
        verify(!entry("playbackDestination-artemis").enabled);
        compare(entry("playbackDestination-Speaker").text, "Speaker — Media not supported");
        verify(!entry("playbackDestination-Speaker").enabled);
        verify(!entry("playbackDestinationReturn").visible);

        mouseClick(entry("playbackDestination-Kitchen"));
        compare(session.calls, ["transferTo kitchen"]);
        tryCompare(menu, "opened", false);

        session.transferState = "preparing";
        session.busy = true;
        verify(findChild(bar.destinationMenu, "playbackDestinationTransferring").visible);
        compare(bar.destinationMenu.tooltip, "Transferring playback…");
        openMenu();
        verify(!entry("playbackDestination-Kitchen").enabled);
    }

    function test_the_arrow_keys_choose_a_destination() {
        openMenu();
        tryVerify(() => entry("playbackDestination-Kitchen").activeFocus);
        session.resumable = true;
        keyClick(Qt.Key_Down);
        verify(entry("playbackDestinationResume").activeFocus);
        keyClick(Qt.Key_Down);
        verify(entry("playbackDestinationEqualizer").activeFocus);
        keyClick(Qt.Key_Down);
        verify(entry("playbackDestinationEqualizer").activeFocus);
        keyClick(Qt.Key_Up);
        keyClick(Qt.Key_Up);
        keyClick(Qt.Key_Return);
        compare(session.calls, ["transferTo kitchen"]);
        tryCompare(menu, "visible", false);
    }

    SignalSpy { id: equalizerRequests; signalName: "equalizerRequested" }

    function test_the_last_entry_of_the_bar_leads_to_the_equalizer() {
        equalizerRequests.target = bar;
        equalizerRequests.clear();
        openMenu();
        const equalizer = entry("playbackDestinationEqualizer");
        verify(entry("playbackDestinationSeparator").visible);
        verify(equalizer.y >= bar.destinationMenu.entries.height - equalizer.height);
        tryVerify(() => entry("playbackDestination-Kitchen").activeFocus);
        keyClick(Qt.Key_Down);
        verify(equalizer.activeFocus);
        keyClick(Qt.Key_Return);
        compare(equalizerRequests.count, 1);
        tryCompare(menu, "visible", false);
        compare(session.calls, []);
        // Without a connection the sound still has its tool.
        session.connected = false;
        openMenu();
        verify(equalizer.enabled);
    }

    function test_the_wide_bar_has_a_button_for_the_equalizer() {
        const button = findChild(bar, "desktopEqualizerButton");
        equalizerRequests.target = bar;
        equalizerRequests.clear();
        bar.width = 1200;
        verify(button.visible);
        button.activate();
        compare(equalizerRequests.count, 1);
        bar.width = 800;
        verify(!button.visible);
    }

    function test_the_menu_opens_inside_the_window() {
        openMenu();
        const top = menu.contentItem.mapToItem(null, 0, 0).y;
        verify(top >= 0);
        verify(top + menu.contentItem.height <= bar.mapToItem(null, 0, bar.height).y);
    }

    function test_a_party_playing_here_comes_before_the_other_device() {
        const toasts = createTemporaryObject(toastHostComponent, testCase);
        DesktopToasts.host = toasts;
        session.takeAway();
        const party = createTemporaryObject(partyComponent, testCase);
        controller.party = party;
        controller.musicEngine.currentTrack = { title: "Waterloo", artistName: "ABBA", publicId: "song-9", length: 180 };
        controller.musicEngine.position = 12;
        controller.musicEngine.state = "playing";
        compare(bar.positionLabel.text, "1:01");
        party.playsHere = true;
        compare(bar.titleText.text, "Waterloo");
        compare(bar.positionLabel.text, "0:12");
        compare(bar.playPauseButton.iconName, "pause");

        party.message("Only the host can skip while shared control is off.", "info");
        party.refused("party_full", "This party is full.");
        compare(toasts.messages, ["info: Only the host can skip while shared control is off.",
                                  "error: This party is full."]);
        DesktopToasts.host = null;
    }

    function test_the_bar_shows_and_controls_the_other_device() {
        session.takeAway();
        compare(bar.titleText.text, "Kitchen Song");
        compare(bar.playPauseButton.iconName, "pause");
        compare(bar.positionLabel.text, "1:01");
        compare(bar.durationLabel.text, "3:00");
        compare(bar.volumeSlider.value, 0.25);
        compare(bar.destinationMenu.tooltip, "Playing on Kitchen");
        compare(controller.lyricsModel.position, 61);

        mouseClick(bar.playPauseButton);
        mouseClick(bar.nextButton);
        bar.seekTo(90);
        bar.toggleMute();
        compare(controller.musicEngine.calls, ["togglePause", "next", "seek 90", "setVolume 0"]);

        session.volume = 0;
        bar.toggleMute();
        compare(controller.musicEngine.calls[4], "setVolume 0.25");

        openMenu();
        mouseClick(entry("playbackDestinationReturn"));
        compare(session.calls, ["playHere"]);
    }

    function test_a_video_on_the_other_device_has_no_neighbours() {
        session.takeAway();
        session.remoteKind = "video";
        session.videoTitle = "Arrival";
        compare(bar.titleText.text, "Arrival");
        verify(!bar.nextButton.enabled);
        verify(!bar.previousButton.enabled);
        verify(bar.playPauseButton.enabled);
    }

    function test_an_uncertain_transfer_offers_check_and_play_here_anyway() {
        session.transferState = "uncertain";
        compare(bar.destinationMenu.iconName, "warning");
        openMenu();
        verify(!entry("playbackDestination-Kitchen").enabled);
        verify(!entry("playbackDestinationOverride").visible);
        mouseClick(entry("playbackDestinationCheck"));
        compare(session.calls, ["checkDestination"]);

        session.overridable = true;
        verify(entry("playbackDestinationHold").text.indexOf("It is unavailable. Play here anyway ends its hold") > 0);
        verify(waitForPolish(testCase.Window.window));
        mouseClick(entry("playbackDestinationOverride"));
        compare(session.calls, ["checkDestination", "playHereAnyway"]);
        // The answer is still open, so the menu stays to show a refusal where it was asked.
        verify(menu.opened);
        session.transferState = "";
        session.overridable = false;
        session.busy = false;
        session.changed();
        tryCompare(menu, "opened", false);
    }

    function test_a_lost_device_is_named() {
        session.takeAway();
        session.unconfirmed = true;
        openMenu();
        compare(bar.destinationMenu.tooltip, "Kitchen does not answer.");
        compare(entry("playbackDestinationHold").text, "Kitchen does not answer. It may still be playing.");
        verify(!entry("playbackDestinationReturn").visible);
    }

    function test_a_refusal_for_a_lost_device_offers_to_play_here() {
        const host = createTemporaryObject(toastHostComponent, testCase);
        DesktopToasts.host = host;
        session.takeAway();
        session.failed("Playback revision conflict.");
        compare(host.messages, ["error: Playback revision conflict."]);
        compare(host.actionText, "");

        session.unconfirmed = true;
        session.overridable = true;
        session.failed("Kitchen does not answer.");
        compare(host.messages[1], "error: Kitchen does not answer.");
        compare(host.actionText, "Play here anyway");
        host.action();
        compare(session.calls, ["playHereAnyway"]);
        DesktopToasts.host = null;
    }

    function test_recovery_and_resuming() {
        session.recoveryMessage = "Previous local playback stopped. Resume when ready.";
        session.resumable = true;
        openMenu();
        compare(entry("playbackDestinationRecovery").text, "Previous local playback stopped. Resume when ready.");
        mouseClick(entry("playbackDestinationResume"));
        compare(session.calls, ["playHere"]);
        tryCompare(menu, "opened", false);

        session.resumable = false;
        session.recoveryRetryable = true;
        openMenu();
        mouseClick(entry("playbackDestinationRetry"));
        compare(session.calls, ["playHere", "retryRecovery"]);
    }

    function test_a_failure_is_a_toast_unless_the_menu_shows_it() {
        const host = createTemporaryObject(toastHostComponent, testCase);
        const before = DesktopToasts.host;
        DesktopToasts.host = host;
        session.failed("The destination declined.");
        compare(host.messages, ["error: The destination declined."]);
        openMenu();
        session.message = "The destination declined.";
        session.failed("The destination declined.");
        compare(host.messages.length, 1);
        verify(entry("playbackDestinationMessage").visible);
        DesktopToasts.host = before;
    }
}
