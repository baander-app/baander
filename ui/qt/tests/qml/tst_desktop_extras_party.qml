import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopExtrasParty"
    when: windowShown
    width: 1280
    height: 900

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function response(ok, status, data) {
        return { ok: ok, status: status, data: data, error: ok ? "" : "Request failed", errorCode: ok ? "" : "ERR", errorReason: "", retryAfterSeconds: 0, networkError: 0 };
    }

    function errorResponse(status, message, reason) {
        return { ok: false, status: status, data: null, error: message, errorCode: "ERR", errorReason: reason || "", retryAfterSeconds: 0, networkError: 0 };
    }

    function clone(value) {
        return JSON.parse(JSON.stringify(value));
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var calls: []
            property var handler: null
            /** The answers to reads that the test gives out itself, or null while they come at once. */
            property var heldReads: null
            function dispatch(method, path, body, query, callback) {
                const record = { method: method, path: path, body: body || {}, query: query || {} };
                calls = calls.concat([record]);
                let answer = errorResponse(404, "Unexpected " + method + " " + path, "");
                if (handler) answer = handler(method, path, body || {}, query || {}) || answer;
                if (heldReads !== null && method === "GET") heldReads.push(() => callback(answer));
                else if (callback && typeof callback === "function") callback(answer);
            }
            function get(path, callback) { dispatch("GET", path, {}, {}, callback); }
            function getWithQuery(path, query, callback) { dispatch("GET", path, {}, query || {}, callback); }
            function post(path, body, callback) { dispatch("POST", path, body || {}, {}, callback); }
            function patch(path, body, callback) { dispatch("PATCH", path, body || {}, {}, callback); }
            function put(path, body, callback) { dispatch("PUT", path, body || {}, {}, callback); }
            function remove(path, body, callback) { dispatch("DELETE", path, body || {}, {}, callback); }
            function del(path, body, callback) { dispatch("DELETE", path, body || {}, {}, callback); }
        }
    }

    Component {
        id: clientComponent
        ScriptedClient {}
    }

    /** The client core of this account over the routes of `api`. */
    function createClient(api, publicId, guest) {
        const reads = { publicId: publicId || "user-1", guest: guest === true };
        const client = createTemporaryObject(clientComponent, testCase, { server: api, account: reads });
        tryCompare(client, "current", true);
        return client;
    }

    function asked(api, method, path) {
        return api.calls.filter(call => call.method === method && call.path === path);
    }

    function tryAsked(api, method, path, count) {
        tryVerify(() => asked(api, method, path).length >= (count || 1), 5000, method + " " + path);
        return asked(api, method, path);
    }

    Component {
        id: fakeRouterComponent
        QtObject {
            property string path: ""
            property var navigations: []
            function navigate(path) { navigations = navigations.concat([path]); this.path = path; }
            function replace(path) { navigations = navigations.concat([path]); this.path = path; }
        }
    }

    Component {
        id: playbackComponent
        QtObject {
            property string sessionId: ""
            property string mode: "idle"
            property bool connected: true
            readonly property bool playsHere: mode === "following" || mode === "stepped-out"
            property var calls: []
            signal message(string text, string kind)
            function record(call) { calls = calls.concat([call]) }
            function enter(id) { record("enter " + id); sessionId = id; mode = "following" }
            function follow(id) { record("follow " + id); sessionId = id; mode = "standby" }
            function playHere() { record("playHere"); mode = "following" }
            function stepOut() { record("stepOut"); mode = "stepped-out" }
            function backToParty() { record("backToParty"); mode = "following" }
            function leave() { record("leave") }
        }
    }

    Component {
        id: controllerComponent
        QtObject { property var party: null }
    }

    Component {
        id: invitationsComponent
        PartyInvitationsPage {}
    }

    Component {
        id: roomsComponent
        PartyRoomsPage {}
    }

    Component {
        id: linkComponent
        PartyLinkPage {}
    }

    Component {
        id: roomComponent
        PartyRoomPage {}
    }

    Component {
        id: sessionComponent
        PartySessionPanel {}
    }

    function test_invitations_load_join_error_and_empty() {
        const api = create(fakeApiComponent);
        const router = create(fakeRouterComponent);
        let invitations = [
            { partyId: "party-1", kind: "watch_party", hostDisplayName: "Host Alice", invitedAt: "2026-01-01T00:00:00Z" }
        ];
        let joinFails = false;
        let invitationLoads = 0;
        api.handler = function(method, path, body) {
            if (method === "GET" && path === "/api/party/sessions/invitations") {
                invitationLoads += 1;
                return response(true, 200, { data: invitations });
            }
            if (method === "POST" && path === "/api/party/sessions/party-1/join") {
                if (joinFails) return errorResponse(409, "Forbidden", "party_ended");
                invitations = [];
                return response(true, 200, { data: {} });
            }
            return errorResponse(404, "unexpected");
        };
        const page = create(invitationsComponent, { client: createClient(api), router: router });
        verify(page !== null);
        compare(page.routeName, "party.invitations");
        tryCompare(page, "state", "ready");
        compare(page.invitations.length, 1);
        compare(page.invitationsRepeater.count, 1);
        compare(page.emptyState.visible, false);
        verify(page.loadingSpinner !== null);

        compare(page.invitationsRepeater.itemAt(0).invitationData.hostLine, "Hosted by Host Alice");

        page.joinInvitation(page.invitations[0]);
        tryAsked(api, "POST", "/api/party/sessions/party-1/join");
        tryVerify(() => router.navigations.length > 0);
        compare(router.navigations.length, 1);
        compare(router.navigations[0], "/party/party-1");

        invitations = [{ partyId: "party-1", kind: "jam", hostDisplayName: "Host Alice", invitedAt: "2026-01-01T00:00:00Z" }];
        joinFails = true;
        page.load();
        tryVerify(() => page.state === "ready" && page.invitations.length === 1);
        const loadsBefore = invitationLoads;
        page.joinInvitation(page.invitations[0]);
        tryCompare(page, "actionError", "Could not join the party: The party has ended. Ask the host to start a new one.");
        compare(page.lastErrorReason, "party_ended");
        tryVerify(() => invitationLoads > loadsBefore);
        compare(router.navigations.length, 1);

        invitations = [];
        page.load();
        tryVerify(() => page.state === "ready" && page.invitations.length === 0);
        compare(page.emptyState.visible, true);
        compare(page.invitationsRepeater.count, 0);
    }

    function test_an_invitation_is_declined_or_stays_with_the_reason() {
        const api = create(fakeApiComponent);
        let invitations = [
            { partyId: "party-1", kind: "watch_party", hostDisplayName: "Alice", invitedAt: "2026-01-01T00:00:00Z" },
            { partyId: "party-2", kind: "jam", hostDisplayName: "Bob", invitedAt: "2026-01-01T00:00:00Z" }
        ];
        let failing = true;
        api.handler = function(method, path) {
            if (method === "GET" && path === "/api/party/sessions/invitations") return response(true, 200, { data: invitations });
            if (method !== "DELETE" || path !== "/api/party/sessions/invitations/party-1") return errorResponse(404, "unexpected");
            if (failing) return errorResponse(503, "The server is busy.", "");
            invitations = invitations.slice(1);
            return response(true, 204, null);
        };
        const page = create(invitationsComponent, { client: createClient(api), router: create(fakeRouterComponent) });
        tryCompare(page.invitationsRepeater, "count", 2);
        const decline = findChild(page, "partyInvitationDecline-party-1");
        compare(decline.text, "Decline");
        compare(decline.Accessible.name, "Decline: Hosted by Alice");

        decline.clicked();
        tryVerify(() => page.actionError.startsWith("Could not decline the invitation: "));
        compare(page.invitationsRepeater.count, 2);
        verify(findChild(page, "partyInvitationDecline-party-1").enabled);

        failing = false;
        api.heldReads = [];
        findChild(page, "partyInvitationDecline-party-1").clicked();
        tryVerify(() => api.heldReads.length > 0);
        // The list still shows the answered row, which takes no second answer.
        compare(page.invitationsRepeater.count, 2);
        verify(!findChild(page, "partyInvitationDecline-party-1").enabled);
        verify(!findChild(page, "partyInvitationJoin-party-1").enabled);
        const reads = api.heldReads;
        api.heldReads = null;
        for (const answer of reads) answer();
        tryCompare(page.invitationsRepeater, "count", 1);
        verify(findChild(page, "partyInvitationDecline-party-2").enabled);
        compare(page.actionError, "");
        compare(page.invitations[0].partyId, "party-2");
        compare(asked(api, "DELETE", "/api/party/sessions/invitations/party-1").length, 2);
    }

    function test_a_declined_party_link_still_offers_to_join() {
        const api = create(fakeApiComponent);
        let preview = {
            publicId: "party-1", kind: "jam", hostDisplayName: "Alice", status: "invited", invitation: "open",
            barSource: null, recap: false, endedByAdministrator: false, requestExpiresAt: null
        };
        api.handler = function(method, path) {
            if (method === "GET" && path === "/api/party/sessions/party-1/preview") return response(true, 200, { data: preview });
            if (method !== "DELETE" || path !== "/api/party/sessions/invitations/party-1") return errorResponse(404, "unexpected");
            preview = Object.assign({}, preview, { invitation: "declined" });
            return response(true, 204, null);
        };
        const page = create(linkComponent, { client: createClient(api), router: create(fakeRouterComponent), params: { publicId: "party-1" } });
        tryCompare(page, "state", "ready");
        const panel = page.standingPanel;
        verify(panel.declineButton.visible);
        panel.declineButton.clicked();
        tryCompare(panel, "message", "You declined this invitation. You can still join while the party runs.");
        verify(!panel.declineButton.visible);
        verify(panel.joinButton.visible);
        verify(panel.joinButton.enabled);
        verify(panel.joinButton.activeFocus);
    }

    function test_rooms_create_rename_delete_members_and_permissions() {
        const api = create(fakeApiComponent);
        const router = create(fakeRouterComponent);
        let mayHost = true;
        let rooms = [
            { publicId: "room-1", name: "Friday", ownerUserId: "user-1", ownerName: "Alice", runningPartyId: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z" }
        ];
        let members = {
            "room-1": [{ userId: "user-2", displayName: "Bob", rememberedAt: "2026-01-01T00:00:00Z" }]
        };
        let nextRoom = 2;
        api.handler = function(method, path, body) {
            if (method === "GET" && path === "/api/user/settings") {
                return response(true, 200, { data: [{ key: "party.may_host", value: mayHost, editable: false, source: "default" }] });
            }
            if (method === "GET" && path === "/api/party/rooms") return response(true, 200, { data: rooms });
            if (method === "GET" && path === "/api/party/rooms/room-1/members") return response(true, 200, { data: members["room-1"] });
            if (method === "GET" && path === "/api/party/rooms/room-2/members") return response(true, 200, { data: members["room-2"] || [] });
            if (method === "POST" && path === "/api/party/rooms") {
                if (!mayHost) return errorResponse(409, "Forbidden", "party_may_not_host");
                const room = { publicId: "room-" + nextRoom, name: body.name, ownerUserId: "user-1", ownerName: "Alice", runningPartyId: null, createdAt: "2026-01-02T00:00:00Z", updatedAt: "2026-01-02T00:00:00Z" };
                nextRoom += 1;
                rooms = rooms.concat([room]);
                members[room.publicId] = [];
                return response(true, 201, { data: room });
            }
            if (method === "PATCH" && path === "/api/party/rooms/room-1") {
                rooms[0] = clone(rooms[0]);
                rooms[0].name = body.name;
                return response(true, 200, { data: rooms[0] });
            }
            if (method === "DELETE" && path === "/api/party/rooms/room-1/members/user-2") {
                members["room-1"] = [];
                return response(true, 204, null);
            }
            if (method === "DELETE" && path.indexOf("/api/party/rooms/room-") === 0) {
                const id = path.split("/")[4];
                rooms = rooms.filter(function(room) { return room.publicId !== id; });
                return response(true, 204, null);
            }
            return errorResponse(404, "Unexpected " + method + " " + path);
        };
        const page = create(roomsComponent, { client: createClient(api), router: router });
        verify(page !== null);
        compare(page.routeName, "party.rooms");
        tryCompare(page, "mayHost", true);
        compare(page.hostingPermissionState, "ready");
        tryCompare(page, "roomsState", "ready");
        compare(page.rooms.length, 1);
        compare(page.roomsRepeater.count, 1);
        tryVerify(() => page.roomsRepeater.itemAt(0).roomMembers.length === 1);

        page.newRoomName = "Saturday";
        page.createRoom("Saturday");
        const createCall = tryAsked(api, "POST", "/api/party/rooms")[0];
        compare(createCall.body.name, "Saturday");
        tryVerify(() => page.rooms.length === 2);
        compare(page.roomsRepeater.count, 2);
        compare(page.newRoomName, "");
        verify(page.notice.indexOf("created") >= 0);

        page.beginRename(page.rooms[0]);
        compare(page.renamingRoomId, "room-1");
        compare(page.renameText, "Friday");
        page.renameText = "Friday Night";
        page.submitRename();
        const renameCall = tryAsked(api, "PATCH", "/api/party/rooms/room-1")[0];
        compare(renameCall.body.name, "Friday Night");
        tryVerify(() => page.rooms[0].name === "Friday Night");
        compare(page.renamingRoomId, "");
        verify(page.notice.indexOf("renamed") >= 0);

        tryVerify(() => page.roomsRepeater.itemAt(0).roomMembers.length === 1);
        page.forgetRoomMember("room-1", "user-2");
        tryAsked(api, "DELETE", "/api/party/rooms/room-1/members/user-2");
        tryVerify(() => page.roomsRepeater.itemAt(0).roomMembers.length === 0);
        verify(page.notice.indexOf("forgotten") >= 0);

        const createdRoom = page.rooms[1];
        page.askDelete(createdRoom);
        compare(page.deleteDialogOpen, true);
        page.confirmDelete();
        compare(page.deleteDialogOpen, false);
        tryAsked(api, "DELETE", "/api/party/rooms/room-2");
        tryVerify(() => page.rooms.length === 1);
        verify(page.notice.indexOf("deleted") >= 0);

        page.createRoom("  ");
        compare(page.actionError, "Enter a room name.");

        mayHost = false;
        const refused = create(roomsComponent, { client: createClient(api), router: router });
        tryCompare(refused, "hostingPermissionState", "ready");
        compare(refused.mayHost, false);
        verify(!refused.createRoomButton.visible);
        const created = asked(api, "POST", "/api/party/rooms").length;
        refused.createRoom("No Permission");
        compare(refused.actionError, "You may not host parties. Ask an administrator for permission, or join a party someone else hosts.");

        mayHost = true;
        const guest = create(roomsComponent, { client: createClient(api, "guest-1", true), router: router });
        tryCompare(guest, "isGuest", true);
        compare(guest.mayHost, false);
        compare(guest.hostingPermissionState, "ready");
        guest.createRoom("Guest Room");
        compare(guest.actionError, "Guest accounts cannot host parties.");
        compare(asked(api, "POST", "/api/party/rooms").length, created);
    }

    function test_link_standings_join_ask_cancel_barred_and_404() {
        const router = create(fakeRouterComponent);
        let preview = {
            publicId: "party-1", kind: "jam", hostDisplayName: "Host Alice", status: "invited",
            barSource: null, recap: false, endedByAdministrator: false, requestExpiresAt: null
        };
        let party = {
            publicId: "party-1", kind: "jam", hostUserId: "user-host", controlShared: false,
            waitForEveryone: false, playbackState: "playing", revision: 1,
            currentItem: { publicId: "item-1", mediaKind: "song", mediaId: "song-1", state: "played", duration: 180 },
            members: [{ publicId: "m-1", userId: "user-host", displayName: "Host Alice", role: "host", state: "following", loaded: true, syncHealth: "in_sync" }],
            queue: []
        };
        const api = create(fakeApiComponent);
        api.handler = function(method, path, body) {
            if (method === "GET" && path === "/api/party/sessions/party-1/preview") return response(true, 200, { data: preview });
            if (method === "POST" && path === "/api/party/sessions/party-1/join") {
                preview = clone(preview);
                preview.status = "member";
                return response(true, 200, { data: {} });
            }
            if (method === "GET" && path === "/api/party/sessions/party-1") return response(true, 200, { data: party });
            if (method === "GET" && path === "/api/party/sessions/party-1/requests/") return response(true, 200, { data: [] });
            if (method === "POST" && path === "/api/party/sessions/party-1/requests/") {
                preview = clone(preview);
                preview.status = "requested";
                preview.requestExpiresAt = "2099-01-01T00:00:00Z";
                return response(true, 200, { data: preview });
            }
            if (method === "DELETE" && path === "/api/party/sessions/party-1/requests/me") {
                preview = clone(preview);
                preview.status = "can_ask";
                preview.requestExpiresAt = null;
                return response(true, 204, null);
            }
            if (method === "GET" && path === "/api/party/sessions/missing/preview") return errorResponse(404, "Not found", "");
            return errorResponse(404, "Unexpected " + method + " " + path);
        };
        const client = createClient(api);
        const page = create(linkComponent, { client: client, router: router, params: { publicId: "party-1" } });
        verify(page !== null);
        compare(page.routeName, "party.link");
        tryCompare(page, "state", "ready");
        compare(page.preview.status, "invited");
        compare(page.standingPanel.status, "invited");
        verify(page.standingPanel.joinButton.visible);
        verify(!page.standingPanel.askButton.visible);

        compare(asked(api, "GET", "/api/party/sessions/party-1").length, 0);
        page.standingPanel.joinParty();
        tryAsked(api, "POST", "/api/party/sessions/party-1/join");
        tryCompare(page.standingPanel, "status", "member");
        verify(page.standingPanel.sessionPanel.visible);
        tryCompare(page.standingPanel.sessionPanel, "state", "ready");
        compare(page.standingPanel.sessionPanel.party.publicId, "party-1");

        preview = { publicId: "party-1", kind: "jam", hostDisplayName: "Host Alice", status: "can_ask", barSource: null, recap: false, endedByAdministrator: false, requestExpiresAt: null };
        page.loadPreview(false);
        tryCompare(page.standingPanel, "status", "can_ask");
        verify(!page.standingPanel.joinButton.visible);
        verify(page.standingPanel.askButton.visible);
        page.standingPanel.askToJoin();
        tryAsked(api, "POST", "/api/party/sessions/party-1/requests/");
        tryCompare(page.standingPanel, "status", "requested");
        verify(page.standingPanel.cancelRequestButton.visible);
        page.standingPanel.cancelRequest();
        tryAsked(api, "DELETE", "/api/party/sessions/party-1/requests/me");
        tryCompare(page.standingPanel, "status", "can_ask");

        preview = { publicId: "party-1", kind: "watch_party", hostDisplayName: "Host Alice", status: "barred", barSource: "declined_by_host", recap: false, endedByAdministrator: false, requestExpiresAt: null };
        page.loadPreview(false);
        tryVerify(() => page.standingPanel.message.indexOf("declined") >= 0);
        preview.barSource = "removed_by_host";
        page.loadPreview(false);
        tryVerify(() => page.standingPanel.message.indexOf("host removed") >= 0);
        preview.barSource = "removed_by_administrator";
        page.loadPreview(false);
        tryVerify(() => page.standingPanel.message.indexOf("administrator removed") >= 0);

        const missingPage = create(linkComponent, { client: client, router: router, params: { publicId: "missing" } });
        tryCompare(missingPage, "state", "error");
        compare(missingPage.errorNotFound, true);
        verify(missingPage.errorState.visible);
    }

    function test_link_ended_recap_and_save_as_playlist() {
        const api = create(fakeApiComponent);
        const router = create(fakeRouterComponent);
        const preview = {
            publicId: "party-1", kind: "jam", hostDisplayName: "Host Alice", status: "ended",
            barSource: null, recap: true, endedByAdministrator: false, requestExpiresAt: null
        };
        const recap = {
            publicId: "party-1", kind: "jam", endedAt: "2026-01-01T00:00:00Z",
            items: [
                { publicId: "item-1", mediaKind: "song", mediaId: "song-1", state: "played", title: "Played Song", subtitle: "Artist", addedBy: "user-1", addedByName: "Host" },
                { publicId: "item-2", mediaKind: "song", mediaId: "song-2", state: "skipped", title: "Skipped Song", subtitle: "Artist", addedBy: null, addedByName: null },
                { publicId: "item-3", mediaKind: "song", mediaId: null, state: "played", title: "Missing Song", subtitle: null, addedBy: "user-1", addedByName: "Host" }
            ]
        };
        api.handler = function(method, path, body) {
            if (method === "GET" && path === "/api/party/sessions/party-1/preview") return response(true, 200, { data: preview });
            if (method === "GET" && path === "/api/party/sessions/party-1/recap") return response(true, 200, { data: recap });
            if (method === "POST" && path === "/api/party/sessions/party-1/recap/playlist") {
                return response(true, 201, { data: { playlistId: "pl-1", saved: ["item-1"], unavailable: ["item-3"] } });
            }
            return errorResponse(404, "Unexpected " + method + " " + path);
        };
        const page = create(linkComponent, { client: createClient(api), router: router, params: { publicId: "party-1" } });
        tryCompare(page.standingPanel, "status", "ended");
        verify(page.standingPanel.showRecapButton.visible);
        page.standingPanel.requestRecap();
        compare(page.recapMode, true);
        verify(page.recapPanel.visible);
        tryCompare(page.recapPanel, "state", "ready");
        compare(page.recapPanel.items.length, 3);
        compare(page.recapPanel.itemsRepeater.count, 3);
        compare(page.recapPanel.markText(page.recapPanel.items[0]), "");
        compare(page.recapPanel.markText(page.recapPanel.items[1]), "Skipped");
        compare(page.recapPanel.markText(page.recapPanel.items[2]), "Unavailable");
        verify(page.recapPanel.canSavePlaylist);

        page.recapPanel.playlistName = "Mix";
        page.recapPanel.savePlaylist("Mix");
        const saveCall = tryAsked(api, "POST", "/api/party/sessions/party-1/recap/playlist")[0];
        compare(saveCall.body.name, "Mix");
        tryVerify(() => page.recapPanel.savedResult !== null);
        compare(page.recapPanel.savedResult.playlistId, "pl-1");
        compare(page.recapPanel.canSavePlaylist, false);
        verify(page.recapPanel.notice.indexOf("1 song") >= 0);

        page.closeRecap();
        compare(page.recapMode, false);
        compare(page.preview.status, "ended");
    }

    function test_room_preview_waiting_owner_recaps_and_running_party() {
        const api = create(fakeApiComponent);
        const router = create(fakeRouterComponent);
        let roomPreview = { publicId: "room-1", name: "Friday Room", ownerName: "Alice", status: "waiting", party: null };
        let partyPreview = {
            publicId: "party-9", kind: "watch_party", hostDisplayName: "Alice", status: "can_ask",
            barSource: null, recap: false, endedByAdministrator: false, requestExpiresAt: null
        };
        const recap = { publicId: "past-1", kind: "watch_party", endedAt: "2026-01-01T00:00:00Z", items: [] };
        api.handler = function(method, path, body) {
            if (method === "GET" && path === "/api/party/rooms/room-1/preview") return response(true, 200, { data: roomPreview });
            if (method === "GET" && path === "/api/party/rooms/room-1/recaps") {
                return response(true, 200, { data: [{ publicId: "past-1", kind: "watch_party", startedAt: "2026-01-01T00:00:00Z", endedAt: "2026-01-01T01:00:00Z", endedByAdministrator: false }] });
            }
            if (method === "GET" && path === "/api/party/sessions/past-1/recap") return response(true, 200, { data: recap });
            if (method === "GET" && path === "/api/user/settings") return response(true, 200, { data: [{ key: "party.may_host", value: true }] });
            if (method === "GET" && path === "/api/party/rooms") return response(true, 200, { data: [{ publicId: "room-1", name: "Friday Room", ownerUserId: "user-1", ownerName: "Alice", runningPartyId: null }] });
            return errorResponse(404, "Unexpected " + method + " " + path);
        };
        const page = create(roomComponent, { client: createClient(api), router: router, params: { publicId: "room-1" } });
        verify(page !== null);
        compare(page.routeName, "party.room");
        tryCompare(page, "state", "ready");
        compare(page.room.name, "Friday Room");
        compare(page.roomRunning, false);
        verify(page.waitingCard.visible);
        tryCompare(page, "ownedRoom", true);
        verify(page.ownerHint.visible);
        tryCompare(page, "recapsState", "ready");
        compare(page.recaps.length, 1);
        compare(page.recapsRepeater.count, 1);

        page.showRecap(page.recaps[0]);
        compare(page.recapMode, true);
        verify(page.recapPanel.visible);
        tryCompare(page.recapPanel, "state", "ready");
        compare(page.recapPanel.recap.kind, "watch_party");
        verify(!page.recapPanel.canSavePlaylist);
        page.closeRecap();
        compare(page.recapMode, false);

        roomPreview = { publicId: "room-1", name: "Friday Room", ownerName: "Alice", status: "running", party: partyPreview };
        page.loadPreview(false);
        tryCompare(page, "roomRunning", true);
        verify(!page.waitingCard.visible);
        verify(page.standingPanel.visible);
        compare(page.standingPanel.status, "can_ask");
        verify(page.standingPanel.askButton.visible);
    }

    function sampleHostParty() {
        return {
            publicId: "party-2", kind: "jam", hostUserId: "host-1", controlShared: false,
            waitForEveryone: false, playbackState: "playing", revision: 3,
            currentItem: { publicId: "item-current", mediaKind: "song", mediaId: "song-1", state: "played", duration: 200 },
            members: [
                { publicId: "m-1", userId: "host-1", displayName: "Host", role: "host", state: "following", syncHealth: "in_sync", loaded: true },
                { publicId: "m-2", userId: "member-2", displayName: "Member", role: "member", state: "following", syncHealth: null, loaded: false },
                { publicId: "m-3", userId: "away-3", displayName: "Away", role: "member", state: "away", syncHealth: null, loaded: false }
            ],
            queue: [
                { publicId: "item-current", mediaKind: "song", mediaId: "song-1", state: "played", title: "Current Song", subtitle: "Artist", addedBy: "host-1", addedByName: "Host" },
                { publicId: "item-wait-1", mediaKind: "song", mediaId: "song-2", state: "queued", title: "Waiting One", subtitle: "Artist", addedBy: "host-1", addedByName: "Host" },
                { publicId: "item-wait-2", mediaKind: "song", mediaId: "song-3", state: "queued", title: "Waiting Two", subtitle: "Artist", addedBy: "host-1", addedByName: "Host" }
            ]
        };
    }

    function test_session_host_controls_queue_requests_and_step_out_return() {
        const api = create(fakeApiComponent);
        let party = sampleHostParty();
        let requests = [{ userId: "req-1", displayName: "Requester", requestedAt: "2026-01-01T00:00:00Z", expiresAt: "2026-01-01T00:15:00Z" }];
        const commands = [];
        api.handler = function(method, path, body) {
            if (method === "GET" && path === "/api/party/sessions/party-2") return response(true, 200, { data: party });
            if (method === "GET" && path === "/api/party/sessions/party-2/requests/") return response(true, 200, { data: requests });
            if (method === "POST" && path === "/api/party/sessions/party-2/commands") {
                commands.push(body);
                if (body.action === "set_shared_control") {
                    party = clone(party);
                    party.controlShared = body.enabled;
                }
                return response(true, 200, { data: { requestId: body.requestId, revision: party.revision + 1, party: party } });
            }
            if (method === "POST" && path === "/api/party/sessions/party-2/requests/req-1/admit") {
                requests = [];
                return response(true, 204, null);
            }
            if (method === "POST" && path === "/api/party/sessions/party-2/requests/req-1/decline") {
                requests = [];
                return response(true, 204, null);
            }
            if (method === "POST" && path === "/api/party/sessions/party-2/members/transfer-host") {
                return response(true, 200, { data: { party: party } });
            }
            if (method === "DELETE" && path === "/api/party/sessions/party-2/members/away-3") {
                party = clone(party);
                party.members = party.members.filter(function(member) { return member.userId !== "away-3"; });
                return response(true, 204, null);
            }
            if (method === "POST" && path === "/api/party/sessions/party-2/step-out") {
                party = clone(party);
                for (let i = 0; i < party.members.length; ++i) {
                    if (party.members[i].userId === "host-1") party.members[i].state = "stepped_out";
                }
                return response(true, 200, { data: { requestId: body.requestId, revision: party.revision + 1, party: party } });
            }
            if (method === "POST" && path === "/api/party/sessions/party-2/return") {
                party = clone(party);
                for (let i = 0; i < party.members.length; ++i) {
                    if (party.members[i].userId === "host-1") party.members[i].state = "following";
                }
                return response(true, 200, { data: { requestId: body.requestId, revision: party.revision + 1, party: party } });
            }
            if (method === "POST" && path.indexOf("/api/party/sessions/party-2/queue/") === 0) {
                return response(true, 200, { data: { requestId: body.requestId, revision: party.revision + 1, party: party } });
            }
            if (method === "DELETE" && path === "/api/party/sessions/party-2") return response(true, 200, { data: {} });
            if (method === "POST" && path === "/api/party/sessions/party-2/leave") return response(true, 200, { data: {} });
            return errorResponse(404, "Unexpected " + method + " " + path);
        };
        const panel = create(sessionComponent, { client: createClient(api, "host-1"), sessionId: "party-2" });
        verify(panel !== null);
        tryCompare(panel, "isHost", true);
        compare(panel.state, "ready");
        compare(panel.hasControl, true);
        compare(panel.membersList.count, 3);
        compare(panel.queueList.count, 2);
        tryCompare(panel.requestsRepeater, "count", 1);
        verify(panel.sharedControlSwitch !== null);
        verify(panel.endPartyButton !== null);

        const command = action => commands.find(sent => sent.action === action);
        panel.setSharedControl(true);
        tryVerify(() => panel.party.controlShared);
        compare(command("set_shared_control").enabled, true);
        verify(String(command("set_shared_control").requestId).length > 0);
        compare(panel.notice, "");

        panel.setWaitForEveryone(true);
        tryVerify(() => command("set_wait_for_everyone") !== undefined);
        compare(command("set_wait_for_everyone").enabled, true);

        panel.skipItem();
        tryVerify(() => command("skip") !== undefined);

        panel.moveWaitingItem("item-wait-2", -1);
        const move = tryAsked(api, "POST", "/api/party/sessions/party-2/queue/item-wait-2/move")[0];
        compare(move.body.index, 0);
        verify(String(move.body.requestId).length > 0);

        panel.removeQueueItem("item-wait-1");
        tryAsked(api, "POST", "/api/party/sessions/party-2/queue/item-wait-1/remove");

        panel.admitRequest("req-1");
        tryAsked(api, "POST", "/api/party/sessions/party-2/requests/req-1/admit");
        tryVerify(() => panel.joinRequests.length === 0);

        requests = [{ userId: "req-2", displayName: "Requester 2", requestedAt: "2026-01-01T00:00:00Z", expiresAt: "2026-01-01T00:15:00Z" }];
        panel.refresh();
        tryVerify(() => panel.joinRequests.length === 1);
        panel.declineRequest("req-2");
        tryAsked(api, "POST", "/api/party/sessions/party-2/requests/req-2/decline");

        panel.transferHost("member-2");
        compare(tryAsked(api, "POST", "/api/party/sessions/party-2/members/transfer-host")[0].body.newHostUserId, "member-2");
        panel.transferHost("away-3");
        verify(panel.actionError.indexOf("away") >= 0);
        panel.transferHost("host-1");
        verify(panel.actionError.length > 0);
        panel.removeMember("host-1");
        verify(panel.actionError.indexOf("cannot remove") >= 0);

        panel.removeMember("away-3");
        tryAsked(api, "DELETE", "/api/party/sessions/party-2/members/away-3");
        tryVerify(() => panel.members.length === 2);

        panel.stepOut();
        const step = tryAsked(api, "POST", "/api/party/sessions/party-2/step-out")[0];
        verify(String(step.body.requestId).length > 0);
        tryVerify(() => panel.me.state === "stepped_out");
        verify(panel.returnButton.visible);
        panel.returnToParty();
        tryAsked(api, "POST", "/api/party/sessions/party-2/return");
        tryVerify(() => panel.me.state === "following");

        let ended = 0;
        let left = 0;
        panel.ended.connect(function() { ended += 1; });
        panel.sessionLeft.connect(function() { left += 1; });
        panel.endParty();
        tryVerify(() => ended === 1);
        compare(asked(api, "DELETE", "/api/party/sessions/party-2").length, 1);
        panel.leaveParty();
        tryVerify(() => left === 1);
        compare(asked(api, "POST", "/api/party/sessions/party-2/leave").length, 1);
    }

    function memberPanel(playback) {
        const api = create(fakeApiComponent);
        api.handler = function(method, path) {
            if (method === "GET" && path === "/api/party/sessions/party-2") return response(true, 200, { data: sampleHostParty() });
            return errorResponse(404, "Unexpected " + method + " " + path);
        };
        const panel = create(sessionComponent, {
            client: createClient(api, "member-2"), sessionId: "party-2", controller: create(controllerComponent, { party: playback })
        });
        tryVerify(() => panel.me !== null);
        return panel;
    }

    function test_the_panel_plays_the_party_here_and_steps_out_of_it() {
        const playback = create(playbackComponent, { sessionId: "party-2", mode: "elsewhere" });
        const panel = memberPanel(playback);
        verify(panel.playHereButton.visible);
        compare(findChild(panel, "partyPlaysWhere").text, "The party is playing on another of your devices.");
        verify(!findChild(panel, "partyReconnecting").visible);
        playback.connected = false;
        verify(!panel.playHereButton.enabled);
        verify(findChild(panel, "partyReconnecting").visible);
        playback.connected = true;

        panel.playHereButton.clicked();
        verify(!panel.playHereButton.visible);
        panel.stepOutButton.clicked();
        verify(!panel.stepOutButton.visible);
        panel.returnButton.clicked();
        verify(panel.stepOutButton.visible);
        compare(playback.calls, ["playHere", "stepOut", "backToParty"]);
        // The playback told the party itself.
        verify(!panel.client.server.calls.some(call => call.method === "POST"));
    }

    function test_leaving_ends_playback_here_before_the_page_closes() {
        const playback = create(playbackComponent, { sessionId: "party-2", mode: "following" });
        const panel = memberPanel(playback);
        let left = 0;
        panel.sessionLeft.connect(() => left += 1);
        panel.leaveButton.clicked();
        compare(playback.calls, ["leave"]);
        compare(left, 0);
        verify(!panel.leaveButton.enabled);
        playback.message("Leaving the party failed.", "error");
        verify(panel.leaveButton.enabled);
        panel.leaveButton.clicked();
        playback.sessionId = "";
        compare(left, 1);
    }

    function test_a_party_joined_on_another_device_is_followed_from_its_page() {
        const playback = create(playbackComponent);
        const panel = memberPanel(playback);
        compare(playback.calls, ["follow party-2"]);
        verify(panel.playHereButton.visible);
        compare(findChild(panel, "partyPlaysWhere").text, "The party is not playing on any of your devices.");
    }

    function test_an_accepted_invitation_plays_the_party_here() {
        const playback = create(playbackComponent);
        const controller = create(controllerComponent, { party: playback });
        const api = create(fakeApiComponent);
        api.handler = function(method, path) {
            if (path === "/api/party/sessions/invitations") {
                return response(true, 200, { data: [{ partyId: "party-1", kind: "jam", hostDisplayName: "Host Alice" }] });
            }
            if (path === "/api/party/sessions/party-1/preview") {
                return response(true, 200, { data: { publicId: "party-1", kind: "jam", hostDisplayName: "Host Alice", status: "invited" } });
            }
            if (method === "POST" && path === "/api/party/sessions/party-1/join") return response(true, 200, { data: {} });
            return errorResponse(404, "Unexpected " + method + " " + path);
        };
        const client = createClient(api);
        const router = create(fakeRouterComponent);
        const invitations = create(invitationsComponent, { client: client, router: router, controller: controller });
        tryVerify(() => invitations.invitations.length === 1);
        invitations.joinInvitation(invitations.invitations[0]);
        tryVerify(() => playback.calls.length === 1);
        compare(playback.calls, ["enter party-1"]);

        playback.calls = [];
        playback.sessionId = "";
        const link = create(linkComponent, { client: client, router: router, controller: controller, params: { publicId: "party-1" } });
        tryVerify(() => link.standingPanel.joinButton.visible);
        link.standingPanel.joinButton.clicked();
        tryVerify(() => playback.calls.length === 1);
        compare(playback.calls, ["enter party-1"]);
    }

    function test_session_non_host_and_guest_rules() {
        const api = create(fakeApiComponent);
        let party = sampleHostParty();
        api.handler = function(method, path, body) {
            if (method === "GET" && path === "/api/party/sessions/party-2") return response(true, 200, { data: party });
            if (method === "GET" && path === "/api/party/sessions/party-2/requests/") return response(true, 200, { data: [] });
            if (method === "POST" && path === "/api/party/sessions/party-2/step-out") {
                party = clone(party);
                for (let i = 0; i < party.members.length; ++i) {
                    if (party.members[i].userId === "member-2") party.members[i].state = "stepped_out";
                }
                return response(true, 200, { data: { requestId: body.requestId, revision: party.revision + 1, party: party } });
            }
            if (method === "POST" && path === "/api/party/sessions/party-2/return") {
                party = clone(party);
                for (let i = 0; i < party.members.length; ++i) {
                    if (party.members[i].userId === "member-2") party.members[i].state = "following";
                }
                return response(true, 200, { data: { requestId: body.requestId, revision: party.revision + 1, party: party } });
            }
            return errorResponse(404, "Unexpected " + method + " " + path);
        };
        const panel = create(sessionComponent, { client: createClient(api, "member-2"), sessionId: "party-2" });
        tryVerify(() => panel.me !== null);
        compare(panel.state, "ready");
        compare(panel.isHost, false);
        compare(panel.hasControl, false);
        compare(panel.requestsRepeater.count, 0);
        panel.skipItem();
        verify(panel.actionError.indexOf("Only the party host") >= 0);
        panel.setSharedControl(true);
        verify(panel.actionError.indexOf("Only the party host") >= 0);
        panel.admitRequest("req-1");
        verify(panel.actionError.indexOf("Only the party host") >= 0);
        panel.removeQueueItem("item-wait-1");
        verify(panel.actionError.indexOf("Only the party host") >= 0);
        panel.transferHost("host-1");
        verify(panel.actionError.indexOf("Only the party host") >= 0);
        panel.removeMember("away-3");
        verify(panel.actionError.indexOf("Only the party host") >= 0);
        panel.endParty();
        verify(panel.actionError.indexOf("Only the party host") >= 0);
        verify(!api.calls.some(function(c) { return c.path.indexOf("/commands") >= 0 || c.path.indexOf("/requests/req-1") >= 0; }));

        panel.stepOut();
        tryVerify(() => panel.me.state === "stepped_out");
        verify(panel.returnButton.visible);
        panel.stepOut();
        verify(panel.actionError.indexOf("already stepped out") >= 0);
        panel.returnToParty();
        tryVerify(() => panel.me.state === "following");
        panel.returnToParty();
        verify(panel.actionError.indexOf("not stepped out") >= 0);

        const guestPanel = create(sessionComponent, { client: createClient(api, "host-1", true), sessionId: "party-2" });
        tryVerify(() => guestPanel.me !== null);
        guestPanel.setSharedControl(true);
        verify(guestPanel.actionError.indexOf("Guest accounts") >= 0);
        guestPanel.endParty();
        verify(guestPanel.actionError.indexOf("Guest accounts") >= 0);
    }
}
