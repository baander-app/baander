import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

/** What the members of a running party see and do on its page. */
TestCase {
    id: testCase
    name: "DesktopPartySession"
    when: windowShown
    width: 1280
    height: 900

    Component { id: clientComponent; ScriptedClient {} }
    Component { id: panelComponent; PartySessionPanel {} }
    Component { id: roomsComponent; PartyRoomsPage {} }
    Component { id: pasteComponent; TextEdit {} }

    Component {
        id: serverComponent
        QtObject {
            property var calls: []
            /** What the server has, by the route. */
            property var data: ({})
            /** What it answers to a request that changes something, over an empty success. */
            property var answer: null
            /** The answers that the test gives out itself, or null while they come at once. */
            property var held: null
            function request(method, path, body, query, callback) {
                calls = calls.concat([{ method: method, path: path, body: body, query: query }]);
                const key = method === "GET" ? path : method + " " + path;
                const given = method !== "GET" && answer ? answer(method, path, body) : null;
                if (held !== null && method !== "GET") held.push(() => callback(given));
                else if (given) callback(given);
                else if (method !== "GET") callback({ ok: true, status: 200, data: { data: {} } });
                else if (data[key] !== undefined) callback({ ok: true, status: 200, data: { data: data[key] } });
                else callback({ ok: false, status: 404, error: "Not found" });
            }
            function sent(method, end) {
                return calls.filter(call => call.method === method && call.path.endsWith(end));
            }
        }
    }

    Component {
        id: routerComponent
        QtObject {
            property var navigations: []
            function navigate(path) { navigations = navigations.concat([path]) }
        }
    }

    readonly property string home: "/api/party/sessions/friday"
    readonly property string invitationsPath: home + "/invitations/"
    property var server: null
    property var client: null
    property var router: null
    property int revision: 1

    function item(id, title, more) {
        return Object.assign({ publicId: id, mediaKind: "song", mediaId: "song-" + id, state: "queued", title: title,
            subtitle: "ABBA", addedBy: "user_anna", addedByName: "Anna" }, more);
    }

    function member(id, name, more) {
        return Object.assign({ publicId: "m-" + id, userId: id, displayName: name, role: "member", state: "following",
            syncHealth: "in_sync", loaded: true }, more);
    }

    function invited(id, name, more) {
        return Object.assign({ userId: id, displayName: name, invitedAt: "2026-12-25T17:00:00+00:00", declinedAt: null, inParty: false }, more);
    }

    /** Anna's jam, which is the party of the account that is signed in. */
    function jam(more) {
        testCase.revision += 1;
        return Object.assign({
            publicId: "friday", kind: "jam", hostUserId: "user_anna", controlShared: false, waitForEveryone: false,
            playbackState: "playing", revision: testCase.revision, isActive: true, roomId: null, roomName: null,
            stateDeadlineKind: null, stateDeadlineAt: null, serverTime: new Date().toISOString(),
            currentItem: { publicId: "one", mediaKind: "song", mediaId: "song-one", state: "queued", duration: 200 },
            members: [member("user_anna", "Anna", { role: "host" }), member("bo", "Bo"), member("cy", "Cy", { state: "away" })],
            queue: [item("one", "Arrival"), item("two", "Dum Dum Diddle"), item("three", "Tiger"), item("four", "Money, Money, Money")]
        }, more);
    }

    function init() {
        testCase.server = createTemporaryObject(serverComponent, testCase);
        testCase.router = createTemporaryObject(routerComponent, testCase);
        testCase.client = createTemporaryObject(clientComponent, testCase, { server: testCase.server });
        tryCompare(testCase.client, "current", true);
    }

    function show(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem,
            Object.assign({ client: testCase.client, router: testCase.router }, properties));
    }

    function openParty(party, properties, invitations) {
        testCase.server.data = { [home]: party, [home + "/requests/"]: [], [invitationsPath]: invitations || [] };
        const panel = show(panelComponent, Object.assign({ sessionId: "friday" }, properties));
        tryCompare(panel, "state", "ready");
        verify(waitForPolish(testCase.Window.window));
        return panel;
    }

    /** The server has these answers now, by the route. */
    function have(data) {
        testCase.server.data = Object.assign({}, testCase.server.data, data);
    }

    /** The server has this now and tells of nothing, so the panel asks. */
    function change(panel, party) {
        testCase.have({ [home]: party });
        panel.refresh();
        tryVerify(() => panel.party.revision === party.revision);
    }

    /** The server's answer to a move: the party in its new order. */
    function moveInQueue(method, path, body) {
        const queue = testCase.server.data[home].queue.slice();
        const from = queue.findIndex(entry => path.indexOf("/" + entry.publicId + "/") > 0);
        queue.splice(body.index + 1, 0, queue.splice(from, 1)[0]);
        const moved = jam({ queue: queue });
        testCase.server.data = Object.assign({}, testCase.server.data, { [home]: moved });
        return { ok: true, status: 200, data: { data: { party: moved } } };
    }

    /** What the last copy put on the clipboard. */
    function pasted() {
        const target = createTemporaryObject(pasteComponent, testCase);
        target.paste();
        return target.text;
    }

    /** The layout of what has just appeared comes with the next frame. */
    function click(item) {
        verify(waitForPolish(testCase.Window.window));
        mouseClick(item);
    }

    function rowTitles(panel) {
        return panel.queueList.shown.map(row => row.title);
    }

    function test_the_link_copies_in_full() {
        const panel = openParty(jam());
        const link = panel.inviteCard.link;
        tryCompare(link, "address", "https://music.baander.app/party/friday");
        compare(link.field.text, "https://music.baander.app/party/friday");
        compare(link.field.input.cursorPosition, 0);
        click(link.copyButton);
        compare(pasted(), "https://music.baander.app/party/friday");
        compare(link.copyButton.text, "Link copied");
    }

    function test_inviting_a_found_person_sends_one_put() {
        const panel = openParty(jam());
        const card = panel.inviteCard;
        const state = findChild(card, "partyPeopleState");
        tryCompare(state, "text", "Type at least 2 characters of a name.");
        compare(testCase.server.sent("GET", "/api/party/people").length, 0);

        testCase.have({ "/api/party/people": [
            { userId: "bo", displayName: "Bo" }, { userId: "dee", displayName: "Dee" }
        ] });
        // Every key is not a search.
        card.searchField.text = "d";
        card.searchField.text = "de";
        tryCompare(card.people, "count", 2);
        compare(testCase.server.sent("GET", "/api/party/people").map(call => call.query.q), ["de"]);
        verify(!findChild(card, "partyInvite-bo").visible);

        let refuse = true;
        testCase.server.answer = (method, path) => {
            if (method !== "PUT") return null;
            if (refuse) return { ok: false, status: 409, error: "Full", errorReason: "party_invitations_full" };
            testCase.have({ [invitationsPath]: [invited("dee", "Dee")] });
            return { ok: true, status: 204, data: null };
        };
        const invite = () => findChild(card, "partyInvite-dee");
        click(invite());
        tryVerify(() => card.inviteError.startsWith("The party holds as many invitations as it can."));
        compare(card.refusedUserId, "dee");
        verify(invite().enabled);
        compare(invite().text, "Invite");
        refuse = false;
        click(invite());
        verify(!invite().enabled);
        tryVerify(() => invite().text === "Invited");
        verify(!invite().enabled);
        compare(card.inviteError, "");
        compare(testCase.server.sent("PUT", "/api/party/sessions/friday/invitations/dee").length, 2);
        compare(card.sent.map(person => person.displayName), ["Dee"]);

        testCase.have({ "/api/party/people": [] });
        card.searchField.text = "nobody";
        tryCompare(state, "text", "Nobody has a name like that.");
    }

    function test_the_host_sees_who_declined_and_withdraws_an_invitation() {
        const panel = openParty(jam(), {}, [
            invited("bo", "Bo", { inParty: true }),
            invited("dee", "Dee", { declinedAt: "2026-12-25T18:00:00+00:00" }),
            invited("eve", "Eve"),
        ]);
        const card = panel.inviteCard;
        tryCompare(card.sentList, "count", 2);
        verify(findChild(card, "partySentInvitationsLabel").visible);
        compare(findChild(card, "partyInvitationMark-dee").text, "Declined");
        verify(!findChild(card, "partyInvitationMark-eve").visible);
        const withdraw = () => findChild(card, "partyWithdraw-eve");
        compare(withdraw().Accessible.name, "Withdraw: Eve");

        let joined = true;
        testCase.server.answer = (method, path) => {
            if (method !== "DELETE") return null;
            if (joined) return { ok: false, status: 409, error: "Joined", errorReason: "party_invitee_joined" };
            testCase.have({ [invitationsPath]: [] });
            return { ok: true, status: 204, data: null };
        };
        click(withdraw());
        const error = findChild(card, "partyWithdrawError");
        tryCompare(error, "visible", true);
        verify(error.text.indexOf("They have just joined the party.") > 0);
        const asked = testCase.server.sent("DELETE", "/invitations/eve")[0];
        compare(asked.query.unlessJoined, true);

        joined = false;
        click(withdraw());
        tryCompare(card.sentList, "count", 0);
        verify(!error.visible);
        verify(!findChild(card, "partySentInvitationsLabel").visible);
    }

    function test_the_keyboard_stays_with_the_invitations() {
        const dee = invited("dee", "Dee");
        const eve = invited("eve", "Eve");
        const fay = invited("fay", "Fay");
        const panel = openParty(jam(), {}, [dee, eve, fay]);
        const card = panel.inviteCard;
        const focused = () => ["dee", "eve", "fay"].filter(id => {
            const button = findChild(card, "partyWithdraw-" + id);
            return button !== null && button.activeFocus;
        }).join();
        tryCompare(card.sentList, "count", 3);
        findChild(card, "partyWithdraw-eve").forceActiveFocus();
        compare(focused(), "eve");

        // Dee leaves the list, and the host's place in it moves up with Eve.
        testCase.have({ [invitationsPath]: [eve, fay] });
        card.refresh();
        tryCompare(card.sentList, "count", 2);
        tryVerify(() => focused() === "eve");

        testCase.server.answer = (method, path) => {
            if (method !== "DELETE") return null;
            const left = testCase.server.data[invitationsPath].filter(person => !path.endsWith("/" + person.userId));
            testCase.have({ [invitationsPath]: left });
            return { ok: true, status: 204, data: null };
        };
        keyClick(Qt.Key_Return);
        tryCompare(card.sentList, "count", 1);
        tryVerify(() => focused() === "fay");
        keyClick(Qt.Key_Return);
        tryCompare(card.sentList, "count", 0);
        tryCompare(card.searchField, "activeFocus", true);
    }

    function test_the_host_hears_that_the_invitations_could_not_be_read() {
        const panel = openParty(jam(), {}, [invited("dee", "Dee")]);
        const card = panel.inviteCard;
        const error = findChild(card, "partySentInvitationsError");
        tryCompare(card.sentList, "count", 1);
        verify(!error.visible);

        testCase.have({ [invitationsPath]: undefined });
        panel.refresh();
        tryCompare(error, "visible", true);
        compare(error.text, "Could not read whom you invited: Not found");

        testCase.have({ [invitationsPath]: [] });
        panel.refresh();
        tryCompare(error, "visible", false);
    }

    function test_a_member_has_the_link_and_nothing_of_the_host() {
        const panel = openParty(jam({ hostUserId: "bo", controlShared: true }), {}, [invited("dee", "Dee")]);
        tryVerify(() => panel.inviteCard.link.address.length > 0);
        compare(testCase.server.sent("GET", invitationsPath).length, 0);
        compare(panel.inviteCard.sentList.count, 0);
        verify(panel.inviteCard.link.copyButton.visible);
        verify(!panel.inviteCard.searchField.visible);
        verify(!panel.endPartyButton.visible);
        verify(!findChild(panel, "partyMemberActions-bo").visible);
        verify(!findChild(panel, "partyQueueHandle-0").visible);
        verify(!findChild(panel, "partyQueueRemove-0").visible);
        verify(panel.skipButton.visible);
        compare(findChild(panel, "partySharedNote").text,
            "Everyone controls playback, so your pause, seek or skip steers the party for everyone.");
    }

    function test_ending_the_party_waits_for_a_yes() {
        const panel = openParty(jam());
        let ended = 0;
        panel.ended.connect(() => ended += 1);
        const dialog = panel.confirmDialog;
        panel.endPartyButton.clicked();
        tryCompare(dialog, "opened", true);
        compare(dialog.title, "End the party?");
        // Return right after the dialog opened must not end it.
        tryCompare(dialog.cancelButton, "activeFocus", true);
        keyClick(Qt.Key_Return);
        tryCompare(dialog, "visible", false);
        compare(testCase.server.sent("DELETE", home).length, 0);

        panel.endPartyButton.clicked();
        tryCompare(dialog, "opened", true);
        keyClick(Qt.Key_Escape);
        tryCompare(dialog, "visible", false);
        compare(testCase.server.sent("DELETE", home).length, 0);

        panel.endPartyButton.clicked();
        tryCompare(dialog, "opened", true);
        click(dialog.confirmButton);
        tryVerify(() => ended === 1);
        compare(testCase.server.sent("DELETE", home).length, 1);
    }

    function test_the_host_confirms_what_happens_to_a_member() {
        const panel = openParty(jam());
        const menu = panel.membersList.menu;
        findChild(panel, "partyMemberActions-bo").clicked();
        tryCompare(menu, "opened", true);
        menu.triggerIndex(0);
        tryCompare(panel.confirmDialog, "opened", true);
        compare(panel.confirmDialog.title, "Make Bo the host?");
        compare(panel.confirmDialog.message, "Bo will steer the party, and you will no longer host it.");
        compare(testCase.server.sent("POST", "/members/transfer-host").length, 0);
        panel.confirmDialog.accept();
        tryVerify(() => testCase.server.sent("POST", "/members/transfer-host").length === 1);
        compare(testCase.server.sent("POST", "/members/transfer-host")[0].body, { newHostUserId: "bo" });
        tryCompare(panel, "pendingAction", "");

        // The party would come straight back from somebody who is away.
        findChild(panel, "partyMemberActions-cy").clicked();
        tryCompare(menu, "opened", true);
        verify(!menu.entryEnabled(menu.model[0]));
        menu.triggerIndex(1);
        tryCompare(panel.confirmDialog, "opened", true);
        compare(panel.confirmDialog.title, "Remove Cy from the party?");
        panel.confirmDialog.reject();
        compare(testCase.server.sent("DELETE", "/members/cy").length, 0);
        findChild(panel, "partyMemberActions-cy").clicked();
        tryCompare(menu, "opened", true);
        menu.triggerIndex(1);
        tryCompare(panel.confirmDialog, "opened", true);
        panel.confirmDialog.accept();
        tryVerify(() => testCase.server.sent("DELETE", "/members/cy").length === 1);
    }

    function test_the_ready_check_counts_and_starts() {
        const waiting = members => jam({ playbackState: "stopped", members: members });
        const panel = openParty(waiting([member("user_anna", "Anna", { role: "host" }), member("bo", "Bo", { loaded: false }),
            member("cy", "Cy", { state: "away" })]));
        const start = findChild(panel, "partyStartButton");
        const anyway = findChild(panel, "partyStartAnywayButton");
        verify(findChild(panel, "partyReadyCard").visible);
        compare(findChild(panel, "partyReadyText").text, "1 of 2 ready");
        verify(!start.enabled);
        verify(anyway.visible);
        click(anyway);
        tryVerify(() => testCase.server.sent("POST", "/commands").length === 1);
        compare(testCase.server.sent("POST", "/commands")[0].body.action, "start");
        tryCompare(panel, "pendingAction", "");

        change(panel, waiting([member("user_anna", "Anna", { role: "host" }), member("bo", "Bo")]));
        compare(findChild(panel, "partyReadyText").text, "2 of 2 ready");
        verify(start.enabled);
        verify(!anyway.visible);
        change(panel, Object.assign(jam({ playbackState: "stopped" }), { stateDeadlineKind: "item_start",
            stateDeadlineAt: new Date(Date.now() + 5000).toISOString() }));
        compare(start.text, "Start now");
        change(panel, jam());
        verify(!findChild(panel, "partyReadyCard").visible);
    }

    function test_the_countdown_runs_and_is_cancelled() {
        const panel = openParty(jam());
        verify(!findChild(panel, "partyCountdownCard").visible);
        change(panel, jam({ stateDeadlineKind: "countdown", stateDeadlineAt: new Date(Date.now() + 4900).toISOString() }));
        tryVerify(() => panel.countdown !== null);
        compare(panel.countdown.title, "Dum Dum Diddle");
        tryCompare(findChild(panel, "partyCountdownText"), "text", "Starts in 4 seconds", 3000);
        click(findChild(panel, "partyCancelCountdownButton"));
        tryVerify(() => testCase.server.sent("POST", "/commands").length === 1);
        compare(testCase.server.sent("POST", "/commands")[0].body.action, "cancel_countdown");
        change(panel, jam());
        tryVerify(() => panel.countdown === null);
    }

    function test_a_dragged_item_moves_at_once_and_goes_back_when_refused() {
        const panel = openParty(jam());
        compare(rowTitles(panel), ["Dum Dum Diddle", "Tiger", "Money, Money, Money"]);
        const list = panel.queueList;
        let answer = null;
        testCase.server.answer = () => answer;
        const drag = (from, to) => {
            const handle = findChild(panel, "partyQueueHandle-" + from);
            const row = list.rowHeight + 2;
            mousePress(handle, 8, 8);
            // Into the lower half of the row that it is to follow.
            const end = 8 + (to - from + 0.4) * row;
            mouseMove(handle, 8, end / 2);
            mouseMove(handle, 8, end);
            verify(findChild(list, "partyQueueDropLine").visible);
            mouseRelease(handle, 8, end);
        };

        answer = { ok: false, status: 409, error: "No", errorReason: "party_ended" };
        drag(0, 2);
        compare(rowTitles(panel), ["Tiger", "Money, Money, Money", "Dum Dum Diddle"]);
        tryVerify(() => panel.actionError.length > 0);
        compare(rowTitles(panel), ["Dum Dum Diddle", "Tiger", "Money, Money, Money"]);

        const moved = jam({ queue: [item("one", "Arrival"), item("three", "Tiger"), item("four", "Money, Money, Money"), item("two", "Dum Dum Diddle")] });
        answer = { ok: true, status: 200, data: { data: { party: moved } } };
        testCase.server.data = Object.assign({}, testCase.server.data, { [home]: moved });
        drag(0, 2);
        tryVerify(() => testCase.server.sent("POST", "/queue/two/move").length === 2);
        compare(testCase.server.sent("POST", "/queue/two/move")[1].body.index, 2);
        tryCompare(panel, "pendingAction", "");
        compare(rowTitles(panel), ["Tiger", "Money, Money, Money", "Dum Dum Diddle"]);
        compare(list.dropGap, -1);
    }

    function test_the_arrow_keys_move_an_item_and_keep_its_handle() {
        const panel = openParty(jam());
        testCase.server.answer = moveInQueue;
        findChild(panel, "partyQueueHandle-1").forceActiveFocus();
        keyClick(Qt.Key_Up);
        compare(rowTitles(panel), ["Tiger", "Dum Dum Diddle", "Money, Money, Money"]);
        verify(findChild(panel, "partyQueueHandle-0").activeFocus);
        tryVerify(() => testCase.server.sent("POST", "/queue/three/move").length === 1);
        compare(testCase.server.sent("POST", "/queue/three/move")[0].body.index, 0);
        tryCompare(panel, "pendingAction", "");
        // The first one goes no further.
        keyClick(Qt.Key_Up);
        compare(testCase.server.sent("POST", "/move").length, 1);
    }

    function test_two_quick_moves_never_show_the_order_between_them() {
        const panel = openParty(jam());
        const order = () => rowTitles(panel).join();
        const seen = [];
        panel.queueList.shownChanged.connect(() => seen.push(order()));
        testCase.server.answer = moveInQueue;
        testCase.server.held = [];
        findChild(panel, "partyQueueHandle-2").forceActiveFocus();
        keyClick(Qt.Key_Up);
        keyClick(Qt.Key_Up);
        tryVerify(() => testCase.server.held.length === 2);
        testCase.server.held[0]();
        tryCompare(panel.queueList, "moves", 1);
        compare(order(), "Money, Money, Money,Dum Dum Diddle,Tiger");
        testCase.server.held[1]();
        tryVerify(() => testCase.server.sent("POST", "/queue/four/move").length === 2);
        tryCompare(panel.queueList, "moves", 0);
        compare(order(), "Money, Money, Money,Dum Dum Diddle,Tiger");
        compare(seen, ["Dum Dum Diddle,Money, Money, Money,Tiger", "Money, Money, Money,Dum Dum Diddle,Tiger"]);
        verify(findChild(panel, "partyQueueHandle-0").activeFocus);
    }

    function test_the_queue_stays_under_a_drag() {
        const panel = openParty(jam());
        const handle = findChild(panel, "partyQueueHandle-0");
        mousePress(handle, 8, 8);
        mouseMove(handle, 8, 40);
        change(panel, jam({ queue: [item("one", "Arrival"), item("three", "Tiger"), item("four", "Money, Money, Money")] }));
        compare(rowTitles(panel).length, 3);
        mouseRelease(handle, 8, 8);
        compare(rowTitles(panel), ["Tiger", "Money, Money, Money"]);
    }

    function test_a_queue_names_who_added_what() {
        const panel = openParty(jam({ queue: [
            item("one", "Arrival"), item("two", "Tiger", { addedBy: null, addedByName: "Eve" }),
            item("three", "Gone", { mediaId: null, subtitle: null })
        ] }));
        compare(findChild(panel, "partyCurrentFacts").text, "ABBA · Added by Anna");
        const facts = index => panel.queueList.listView.itemAtIndex(index).facts;
        compare(facts(0), "ABBA · Added by Eve, a former member");
        compare(facts(1), "Unavailable · Added by Anna");
    }

    function test_a_long_queue_keeps_few_rows() {
        const queue = [item("one", "Arrival")];
        for (let i = 0; i < 500; ++i) queue.push(item("i" + i, "Song " + i));
        const panel = openParty(jam({ queue: queue }));
        compare(panel.queueList.count, 500);
        compare(panel.queueList.height, 8 * 50);
        verify(panel.queueList.listView.contentItem.children.length < 60);
    }

    function test_an_empty_queue_leads_to_the_music() {
        const panel = openParty(jam({ queue: [item("one", "Arrival")] }));
        const add = findChild(panel, "partyAddToQueue");
        verify(add.visible);
        add.clicked();
        change(panel, jam({ kind: "watch_party", queue: [] }));
        add.clicked();
        compare(testCase.router.navigations, ["/music/albums", "/movies"]);
    }

    function test_the_room_of_a_party_opens_from_its_name() {
        const panel = openParty(jam());
        verify(!panel.roomLink.visible);
        change(panel, jam({ roomId: "den", roomName: "Den" }));
        compare(panel.roomLink.text, "Room: Den");
        click(panel.roomLink);
        compare(testCase.router.navigations, ["/party/rooms/den"]);
    }

    function test_a_refused_switch_goes_back() {
        const panel = openParty(jam());
        testCase.server.answer = () => ({ ok: false, status: 409, error: "No", errorReason: "party_ended" });
        panel.sharedControlSwitch.toggle();
        verify(panel.sharedControlSwitch.checked);
        tryCompare(panel.sharedControlSwitch, "checked", false);
        compare(panel.actionError, "The party has ended. Ask the host to start a new one.");
    }

    function test_the_rooms_copy_their_links_and_lead_to_the_invitations() {
        testCase.server.data = {
            "/api/party/rooms": [{ publicId: "den", name: "Den", ownerName: "Anna", runningPartyId: null }],
            "/api/party/rooms/den/members": [],
            "/api/user/settings": [{ key: "party.may_host", value: true }]
        };
        const page = show(roomsComponent);
        tryCompare(page.roomsRepeater, "count", 1);
        const link = page.roomsRepeater.itemAt(0).linkField;
        tryCompare(link, "address", "https://music.baander.app/party/rooms/den");
        link.copyButton.clicked();
        compare(pasted(), "https://music.baander.app/party/rooms/den");
        page.invitationsButton.clicked();
        compare(testCase.router.navigations, ["/party/invitations"]);
    }
}
