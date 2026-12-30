import QtQuick
import QtTest
import Baander.Components
import Baander.Screens
import "fake_now_playing.js" as FakeNowPlaying

TestCase {
    id: testCase
    name: "AppRoot"
    when: windowShown
    width: 1920
    height: 1080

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

    Component {
        id: overlayComponent

        QtObject {
            property bool promptVisible: false
        }
    }

    Component {
        id: controllerComponent

        QtObject {
            id: controller
            property string route: "signIn"
            property string serverBaseUrl: "https://baander.app"
            property string signInState: "waiting"
            property string userCode: "BCDF-GHJK"
            property string verificationUri: "https://baander.app/device"
            property string verificationUriComplete: "https://baander.app/device?code=BCDF-GHJK"
            property var qrMatrix: [[true, false], [false, true]]
            property string signInErrorMessage: ""
            property string noticeMessage: ""
            property string mismatchDisplayName: ""

            property var pickerEntries: []
            property string activeMemberId: ""
            property string keyStorageSummary: "Files (no TPM found)"
            property QtObject sendArbitrator: QtObject {
                property bool promptOpen: false
                property string promptSenderId: ""
                property string promptSenderName: ""
                property string promptTitle: ""
                property string promptMessage: ""
                property int promptRemainingSeconds: 30
                property int promptTimeoutSeconds: 30
                property bool failureOpen: false
                property string failureSenderName: ""
                property string failureMessage: ""
                property string resumeText: "Resume previous playback"
                property string previousMemberName: ""
                property double previousPosition: 0
                property int acceptCalls: 0
                property int declineCalls: 0
                property int resumeCalls: 0
                property int dismissCalls: 0
                function acceptPrompt() { acceptCalls += 1; promptOpen = false; }
                function declinePrompt() { declineCalls += 1; promptOpen = false; }
                function resumePrevious() { resumeCalls += 1; failureOpen = false; }
                function dismissFailure() { dismissCalls += 1; failureOpen = false; }
                function noteMemberPicked(memberId) {}
            }

            property var settingsMember: ({ id: "member-b", displayName: "Bob", avatar: "" })
            property bool settingsHasPin: true
            property string settingsKeyStorageSummary: "Files (no TPM found)"
            property string settingsKeyStorageBackend: "file"
            property string settingsErrorMessage: ""
            property string settingsStatusMessage: ""
            property bool settingsClearingPin: false
            property bool pinApprovalActive: false
            property bool boxRefreshRateMatching: true
            property string boxKeyStorageSummary: "Files (no TPM found)"
            property string boxKeyStorageBackend: "file"
            property string boxServerUrl: "https://baander.app"
            property string boxConfigPath: "/home/baander/.config/baander/box.conf"
            property string boxSettingsStatusMessage: ""
            property string serverSetupErrorMessage: ""

            property QtObject homeModel: QtObject {
                property var rows: []
                property string state: "ready"
                property string errorMessage: ""
                function reload() {}
            }
            property QtObject gridModel: QtObject {
                property string kind: "albums"
                property var items: []
                property string state: "ready"
                property string errorMessage: ""
                function load(kind) {}
                function reload() {}
            }
            property QtObject detailModel: QtObject {
                property string kind: ""
                property string publicId: ""
                property string title: ""
                property string subtitle: ""
                property string description: ""
                property var tracks: []
                property var albums: []
                property string state: "ready"
                property string errorMessage: ""
                function load(kind, publicId) {}
                function reload() {}
                function play() { return false; }
                function playFrom(index) { return false; }
            }
            property QtObject searchModel: QtObject {
                property string query: ""
                property var groups: []
                property var results: []
                property string state: "idle"
                property string errorMessage: ""
                function search(text) {}
                function clear() {}
                function retry() {}
            }
            property QtObject playbackQueue: QtObject {
                property var queue: []
                property int currentIndex: 0
                property var currentTrack: ({})
                property string currentTitle: ""
                property string currentSubtitle: ""
                property string sourceId: ""
                property string sourceTitle: ""
                property bool playing: false
                property bool hasQueue: false
                function startPlaylist(id, name, tracks) { return true; }
                function playAt(index) {}
                function next() {}
                function previous() {}
                function togglePlaying() {}
            }
            property QtObject musicEngine: QtObject {
                property var currentTrack: ({})
                property int currentIndex: 0
                property real position: 0
                property real duration: 0
                property bool paused: true
                property string state: "idle"
                property string outputMode: ""
                property int toggleCount: 0
                function togglePause() { toggleCount += 1; paused = !paused; }
                function playAt(index) {}
                function next() {}
                function previous() {}
            }
            property QtObject lyricsModel: QtObject {
                property string songId: ""
                property string state: "idle"
                property string errorMessage: ""
                property var lines: []
                property string plainLyrics: ""
                property string syncedLyrics: ""
                property bool instrumental: false
                property real position: 0
                property int currentLine: -1
                function load(id) {}
                function setPosition(seconds) {}
                function lineIndexForPosition(seconds) { return -1; }
            }
            property QtObject videoEngine: QtObject {
                property string title: ""
                property string informationLine: ""
                property real position: 0
                property real duration: 0
                property bool paused: true
                function togglePause() {}
                function seekRelative(delta) {}
            }
            property QtObject videoSession: QtObject {
            }
            property QtObject discMenu: null
            property bool musicPlaying: false

            property var movieRows: []
            property var movieGenres: []
            property var tvRows: []
            property var someMovies: []
            property bool someMoviesLoading: false
            property bool someMoviesUnreachable: false
            property string someMoviesError: ""
            property bool moviesLoading: false
            property bool moviesUnreachable: false
            property string moviesError: ""
            property bool tvLoading: false
            property bool tvUnreachable: false
            property string tvError: ""
            property var movies: []
            property bool moviesGridLoading: false
            property bool moviesGridUnreachable: false
            property string moviesGridError: ""
            property var series: []
            property bool seriesGridLoading: false
            property bool seriesGridUnreachable: false
            property string seriesGridError: ""
            property var movieDetail: ({})
            property var movieCredits: []
            property var movieViewing: ({})
            property bool movieDetailLoading: false
            property bool movieDetailUnreachable: false
            property string movieDetailError: ""
            property var seriesDetail: ({})
            property var seriesEpisodes: []
            property var seriesCredits: []
            property var seriesNextEpisode: ({})
            property string seriesNextEpisodeId: ""
            property bool seriesDetailLoading: false
            property bool seriesDetailUnreachable: false
            property string seriesDetailError: ""
            property var creditExcludedMembers: []
            property string creditWarning: ""

            readonly property var nowPlaying: FakeNowPlaying.of({ playbackQueue: playbackQueue, musicEngine: musicEngine })
            property bool playerOpen: false
            property string playerTitle: ""
            property string videoError: ""
            property string playbackCreditWarning: ""
            property bool railPinPromptOpen: false
            property string railPinMemberName: ""
            property string railPinErrorMessage: ""
            property int railPinLockedForSeconds: 0
            property bool shuttingDown: false
            property bool shutdownComplete: false
            property var calls: []

            signal signInChanged()
            signal membersChanged()
            signal pickerPinResult(bool ok, string message, int attemptsRemaining, int lockedForSeconds)
            signal memberSettingsChanged()
            signal memberSettingsPinResult(bool ok, string message, int attemptsRemaining, int lockedForSeconds)
            signal memberSignedIn(string memberId)
            signal memberSwitchFinished(bool ok, string error)
            signal viewingChanged()
            signal railPinChanged()
            signal nowPlayingRequested()
            signal shutdownChanged()
            signal shutdownFinished()

            function record(name, value) { calls = calls.concat([value === undefined ? name : name + ":" + value]); }
            function saveServerUrl(url) { record("saveServerUrl", url); return true; }
            function retrySignIn() { record("retrySignIn"); }
            function addMemberRequested() { record("addMemberRequested"); }
            function startReapproval(id) { record("startReapproval", id); }
            function submitPickerPin(id, pin) { record("submitPickerPin", id + ":" + pin); }
            function activateMember(id) { record("activateMember", id); }
            function togglePlaying() { musicEngine.togglePause(); }
            function playNext() { record("playNext"); }
            function playPrevious() { record("playPrevious"); }
            function openPicker() { record("openPicker"); route = "picker"; }
            function startWatchTogether(ids, starter) { record("startWatchTogether", starter); }
            function openMemberSettings(id) { record("openMemberSettings", id); }
            function closeMemberSettings() { record("closeMemberSettings"); }
            function setMemberPin(pin) { record("setMemberPin", pin); }
            function changeMemberPin(current, next) { record("changeMemberPin", current + ">" + next); }
            function clearMemberPin() { record("clearMemberPin"); }
            function cancelPinApproval() { record("cancelPinApproval"); }
            function openBoxSettings() { record("openBoxSettings"); route = "boxSettings"; }
            function closeBoxSettings() { record("closeBoxSettings"); route = "shell"; }
            function setBoxRefreshRateMatching(enabled) {
                record("setBoxRefreshRateMatching", String(enabled));
                boxRefreshRateMatching = enabled;
            }
            function openMovieDetail(id) { record("openMovieDetail", id); }
            function reloadMovieDetail() { record("reloadMovieDetail"); }
            function openSeriesDetail(id) { record("openSeriesDetail", id); }
            function reloadSeriesDetail() { record("reloadSeriesDetail"); }
            function refreshMoviesHome() { record("refreshMoviesHome"); }
            function refreshTvHome() { record("refreshTvHome"); }
            function refreshMovies() { record("refreshMovies"); }
            function refreshSeries() { record("refreshSeries"); }
            function openMovieGenre(slug) { record("openMovieGenre", slug); }
            function openFavoriteMovies() { record("openFavoriteMovies"); }
            function refreshSomeMovies() { record("refreshSomeMovies"); }
            function playMovieVideo(id, start) { record("playMovieVideo", id); }
            function playEpisodeVideo(id, start) { record("playEpisodeVideo", id); }
            function playViewingItem(item) { record("playViewingItem", item ? item.videoId : ""); }
            function requestLeavePlayer() { record("requestLeavePlayer"); }
            function retryVideoPlayback() { record("retryVideoPlayback"); }
            function submitRailPin(pin) { record("submitRailPin", pin); }
            function cancelRailPin() { record("cancelRailPin"); }
            function shutdown() { record("shutdown"); }
        }
    }

    Component {
        id: appRootComponent

        AppRoot {
            anchors.fill: parent
        }
    }

    function createRoot() {
        const controller = create(controllerComponent);
        const overlay = create(overlayComponent);
        const root = create(appRootComponent, { controller: controller, playbackOverlay: overlay });
        wait(0);
        return { controller: controller, overlay: overlay, root: root };
    }

    function test_unconfigured_server_routes_to_keyboard_setup() {
        const f = createRoot();
        f.controller.route = "serverSetup";
        f.controller.serverBaseUrl = "";
        f.controller.boxConfigPath = "/home/baander/.config/baander/box.conf";
        wait(0);
        verify(f.root.serverSetupScreen.visible);
        verify(!f.root.signInScreen.visible);
        verify(f.root.serverSetupScreen.keyboard.keyRepeater.itemAt(0).activeFocus);
        compare(activeFocusLeaves(f.root.serverSetupScreen), 1);

        // Type "h:" with the remote, delete it, then type "http://baander.app" is long;
        // verify keyboard content and save flow with a complete address.
        const keyboard = f.root.serverSetupScreen.keyboard;
        keyboard.focusKey(keyboard.keys.indexOf("h"));
        pressKey(Qt.Key_Return);
        keyboard.focusKey(keyboard.keys.indexOf(":"));
        pressKey(Qt.Key_Return);
        compare(keyboard.text, "h:");
        compare(keyboard.previewText.text, "h:");
        keyboard.focusKey(keyboard.keys.indexOf("backspace"));
        pressKey(Qt.Key_Return);
        compare(keyboard.text, "h");

        keyboard.text = "https://baander.app";
        keyboard.focusKey(keyboard.keys.indexOf("backspace"));
        pressKey(Qt.Key_Down);
        verify(f.root.serverSetupScreen.saveButton.activeFocus);
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.indexOf("saveServerUrl:https://baander.app") >= 0);

        f.controller.serverSetupErrorMessage = "Enter a valid server address.";
        f.controller.signInChanged();
        wait(0);
        verify(f.root.serverSetupScreen.errorText.visible);
        compare(f.root.serverSetupScreen.errorText.text, "Enter a valid server address.");

        pressKey(Qt.Key_Up);
        verify(keyboard.keyRepeater.itemAt(keyboard.activeKeyIndex).activeFocus);
        pressKey(Qt.Key_Down);
        verify(f.root.serverSetupScreen.saveButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(f.root.serverSetupScreen.switchToDesktopButton.activeFocus);
    }

    function test_startup_routes_sign_in_to_picker_to_shell() {
        const f = createRoot();
        verify(f.root !== null);
        compare(f.root.route, "signIn");
        verify(f.root.signInScreen.visible);
        verify(!f.root.pickerScreen.visible);
        verify(!f.root.shell.visible);

        f.controller.signInState = "failed";
        f.controller.signInErrorMessage = "No server address";
        f.controller.signInChanged();
        wait(0);
        verify(f.root.signInScreen.retryButton.visible);
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.indexOf("retrySignIn") >= 0);

        f.controller.pickerEntries = [{
            id: "member-a", displayName: "Alice", avatar: "", needsApproval: false,
            hasPin: false, isActive: false, lockedForSeconds: 0
        }];
        f.controller.route = "picker";
        wait(0);
        verify(f.root.pickerScreen.visible);
        verify(!f.root.signInScreen.visible);
        verify(f.root.pickerScreen.memberRepeater.itemAt(0).activeFocus);
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.indexOf("activateMember:member-a") >= 0);

        f.controller.activeMemberId = "member-a";
        f.controller.route = "shell";
        wait(0);
        verify(f.root.shell.visible);
        verify(f.root.workspaceScreen !== null);
        compare(f.root.workspaceScreen.section, "library");
        verify(f.root.shell.rail.itemForEntry("music").activeFocus);

        // Prompts bind above the shell and update the overlay keyboard mode.
        f.controller.sendArbitrator.promptSenderName = "Ben";
        f.controller.sendArbitrator.promptOpen = true;
        wait(0);
        verify(f.root.tvPromptOverlay.visible);
        verify(f.root.tvPromptOverlay.prompt.declineButton.activeFocus);
        compare(f.overlay.promptVisible, true);
        pressKey(Qt.Key_Return);
        compare(f.controller.sendArbitrator.declineCalls, 1);
        wait(0);
        compare(f.overlay.promptVisible, false);

        f.controller.sendArbitrator.failureOpen = true;
        f.controller.sendArbitrator.failureSenderName = "Ben";
        f.controller.sendArbitrator.failureMessage = "Ben's send could not be played (unknown).";
        f.controller.sendArbitrator.previousMemberName = "Alice";
        f.controller.sendArbitrator.previousPosition = 42.5;
        wait(0);
        verify(f.root.tvFailureOverlay.visible);
        verify(f.root.tvFailureOverlay.resumeButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(f.controller.sendArbitrator.resumeCalls, 1);
    }

    function test_media_play_pause_toggles_music_from_the_shell() {
        const f = createRoot();
        f.controller.route = "shell";
        f.controller.activeMemberId = "member-a";
        wait(0);
        verify(f.root.shell.visible);
        verify(f.root.shell.rail.itemForEntry("music").activeFocus);
        f.controller.musicEngine.currentTrack = { publicId: "song-a", title: "Glass Harbour" };
        f.controller.musicEngine.state = "playing";
        f.controller.musicEngine.toggleCount = 0;

        pressKey(Qt.Key_MediaTogglePlayPause);
        compare(f.controller.musicEngine.toggleCount, 1);
        compare(f.controller.musicEngine.paused, false);
        pressKey(Qt.Key_MediaPlay);
        compare(f.controller.musicEngine.toggleCount, 1);
        pressKey(Qt.Key_MediaPause);
        compare(f.controller.musicEngine.toggleCount, 2);
        compare(f.controller.musicEngine.paused, true);
        pressKey(Qt.Key_MediaNext);
        pressKey(Qt.Key_MediaPrevious);
        verify(f.controller.calls.includes("playNext") && f.controller.calls.includes("playPrevious"));
    }

    function test_rail_switching_and_now_playing_request() {
        const f = createRoot();
        f.controller.route = "shell";
        f.controller.activeMemberId = "member-a";
        wait(0);
        verify(f.root.workspaceScreen !== null);

        verify(f.root.shell.rail.focusEntry("movies"));
        wait(0);
        pressKey(Qt.Key_Return);
        wait(0);
        compare(f.root.workspaceScreen.section, "viewing");
        verify(f.root.workspaceScreen.viewingStack.currentScreen !== null);
        compare(f.root.workspaceScreen.viewingStack.currentScreen.title, "Movies");
        verify(f.controller.calls.indexOf("refreshMoviesHome") >= 0);

        verify(f.root.shell.rail.focusEntry("tv"));
        wait(0);
        pressKey(Qt.Key_Return);
        wait(0);
        compare(f.root.workspaceScreen.section, "viewing");
        verify(f.controller.calls.indexOf("refreshTvHome") >= 0);

        verify(f.root.shell.rail.focusEntry("music"));
        pressKey(Qt.Key_Return);
        wait(0);
        compare(f.root.workspaceScreen.section, "library");

        f.controller.playbackQueue.hasQueue = true;
        f.controller.nowPlayingRequested();
        wait(0);
        compare(f.root.workspaceScreen.section, "library");
        compare(f.root.workspaceScreen.libraryRoot.currentScreen.objectName, "nowPlayingScreen");
        compare(activeFocusLeaves(f.root), 1);
    }

    /** Opens an entry of the rail, and with it its start page. */
    function openEntry(f, id) {
        verify(f.root.shell.rail.focusEntry(id));
        pressKey(Qt.Key_Return);
        return f.root.workspaceScreen.viewingStack.currentScreen;
    }

    function test_the_start_page_of_the_movies_leads_to_the_whole_library_and_back() {
        const f = createRoot();
        const heat = { publicId: "heat", title: "Heat" }, dune = { publicId: "dune", title: "Dune" };
        f.controller.movieRows = [{ id: "added", title: "Recently added", kind: "movie", items: [heat] }];
        f.controller.movies = [dune, heat];
        f.controller.movieGenres = [{ slug: "crime", name: "Crime", countText: "1 movie" }];
        f.controller.route = "shell";
        wait(0);
        const home = openEntry(f, "movies");
        const stack = f.root.workspaceScreen.viewingStack;
        tryVerify(() => home.rowAt(0)?.tileAt(0)?.activeFocus);

        for (const [way, page] of [[0, "All movies"], [1, "Genres"], [2, "Favorites"]]) {
            home.focusWay(way);
            pressKey(Qt.Key_Return);
            compare(stack.depth, 2);
            if (page !== "Genres") compare(stack.currentScreen.title, page);
            pressKey(Qt.Key_Escape);
            compare(stack.depth, 1);
            verify(home.wayRepeater.itemAt(way).activeFocus, "back at " + page);
        }
        verify(f.controller.calls.includes("openFavoriteMovies"));

        home.focusWay(1);
        pressKey(Qt.Key_Return);
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.includes("openMovieGenre:crime"));
        compare(stack.currentScreen.title, "Crime");
        f.controller.someMovies = [heat];
        tryVerify(() => stack.currentScreen.grid.tileAt(0)?.activeFocus);
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.includes("openMovieDetail:heat"));
        compare(activeFocusLeaves(f.root), 1);
    }

    function test_what_was_begun_plays_or_opens_its_movie() {
        const f = createRoot();
        const begun = (kind, id) => ({ titleKind: kind, titleId: id, videoId: "v-" + id, cardTitle: id, cardLine: "", resumeText: "" });
        f.controller.movieRows = [{ id: "begun", title: "Continue watching", kind: "begun", items: [begun("movie", "heat")] }];
        f.controller.tvRows = [{ id: "begun", title: "Continue watching", kind: "begun", items: [begun("episode", "pilot")] },
                               { id: "series", title: "Shows", kind: "series", items: [{ publicId: "silo", name: "Silo" }] }];
        f.controller.route = "shell";
        wait(0);
        openEntry(f, "movies");
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.includes("openMovieDetail:heat"));
        openEntry(f, "tv");
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.includes("playViewingItem:v-pilot"));
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.includes("openSeriesDetail:silo"));
    }

    function test_member_pin_settings_and_rail_pin_wiring() {
        const f = createRoot();
        f.controller.route = "picker";
        f.controller.pickerEntries = [{
            id: "member-b", displayName: "Bob", avatar: "", needsApproval: false,
            hasPin: true, isActive: false, lockedForSeconds: 0
        }];
        wait(0);
        verify(f.root.pickerScreen.visible);
        verify(f.root.pickerScreen.memberRepeater.itemAt(0).activeFocus);
        pressKey(Qt.Key_Return);
        wait(0);
        verify(f.root.pickerScreen.pinPromptOpen);
        const pin = f.root.pickerScreen.pinEntry;
        pin.appendDigit("2"); pin.appendDigit("4"); pin.appendDigit("6"); pin.appendDigit("8");
        pin.submit();
        wait(0);
        verify(f.controller.calls.indexOf("submitPickerPin:member-b:2468") >= 0);
        f.controller.pickerPinResult(false, "That PIN is incorrect. 4 attempts left.", 4, 0);
        wait(0);
        compare(f.root.pickerScreen.pinEntry.errorText.text, "That PIN is incorrect. 4 attempts left.");
        verify(f.root.pickerScreen.pinEntry.visible);
        f.controller.pickerPinResult(true, "", 5, 0);
        wait(0);
        verify(!f.root.pickerScreen.pinPromptOpen);
        verify(f.controller.calls.indexOf("activateMember:member-b") >= 0);

        f.controller.route = "memberSettings";
        wait(0);
        verify(f.root.memberSettingsScreen.visible);
        compare(f.root.memberSettingsScreen.memberText.text, "Bob");
        f.root.memberSettingsScreen.setPinButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        wait(0);
        verify(f.root.memberSettingsScreen.pinFlowOpen);
        const settingsPin = f.root.memberSettingsScreen.pinEntry;
        settingsPin.appendDigit("1"); settingsPin.appendDigit("3");
        settingsPin.appendDigit("5"); settingsPin.appendDigit("7");
        settingsPin.submit();
        wait(0);
        verify(f.controller.calls.indexOf("setMemberPin:1357") >= 0);
        f.controller.memberSettingsPinResult(true, "", 5, 0);
        wait(0);
        verify(!f.root.memberSettingsScreen.pinFlowOpen);

        f.controller.route = "shell";
        f.controller.playerOpen = true;
        f.controller.playerTitle = "Arrival";
        wait(0);
        verify(f.root.playerScreen.visible);
        f.controller.railPinPromptOpen = true;
        f.controller.railPinMemberName = "Bob";
        f.controller.railPinChanged();
        wait(0);
        verify(f.root.railPinEntry.visible);
        compare(activeFocusLeaves(f.root), 1);
        f.root.railPinEntry.appendDigit("2");
        f.root.railPinEntry.appendDigit("4");
        f.root.railPinEntry.appendDigit("6");
        f.root.railPinEntry.appendDigit("8");
        f.root.railPinEntry.submit();
        wait(0);
        verify(f.controller.calls.indexOf("submitRailPin:2468") >= 0);
        f.controller.railPinPromptOpen = false;
        f.controller.playerOpen = false;
        f.controller.route = "picker";
        wait(0);
        verify(f.root.pickerScreen.visible);
    }

    function test_who_is_listening_opens_over_the_shell_and_leads_back_to_its_entry() {
        const f = createRoot();
        f.controller.route = "shell";
        f.controller.activeMemberId = "member-a";
        wait(0);
        verify(f.root.shell.rail.focusEntry("movies"));
        pressKey(Qt.Key_Return);
        wait(0);
        const page = f.root.workspaceScreen;
        verify(f.root.shell.rail.focusEntry("who"));
        pressKey(Qt.Key_Return);
        wait(0);
        verify(f.controller.calls.includes("openPicker"));
        verify(f.root.pickerScreen.visible && !f.root.shell.visible);

        // The same member goes on where they were.
        f.controller.route = "shell";
        wait(0);
        verify(f.root.shell.rail.itemForEntry("who").activeFocus);
        compare(f.root.workspaceScreen, page);
        compare(f.root.shell.activeRailEntry, "movies");

        pressKey(Qt.Key_Return);
        wait(0);
        f.controller.activeMemberId = "member-b";
        f.controller.route = "shell";
        wait(0);
        verify(f.root.workspaceScreen !== page, "another member has their own pages");
        compare(f.root.shell.activeRailEntry, "music");
    }

    function test_box_settings_rail_entry_toggles_and_returns() {
        const f = createRoot();
        f.controller.route = "shell";
        f.controller.activeMemberId = "member-a";
        wait(0);
        verify(f.root.shell.rail.focusEntry("settings"));
        wait(0);
        verify(f.root.shell.rail.itemForEntry("settings").activeFocus);
        pressKey(Qt.Key_Return);
        wait(0);
        verify(f.controller.calls.indexOf("openBoxSettings") >= 0);
        compare(f.controller.route, "boxSettings");
        verify(f.root.boxSettingsScreen.visible);
        verify(!f.root.shell.visible);
        compare(f.root.boxSettingsScreen.serverUrlText.text, "https://baander.app");
        compare(f.root.boxSettingsScreen.keyStorageSummaryText.text, "Files (no TPM found)");
        compare(f.root.boxSettingsScreen.keyStorageBackendText.text, "Files");
        compare(f.root.boxSettingsScreen.refreshRateButton.text, "Refresh rate matching: On");
        wait(0);
        verify(f.root.boxSettingsScreen.refreshRateButton.activeFocus);
        compare(activeFocusLeaves(f.root), 1);

        pressKey(Qt.Key_Return);
        verify(f.controller.calls.indexOf("setBoxRefreshRateMatching:false") >= 0);
        wait(0);
        compare(f.root.boxSettingsScreen.refreshRateButton.text, "Refresh rate matching: Off");
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.indexOf("setBoxRefreshRateMatching:true") >= 0);
        wait(0);
        compare(f.root.boxSettingsScreen.refreshRateButton.text, "Refresh rate matching: On");

        pressKey(Qt.Key_Escape);
        verify(f.controller.calls.indexOf("closeBoxSettings") >= 0);
        compare(f.controller.route, "shell");
        wait(0);
        verify(!f.root.boxSettingsScreen.visible);
        verify(f.root.shell.visible);
    }

    function test_video_playback_failure_overlay_and_player_back() {
        const f = createRoot();
        f.controller.route = "shell";
        f.controller.activeMemberId = "member-a";
        wait(0);
        f.controller.playerOpen = true;
        f.controller.playerTitle = "Arrival";
        wait(0);
        verify(f.root.playerScreen.visible);
        f.controller.videoError = "audio_codec_unsupported";
        wait(0);
        verify(f.root.playbackFailureOverlay.visible);
        verify(f.root.playbackFailureOverlay.retryButton.activeFocus
               || f.root.playbackFailureOverlay.backButton.activeFocus);
        f.controller.videoError = "The encoder failed. ".repeat(400);
        const button = f.root.playbackFailureOverlay.retryButton;
        // The buttons get their new place with the next frame.
        const place = button.mapToItem(f.root, 0, 0).y;
        tryVerify(() => button.mapToItem(f.root, 0, 0).y > place);
        verify(button.mapToItem(f.root, 0, button.height).y < f.root.height);
        pressKey(Qt.Key_Right);
        wait(0);
        pressKey(Qt.Key_Return);
        wait(0);
        verify(f.controller.calls.indexOf("retryVideoPlayback") >= 0
               || f.controller.calls.indexOf("requestLeavePlayer") >= 0);
        f.controller.videoError = "";
        wait(0);
        verify(!f.root.playbackFailureOverlay.visible);
        pressKey(Qt.Key_Escape);
        pressKey(Qt.Key_Escape);
        wait(0);
        verify(f.controller.calls.indexOf("requestLeavePlayer") >= 0);
    }
}
