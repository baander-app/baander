import QtQuick
import Baander.Desktop.Components

/**
 * Party menu entries for one media item: Start a jam/watch party when the member may host,
 * a room submenu when they own party rooms, and Add to party while following a party of
 * the same kind. Loads the member's host permission, rooms and active sessions on prepare().
 * A guest cannot host or own rooms, so only their sessions are read. Results show as toasts.
 */
QtObject {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var controller: null

    property string targetType: ""
    property string targetId: ""
    /** The file an episode plays from; empty leaves the choice to the server. */
    property string targetVideoId: ""
    property bool targetUnavailable: false

    property bool loading: false
    property bool loaded: false
    property bool mayHost: false
    property var rooms: []
    property string followedPartyId: ""
    property string followedPartyKind: ""
    property int generation: 0

    signal changed()

    function kindFor(type) {
        return (type === "song" || type === "album") ? "jam" : "watch_party"
    }

    function isGuest() {
        return root.auth !== null && root.auth !== undefined && root.auth.guest === true
    }

    function payload(response) {
        if (!response || response.ok !== true) return null;
        return response.data && response.data.data !== undefined ? response.data.data : response.data;
    }

    function payloadArray(response) {
        const data = root.payload(response);
        return Array.isArray(data) ? data : [];
    }

    function mayHostFromSettings(response) {
        const entries = root.payloadArray(response);
        for (let i = 0; i < entries.length; ++i) {
            const entry = entries[i];
            if (entry && String(entry.key || "") === "party.may_host" && entry.value === true) return true;
        }
        return false;
    }

    function prepare(type, id, unavailable, videoId) {
        root.generation += 1;
        root.targetType = String(type || "");
        root.targetId = String(id || "");
        root.targetVideoId = String(videoId || "");
        root.targetUnavailable = unavailable === true;
        root.loading = false;
        root.loaded = false;
        root.mayHost = false;
        root.rooms = [];
        root.followedPartyId = "";
        root.followedPartyKind = "";
        if (!root.api || root.targetId.length === 0) {
            root.loaded = true;
            root.changed();
            return;
        }
        const generation = root.generation;
        const wantedKind = root.kindFor(root.targetType);
        const guest = root.isGuest();
        let pending = guest ? 1 : 3;
        let hostAllowed = false;
        let roomList = [];
        let activeId = "";
        let activeKind = "";

        const finish = function() {
            if (generation !== root.generation) return;
            pending -= 1;
            if (pending > 0) return;
            root.loading = false;
            root.loaded = true;
            root.mayHost = hostAllowed;
            root.rooms = roomList;
            root.followedPartyId = activeId;
            root.followedPartyKind = activeKind;
            root.changed();
        };

        root.loading = true;
        root.changed();
        if (!guest) {
            root.api.get("/api/user/settings", function(response) {
                hostAllowed = root.mayHostFromSettings(response);
                finish();
            });
            root.api.get("/api/party/rooms", function(response) {
                roomList = root.payloadArray(response);
                finish();
            });
        }
        root.api.get("/api/party/sessions/", function(response) {
            const sessions = root.payloadArray(response);
            for (let i = 0; i < sessions.length; ++i) {
                const session = sessions[i];
                if (session && String(session.kind || "") === wantedKind && session.publicId) {
                    activeId = String(session.publicId);
                    activeKind = String(session.kind || "");
                    break;
                }
            }
            finish();
        });
    }

    function entries() {
        const out = [];
        const kind = root.kindFor(root.targetType);
        const available = !root.targetUnavailable && root.targetId.length > 0;
        if (root.mayHost) {
            out.push({
                id: "partyStart",
                label: kind === "jam" ? "Start a jam" : "Start a watch party",
                enabled: available
            });
            if (root.rooms.length > 0) {
                const submenu = [];
                for (let i = 0; i < root.rooms.length; ++i) {
                    const room = root.rooms[i] || ({});
                    const roomId = String(room.publicId || "");
                    if (roomId.length === 0) continue;
                    submenu.push({ id: "partyRoom:" + roomId, label: String(room.name || "Party room") });
                }
                if (submenu.length > 0) {
                    out.push({
                        id: "partyStartInRoom",
                        label: kind === "jam" ? "Start a jam in room" : "Start a watch party in room",
                        submenu: submenu,
                        enabled: available
                    });
                }
            }
        }
        if (root.followedPartyId.length > 0 && root.followedPartyKind === kind) {
            out.push({ id: "partyAdd", label: "Add to party", enabled: available });
        }
        return out;
    }

    function menuEntries() {
        const entries = root.entries();
        if (entries.length === 0) return [];
        const out = [{ separator: true }];
        for (let i = 0; i < entries.length; ++i) out.push(entries[i]);
        return out;
    }

    function targetItem() {
        const item = { type: root.targetType, id: root.targetId };
        if (root.targetVideoId.length > 0) item.videoId = root.targetVideoId;
        return item;
    }

    function startParty(roomId) {
        if (!root.api) return;
        const body = {
            kind: root.kindFor(root.targetType),
            item: root.targetItem()
        };
        if (roomId.length > 0) body.roomId = roomId;
        root.api.post("/api/party/sessions/", body, function(response) {
            if (!response || response.ok !== true) {
                DesktopToasts.failure(response, "Could not start the party.");
                return;
            }
            const created = root.payload(response);
            const partyId = created && created.publicId ? String(created.publicId) : "";
            if (partyId.length === 0) {
                DesktopToasts.error("The party response carried no party.");
                return;
            }
            root.followedPartyId = partyId;
            root.followedPartyKind = root.kindFor(root.targetType);
            root.changed();
            if (root.controller && root.controller.party) root.controller.party.enter(partyId);
            if (root.router && typeof root.router.navigate === "function") {
                root.router.navigate("/party/" + encodeURIComponent(partyId));
            }
        });
    }

    function addToParty() {
        if (!root.api || root.followedPartyId.length === 0) return;
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.followedPartyId) + "/queue", {
            requestId: DesktopUuid.create(),
            item: root.targetItem()
        }, function(response) {
            if (!response || response.ok !== true) {
                DesktopToasts.failure(response, "Could not add the item to the party.");
                return;
            }
            DesktopToasts.success("Added to the party.");
        });
    }

    function trigger(id) {
        const value = String(id || "");
        if (value === "partyStart") {
            root.startParty("");
        } else if (value.indexOf("partyRoom:") === 0) {
            root.startParty(value.slice("partyRoom:".length));
        } else if (value === "partyAdd") {
            root.addToParty();
        }
    }
}
