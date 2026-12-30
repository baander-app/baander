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
            property bool pinApprovalActive: false
            property string pinApprovalName: ""
            property bool watchingTogether: false
            property bool boxRefreshRateMatching: true
            property string boxKeyStorageSummary: "Files (no TPM found)"
            property string boxServerUrl: "https://baander.app"
            property string boxConfigPath: "/home/baander/.config/baander/box.conf"
            property string boxSettingsStatusMessage: ""
            property string serverSetupErrorMessage: ""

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
                property string lastInformationLine: ""
                property real position: 0
                property real duration: 0
                property bool paused: true
                signal clientMessage(string name, var args)
                function togglePause() {}
                function seekRelative(delta) {}
                function raiseSubtitles(share) {}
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
            signal pinApprovalChanged()
            signal pinForgotten(bool ok, string error)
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
            function endWatchTogether() { record("endWatchTogether"); }
            function signOutMember(id) { record("signOutMember", id); }
            function cancelSignIn() { record("cancelSignIn"); route = "picker"; }
            function openServerSetup() { record("openServerSetup"); route = "serverSetup"; }
            function closeServerSetup() { record("closeServerSetup"); route = "shell"; }
            function setMemberPin(pin) { record("setMemberPin", pin); }
            function changeMemberPin(current, next) { record("changeMemberPin", current + ">" + next); }
            function forgetPin(id) { record("forgetPin", id); }
            function approve(active) {
                pinApprovalActive = active;
                pinApprovalChanged();
            }
            function cancelPinApproval() { record("cancelPinApproval"); }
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
            property var playerFacts: ({ name: "", line: "", hasPrevious: false, hasNext: false, reading: false })
            function playEpisodeBeside(direction) { record("playEpisodeBeside", direction); }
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

    function test_a_page_over_the_picker_leads_back_to_its_button() {
        const f = createRoot();
        f.controller.pickerEntries = [{ id: "member-a", displayName: "Alice", needsApproval: false, hasPin: false, isActive: false }];
        f.controller.route = "picker";
        const picker = f.root.pickerScreen;
        tryVerify(() => picker.memberRepeater.itemAt(0)?.activeFocus);
        picker.addMemberButton.forceActiveFocus();
        f.controller.route = "signIn";
        tryVerify(() => f.root.signInScreen.cancelButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(f.controller.route, "picker");
        tryVerify(() => picker.addMemberButton.activeFocus);

        f.controller.route = "signIn";
        tryVerify(() => f.root.signInScreen.activeFocus);
        f.controller.pickerEntries = f.controller.pickerEntries.concat([{ id: "member-b", displayName: "Ben", needsApproval: false, hasPin: false, isActive: false }]);
        f.controller.memberSignedIn("member-b");
        f.controller.route = "picker";
        tryVerify(() => picker.memberRepeater.itemAt(1)?.activeFocus);
    }

    function test_a_tv_without_a_server_asks_for_one() {
        const f = createRoot();
        f.controller.serverBaseUrl = "";
        f.controller.route = "serverSetup";
        tryVerify(() => f.root.serverSetupScreen.keyboard.activeFocus);
        verify(!f.root.backControl.canGoBack);
        for (const sign of "music.baander.app") keyClick(sign);
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.includes("saveServerUrl:music.baander.app"));
        f.controller.serverSetupErrorMessage = "Enter a valid server address.";
        compare(f.root.serverSetupScreen.errorText.text, "Enter a valid server address.");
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
        verify(f.root.tvFailureOverlay.prompt.declineButton.activeFocus);
        pressKey(Qt.Key_Right);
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

    function test_member_pin_and_rail_pin_wiring() {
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

    function openSettings() {
        const f = createRoot();
        f.controller.route = "shell";
        f.controller.activeMemberId = "member-b";
        wait(0);
        verify(f.root.shell.rail.activeFocus);
        f.root.shell.rail.focusEntry("settings");
        pressKey(Qt.Key_Return);
        f.page = f.root.workspaceScreen.settingsRoot.navigationStack.currentScreen;
        return f;
    }

    function test_the_settings_stand_beside_the_rail() {
        const f = openSettings();
        verify(f.root.shell.visible);
        compare(f.root.shell.markedEntry, "settings");
        verify(f.page.pinRow.activeFocus);
        verify(!f.root.backControl.canGoBack);
        f.page.refreshRateRow.forceActiveFocus();
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.includes("setBoxRefreshRateMatching:false"));

        f.page.detailsRow.forceActiveFocus();
        pressKey(Qt.Key_Return);
        verify(f.root.backControl.canGoBack);
        f.root.backControl.backRequested();
        verify(f.page.detailsRow.activeFocus);
        pressKey(Qt.Key_Escape);
        verify(f.root.shell.rail.itemForEntry("settings").activeFocus);
        pressKey(Qt.Key_Right);
        verify(f.page.detailsRow.activeFocus);
    }

    function test_signing_out_is_asked_about_first() {
        const f = openSettings();
        f.page.signOutRow.forceActiveFocus();
        pressKey(Qt.Key_Return);
        compare(f.root.signOutPrompt.titleText.text, "Sign Bob out of this TV?");
        pressKey(Qt.Key_Return);
        verify(!f.controller.calls.includes("signOutMember:member-b"));
        verify(f.page.signOutRow.activeFocus);
        pressKey(Qt.Key_Return);
        pressKey(Qt.Key_Right);
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.includes("signOutMember:member-b"));
    }

    function test_another_server_and_back_to_the_same_row() {
        const f = openSettings();
        f.page.serverRow.forceActiveFocus();
        pressKey(Qt.Key_Return);
        compare(f.controller.route, "serverSetup");
        tryVerify(() => f.root.serverSetupScreen.keyboard.activeFocus);
        pressKey(Qt.Key_Escape);
        compare(f.controller.route, "shell");
        tryVerify(() => f.page.serverRow.activeFocus);
    }

    function test_a_forgotten_pin_takes_the_whole_screen_until_the_member_has_approved() {
        const f = openSettings();
        pressKey(Qt.Key_Return);
        f.root.workspaceScreen.settingsRoot.navigationStack.currentScreen.pinEntry.linkButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.includes("forgetPin:member-b"));
        f.controller.pinApprovalName = "Bob";
        f.controller.approve(true);
        const approval = f.root.pinApprovalScreen;
        verify(approval.visible);
        verify(approval.instructionText.text.startsWith("Bob has to approve this TV again."));
        tryVerify(() => approval.cancelButton.activeFocus);
        compare(activeFocusLeaves(f.root), 1);
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.includes("cancelPinApproval"));
        f.controller.approve(false);
        verify(!approval.visible);
        tryVerify(() => f.page.pinRow.activeFocus);
    }

    /** A song plays, and somebody is at the films. */
    function openMoviesWhileMusicPlays() {
        const f = createRoot();
        f.controller.movieRows = [{ id: "added", title: "Recently added", kind: "movie", items: [{ publicId: "heat", title: "Heat" }] }];
        f.controller.musicEngine.currentTrack = { publicId: "song-a", title: "Glass Harbour" };
        f.controller.playbackQueue.hasQueue = true;
        f.controller.playbackQueue.currentTrack = { publicId: "song-a", title: "Glass Harbour" };
        f.controller.activeMemberId = "member-a";
        f.controller.route = "shell";
        wait(0);
        const home = openEntry(f, "movies");
        tryVerify(() => home.rowAt(0)?.tileAt(0)?.activeFocus);
        f.tile = home.rowAt(0).tileAt(0);
        return f;
    }

    function test_back_from_now_playing_leads_to_the_page_below() {
        const f = openMoviesWhileMusicPlays();
        const workspace = f.root.workspaceScreen;
        f.controller.nowPlayingRequested();
        verify(workspace.nowPlayingOpen);
        compare(f.root.shell.markedEntry, "nowPlaying");
        compare(workspace.section, "viewing");
        pressKey(Qt.Key_Escape);
        verify(!workspace.nowPlayingOpen);
        compare(f.root.shell.markedEntry, "movies");
        verify(f.tile.activeFocus);
    }

    function test_music_that_starts_late_leaves_the_page_that_is_open_by_then() {
        const f = openMoviesWhileMusicPlays();
        f.root.workspaceScreen.libraryRoot.player.started();
        wait(0);
        verify(f.tile.activeFocus);
        compare(f.root.workspaceScreen.section, "viewing");
    }

    function test_back_from_a_film_that_the_search_found_leads_to_the_results() {
        const f = createRoot();
        f.controller.searchModel.groups = [{ name: "Movies", items: [{ kind: "movie", publicId: "dune", title: "Dune" }, { kind: "movie", publicId: "heat", title: "Heat" }] }];
        f.controller.searchModel.query = "he";
        f.controller.searchModel.state = "ready";
        f.controller.activeMemberId = "member-a";
        f.controller.route = "shell";
        wait(0);
        openEntry(f, "search");
        const search = f.root.workspaceScreen.libraryRoot.currentScreen;
        const focused = () => f.root.Window.activeFocusItem;
        const key = focused();
        f.controller.movieDetail = { publicId: "heat", title: "Heat", playsVideoId: "v" };
        f.root.workspaceScreen.libraryRoot.openItem("movie", "heat", {});
        compare(f.root.workspaceScreen.section, "viewing");
        pressKey(Qt.Key_Escape);
        compare(f.root.workspaceScreen.section, "library");
        compare(f.root.workspaceScreen.libraryRoot.currentScreen, search);
        compare(focused(), key, "what led to the film has the focus again");
    }

    /** mpv's window has the keyboard while a film plays, and sends what is pressed there. */
    function test_a_pin_over_a_film_gets_the_keys() {
        const f = createRoot();
        f.controller.videoEngine.paused = false;
        f.controller.activeMemberId = "member-a";
        f.controller.route = "shell";
        f.controller.playerOpen = true;
        tryVerify(() => f.root.playerScreen.activeFocus);
        verify(!f.overlay.promptVisible);
        f.controller.railPinMemberName = "Bob";
        f.controller.railPinPromptOpen = true;
        tryVerify(() => f.root.railPinEntry.activeFocus);
        verify(f.overlay.promptVisible);
        f.controller.videoEngine.clientMessage("key", ["down"]);
        wait(0);
        verify(f.root.railPinEntry.activeFocus);
        verify(!f.root.playerScreen.controlsShown);

        const first = f.root.Window.activeFocusItem;
        pressKey(Qt.Key_Right);
        const second = f.root.Window.activeFocusItem;
        verify(second !== first);
        f.controller.railPinErrorMessage = "That PIN is incorrect.";
        f.controller.railPinChanged();
        wait(0);
        verify(f.root.railPinEntry.activeFocus);
        f.controller.railPinPromptOpen = false;
        tryVerify(() => f.root.playerScreen.activeFocus);
        verify(!f.overlay.promptVisible);
    }

    function test_the_question_to_sign_out_goes_with_its_member() {
        const f = createRoot();
        f.controller.activeMemberId = "member-a";
        f.controller.route = "shell";
        wait(0);
        f.root.signOutPrompt.askFor({ id: "member-a", displayName: "Alice" });
        tryVerify(() => f.root.signOutPrompt.activeFocus);
        f.controller.activeMemberId = "member-b";
        verify(!f.root.signOutPrompt.open);
        tryVerify(() => f.root.shell.activeFocus);
        f.root.signOutPrompt.askFor({ id: "member-b", displayName: "Bob" });
        tryVerify(() => f.root.signOutPrompt.activeFocus);
    }

    function test_back_in_the_picker_goes_on_with_whoever_listens() {
        const f = createRoot();
        f.controller.pickerEntries = [{ id: "member-a", displayName: "Alice", needsApproval: false, hasPin: false, isActive: true }];
        f.controller.activeMemberId = "member-a";
        f.controller.route = "picker";
        tryVerify(() => f.root.pickerScreen.memberRepeater.itemAt(0)?.activeFocus);
        verify(f.root.backControl.canGoBack);
        pressKey(Qt.Key_Escape);
        verify(f.controller.calls.includes("activateMember:member-a"));
    }

    function test_the_player_shows_its_film_offers_another_try_and_is_left() {
        const f = createRoot();
        f.controller.route = "shell";
        f.controller.activeMemberId = "member-a";
        wait(0);
        f.controller.videoEngine.paused = false;
        const before = f.root.shell.rail.itemForEntry("search");
        before.forceActiveFocus();
        f.controller.playerOpen = true;
        f.controller.playerTitle = "Arrival";
        wait(0);
        verify(f.root.playerScreen.visible);
        f.controller.playerFacts = { name: "Arrival", line: "2016 · 1h 56m", hasPrevious: false, hasNext: true, reading: false };
        compare(f.root.playerScreen.titleLineText.text, "2016 · 1h 56m");
        f.root.playerScreen.episodeRequested(1);
        verify(f.controller.calls.indexOf("playEpisodeBeside:1") >= 0);

        f.controller.videoError = "The server cannot be reached.";
        wait(0);
        const failure = f.root.playerScreen.failure;
        verify(failure.visible);
        verify(failure.actionButton.activeFocus);
        compare(activeFocusLeaves(f.root), 1);
        pressKey(Qt.Key_Return);
        verify(f.controller.calls.indexOf("retryVideoPlayback") >= 0);
        f.controller.videoError = "";
        wait(0);
        verify(!failure.visible);
        verify(f.controller.calls.indexOf("requestLeavePlayer") < 0);
        pressKey(Qt.Key_Escape);
        verify(f.controller.calls.indexOf("requestLeavePlayer") >= 0);
        f.controller.playerOpen = false;
        wait(0);
        verify(before.activeFocus);
    }
}
