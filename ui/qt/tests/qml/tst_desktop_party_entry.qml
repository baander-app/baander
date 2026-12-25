import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The ways into a party, and what the shell says of one while something else is on screen. */
TestCase {
    id: testCase
    name: "DesktopPartyEntry"
    when: windowShown
    width: 1440
    height: 900

    Component { id: clientComponent; ScriptedClient {} }
    Component { id: presenceComponent; PartyPresence {} }
    Component { id: invitationsComponent; PartyInvitationsPage {} }
    Component { id: controlsComponent; PartyPlayerControls {} }
    Component { id: toastsComponent; DesktopToastOverlay { anchors.fill: parent } }
    Component { id: barComponent; DesktopNowPlayingBar { width: testCase.width; y: testCase.height - height } }

    Component {
        id: serverComponent
        QtObject {
            property var calls: []
            property var data: ({})
            /** What it answers to a request that changes something, over an empty success. */
            property var answer: null
            function request(method, path, body, query, callback) {
                calls = calls.concat([{ method: method, path: path, body: body }]);
                const given = method !== "GET" && answer ? answer(method, path, body) : null;
                if (given) callback(given);
                else if (method !== "GET") callback({ ok: true, status: 200, data: { data: {} } });
                else if (data[path] !== undefined) callback({ ok: true, status: 200, data: { data: data[path] } });
                else callback({ ok: false, status: 404, error: "Not found" });
            }
            function sent(method, path) { return calls.filter(call => call.method === method && call.path === path) }
        }
    }

    Component {
        id: routerComponent
        QtObject {
            property string path: "/music"
            property var navigations: []
            function navigate(path) { navigations = navigations.concat([path]); this.path = path; }
        }
    }

    Component {
        id: partyComponent
        QtObject {
            property string sessionId: ""
            property bool playsHere: false
            property bool connected: true
            property var pendingStart: ({})
            property var calls: []
            signal message(string text, string kind)
            signal refused(string reason, string message)
            function enter(id) { calls = calls.concat(["enter " + id]); sessionId = id; }
            function resolvePendingStart(choice) { calls = calls.concat([choice]); pendingStart = {}; }
        }
    }

    Component {
        id: controllerComponent
        QtObject {
            property QtObject party: null
            property var playbackSession: null
            property bool playerOpen: false
            property QtObject videoEngine: QtObject {
                property string title: ""
                property string state: "idle"
            }
            property QtObject playbackQueue: QtObject {
                property var queue: [{ title: "Arrival", publicId: "one" }, { title: "Tiger", publicId: "two" }, { title: "Dum Dum Diddle", publicId: "three" }]
                property int currentIndex: 1
                property var currentTrack: queue[1]
            }
            property QtObject musicEngine: QtObject {
                property var currentTrack: ({ title: "Tiger", publicId: "two" })
                property int currentIndex: 1
                property real position: 42.5
                property string state: "playing"
            }
        }
    }

    readonly property string home: "/api/party/sessions/friday"
    property var server: null
    property var client: null
    property var router: null
    property var controller: null
    property var toasts: null

    function party(more) {
        const member = (id, name) => ({ publicId: "m-" + id, userId: id, displayName: name, role: "member", state: "following", loaded: true });
        return Object.assign({
            publicId: "friday", kind: "jam", hostUserId: "user_anna", controlShared: false, waitForEveryone: false,
            playbackState: "playing", revision: 1, isActive: true, roomId: null, roomName: null, stateDeadlineKind: null,
            stateDeadlineAt: null, serverTime: new Date().toISOString(), currentItem: null,
            members: [member("user_anna", "Anna"), member("bo", "Bo")], queue: []
        }, more);
    }

    function init() {
        testCase.server = createTemporaryObject(serverComponent, testCase);
        testCase.server.data = { "/api/user/settings": [{ key: "party.may_host", value: true }] };
        testCase.router = createTemporaryObject(routerComponent, testCase);
        testCase.controller = createTemporaryObject(controllerComponent, testCase);
        testCase.controller.party = createTemporaryObject(partyComponent, testCase);
        testCase.client = createTemporaryObject(clientComponent, testCase, { server: testCase.server });
        tryCompare(testCase.client, "current", true);
        testCase.toasts = show(toastsComponent, {});
        DesktopToasts.host = testCase.toasts;
    }

    function cleanup() { DesktopToasts.host = null; }

    function show(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    /** The layout of what has just appeared comes with the next frame. */
    function click(item) {
        verify(waitForPolish(testCase.Window.window));
        mouseClick(item);
    }

    function toastTexts() {
        const texts = [];
        for (let i = 0; i < testCase.toasts.count; ++i) texts.push(testCase.toasts.toastModel.get(i).toastText);
        return texts;
    }

    /** The account takes part in Anna's jam, and the shell knows it. */
    function follow(more) {
        testCase.server.data = Object.assign({}, testCase.server.data, {
            "/api/party/sessions/": [testCase.party(more)], [home]: testCase.party(more), [home + "/requests/"]: []
        });
        const presence = show(presenceComponent, { client: testCase.client, controller: testCase.controller, router: testCase.router });
        testCase.client.followParty();
        tryVerify(() => presence.current !== null);
        return presence;
    }

    function test_joining_while_in_another_party_asks_first() {
        testCase.server.data = Object.assign({}, testCase.server.data, {
            "/api/party/sessions/invitations": [{ partyId: "friday", kind: "jam", hostDisplayName: "Bo", invitedAt: "2026-12-01T18:00:00Z" }],
            "/api/party/sessions/": [testCase.party({ publicId: "monday" })]
        });
        testCase.server.answer = (method, path) => {
            if (path.endsWith("/leave")) testCase.server.data = Object.assign({}, testCase.server.data, { "/api/party/sessions/": [] });
            return path.endsWith("/join") && testCase.server.data["/api/party/sessions/"].length > 0
                ? { ok: false, status: 409, error: "Already in a party", errorReason: "party_in_another_party" } : null;
        };
        const page = show(invitationsComponent, { client: testCase.client, router: testCase.router, controller: testCase.controller });
        tryCompare(page, "state", "ready");
        page.joinInvitation(page.invitations[0]);
        tryVerify(() => page.entry.switchDialog !== null);
        const dialog = page.entry.switchDialog;
        tryCompare(dialog, "opened", true);
        compare(dialog.title, "Leave the party to join this one?");
        dialog.reject();
        compare(page.pendingPartyId, "");
        compare(testCase.server.calls.filter(call => call.path.endsWith("/leave")).length, 0);
        compare(testCase.router.navigations, []);

        page.joinInvitation(page.invitations[0]);
        tryCompare(dialog, "opened", true);
        click(dialog.confirmButton);
        tryCompare(testCase.router, "navigations", ["/party/friday"]);
        const writes = testCase.server.calls.filter(call => call.method === "POST").map(call => call.path);
        compare(writes.slice(-2), ["/api/party/sessions/monday/leave", "/api/party/sessions/friday/join"]);
        compare(testCase.controller.party.calls, ["enter friday"]);
    }

    function test_inviting_from_the_bar_takes_the_song_its_position_and_the_queue() {
        testCase.server.answer = (method, path) => path === "/api/party/sessions/" ? { ok: true, status: 201, data: { data: testCase.party() } } : null;
        const bar = show(barComponent, { controller: testCase.controller, client: testCase.client });
        const button = bar.inviteButton.button;
        let opened = [];
        bar.partyRequested.connect(id => opened.push(id));
        tryCompare(button, "visible", true);
        click(button);
        tryVerify(() => opened.length === 1);
        compare(opened, ["friday"]);
        compare(testCase.server.sent("POST", "/api/party/sessions/")[0].body, { kind: "jam", playback: {
            current: { type: "song", id: "two" }, position: 42.5, queue: [{ type: "song", id: "three" }]
        } });
        // The party has the button's place now.
        verify(!bar.inviteButton.visible);
    }

    function test_nobody_is_invited_from_what_a_party_cannot_play() {
        const bar = show(barComponent, { controller: testCase.controller, client: testCase.client });
        tryCompare(bar.inviteButton.button, "visible", true);
        testCase.controller.musicEngine.currentTrack = { title: "Radio", isRadio: true, stationId: "s" };
        verify(!bar.inviteButton.visible);
    }

    function test_who_may_not_host_is_not_offered_to_invite() {
        testCase.server.data = { "/api/user/settings": [{ key: "party.may_host", value: false }] };
        const bar = show(barComponent, { controller: testCase.controller, client: testCase.client });
        tryVerify(() => testCase.server.sent("GET", "/api/user/settings").length > 0);
        wait(50);
        verify(!bar.inviteButton.button.visible);
        compare(bar.inviteButton.width, 0);
    }

    function test_a_playing_video_sends_its_position() {
        testCase.server.answer = (method, path) => path === "/api/party/sessions/" ? { ok: true, status: 201, data: { data: testCase.party() } } : null;
        const session = { titleKind: "episode", episodeId: "e4", videoId: "v4", playsLocalFile: false };
        const controls = show(controlsComponent, {
            client: testCase.client, controller: testCase.controller, active: true, offered: true, session: session, position: 1234.5
        });
        let entered = [];
        controls.entered.connect(id => entered.push(id));
        tryCompare(controls.inviteButton.button, "visible", true);
        click(controls.inviteButton.button);
        tryVerify(() => entered.length === 1);
        compare(testCase.server.sent("POST", "/api/party/sessions/")[0].body, { kind: "watch_party", playback: {
            current: { type: "episode", id: "e4", videoId: "v4" }, position: 1234.5, queue: []
        } });

        testCase.controller.party.sessionId = "";
        controls.session = { titleKind: "movie", episodeId: "", videoId: "v9", playsLocalFile: false };
        compare(controls.videoForParty().current, { type: "video", id: "v9" });
        // The server has no copy of a file on this computer to play for the others.
        controls.session = { titleKind: "movie", episodeId: "", videoId: "v9", playsLocalFile: true };
        verify(!controls.inviteButton.visible);
    }

    function test_the_player_tells_who_asks_to_join() {
        const controls = show(controlsComponent, { client: testCase.client, controller: testCase.controller, active: true });
        follow();
        tryVerify(() => controls.current !== null);
        verify(controls.chip.visible);
        testCase.server.data = Object.assign({}, testCase.server.data, { [home + "/requests/"]: [{ userId: "dee", displayName: "Dee" }] });
        testCase.client.tellParty({ type: "party.notice", sessionId: "friday", notice: "join_request" });
        tryCompare(controls, "notice", "Dee asks to join the party.");
    }

    function test_a_held_start_asks_before_the_party_is_left() {
        const presence = show(presenceComponent, { client: testCase.client, controller: testCase.controller, router: testCase.router });
        const playback = testCase.controller.party;
        const dialog = presence.startDialog;
        const hold = addable => {
            playback.calls = [];
            playback.pendingStart = { title: "Arrival", kind: "song", addable: addable };
            tryCompare(dialog, "opened", true);
        };

        hold(true);
        compare(testCase.toasts.count, 0);
        compare(dialog.title, "Leave the party to play this?");
        compare(dialog.message, "You can leave the party and play it on your own, or add it to the party instead.");
        click(dialog.confirmButton);
        compare(playback.calls, ["leave"]);
        tryCompare(dialog, "visible", false);

        hold(true);
        click(dialog.alternativeButton);
        compare(playback.calls, ["add"]);
        tryCompare(dialog, "visible", false);

        hold(false);
        compare(dialog.message, "Playing it on your own means leaving the party.");
        verify(!dialog.alternativeButton.visible);
        click(dialog.cancelButton);
        compare(playback.calls, ["cancel"]);
        tryCompare(dialog, "visible", false);

        hold(false);
        keyClick(Qt.Key_Escape);
        tryCompare(dialog, "visible", false);
        compare(playback.calls, ["cancel"]);

        // The party that held the start is over, so there is nothing to answer.
        hold(false);
        playback.pendingStart = {};
        tryCompare(dialog, "visible", false);
        compare(playback.calls, []);
    }

    function test_the_chip_leads_back_to_the_party() {
        const presence = follow();
        const bar = show(barComponent, { controller: testCase.controller, client: testCase.client, partyPresence: presence });
        bar.partyRequested.connect(id => presence.openParty(id));
        verify(bar.partyChip.visible);
        compare(bar.partyChip.text, "2");
        compare(bar.partyChip.Accessible.name, "Open the party, 2 members");
        verify(!findChild(bar.partyChip, "partyChipRequests").visible);
        testCase.server.data = Object.assign({}, testCase.server.data, { [home + "/requests/"]: [{ userId: "dee", displayName: "Dee" }] });
        testCase.client.tellParty({ type: "party.notice", sessionId: "friday", notice: "join_request" });
        tryCompare(findChild(bar.partyChip, "partyChipRequests"), "visible", true);
        compare(findChild(bar.partyChip, "partyChipRequests").text, "1");
        click(bar.partyChip);
        compare(testCase.router.path, "/party/friday");
        // The page shows the party itself.
        verify(!bar.partyChip.visible);
    }

    function test_a_request_offers_to_show_the_party() {
        const presence = follow();
        testCase.server.data = Object.assign({}, testCase.server.data, { [home + "/requests/"]: [{ userId: "dee", displayName: "Dee" }] });
        testCase.client.tellParty({ type: "party.notice", sessionId: "friday", notice: "join_request" });
        tryCompare(testCase.toasts, "count", 1);
        compare(toastTexts(), ["Dee asks to join the party."]);
        const show = findChild(testCase.toasts, "desktopToastAction");
        compare(show.text, "Show");
        click(show);
        compare(testCase.router.path, "/party/friday");
        compare(testCase.toasts.count, 0);

        // The page of the party lists the next one itself.
        testCase.server.data = Object.assign({}, testCase.server.data, { [home + "/requests/"]: [{ userId: "dee", displayName: "Dee" }, { userId: "eve", displayName: "Eve" }] });
        testCase.client.tellParty({ type: "party.notice", sessionId: "friday", notice: "join_request" });
        tryCompare(presence, "announced", "Eve asks to join the party.");
        compare(testCase.toasts.count, 0);
    }

    function test_a_removal_says_why_and_the_party_goes() {
        const presence = follow({ hostUserId: "bo" });
        testCase.client.tellParty({ type: "party.notice", sessionId: "friday", notice: "removed" });
        tryCompare(testCase.toasts, "count", 1);
        compare(testCase.toasts.toastModel.get(0).toastKind, "error");
        verify(toastTexts()[0].indexOf("removed you") >= 0, toastTexts()[0]);
        compare(presence.current, null);
        verify(!presence.recapDialog.visible);
    }

    function test_an_ended_party_opens_what_it_played_with_the_reason_data() {
        return [
            { tag: "host", notice: "party_ended", title: "The party has ended." },
            { tag: "administrator", notice: "party_ended_by_administrator", title: "An administrator ended the party." }
        ];
    }

    function test_an_ended_party_opens_what_it_played_with_the_reason(data) {
        const presence = follow({ hostUserId: "bo" });
        testCase.server.data = Object.assign({}, testCase.server.data, { [home + "/recap"]: {
            publicId: "friday", kind: "jam", endedAt: "2026-12-01T20:00:00Z", members: [],
            items: [{ publicId: "one", mediaKind: "song", mediaId: "song-one", title: "Arrival", subtitle: "ABBA", state: "played", addedByName: "Bo" }]
        } });
        testCase.client.tellParty({ type: "party.notice", sessionId: "friday", notice: data.notice });
        const dialog = presence.recapDialog;
        tryCompare(dialog, "opened", true);
        compare(dialog.panel.titleText.text, data.title);
        tryCompare(dialog.panel, "state", "ready");
        compare(testCase.router.navigations, []);
        dialog.panel.closeRequested();
        tryCompare(dialog, "visible", false);
    }
}
