import QtQuick

/**
 * Party menu entries for one media item: Start a jam/watch party when the member may host,
 * a room submenu when they own party rooms, and Add to party while following a party of
 * the same kind. Loads the member's host permission, rooms and active sessions on prepare().
 */
QtObject {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var controller: null

    property string targetType: ""
    property string targetId: ""
    property bool targetUnavailable: false

    property bool loading: false
    property bool loaded: false
    property bool mayHost: false
    property var rooms: []
    property string followedPartyId: ""
    property string followedPartyKind: ""
    property string lastError: ""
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
        if (root.isGuest()) return false;
        const entries = root.payloadArray(response);
        for (let i = 0; i < entries.length; ++i) {
            const entry = entries[i];
            if (entry && String(entry.key || "") === "party.may_host" && entry.value === true) return true;
        }
        return false;
    }

    function prepare(type, id, unavailable) {
        root.generation += 1;
        root.targetType = String(type || "");
        root.targetId = String(id || "");
        root.targetUnavailable = unavailable === true;
        root.loading = false;
        root.loaded = false;
        root.mayHost = false;
        root.rooms = [];
        root.followedPartyId = "";
        root.followedPartyKind = "";
        root.lastError = "";
        if (!root.api || root.isGuest() || root.targetId.length === 0) {
            root.loaded = true;
            root.changed();
            return;
        }
        const generation = root.generation;
        const wantedKind = root.kindFor(root.targetType);
        let pending = 3;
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
        root.api.get("/api/user/settings", function(response) {
            hostAllowed = root.mayHostFromSettings(response);
            finish();
        });
        root.api.get("/api/party/rooms", function(response) {
            roomList = root.payloadArray(response);
            finish();
        });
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

    function startParty(roomId) {
        if (!root.api) return;
        const body = {
            kind: root.kindFor(root.targetType),
            item: { type: root.targetType, id: root.targetId }
        };
        if (roomId.length > 0) body.roomId = roomId;
        root.lastError = "";
        root.api.post("/api/party/sessions/", body, function(response) {
            if (!response || response.ok !== true) {
                root.lastError = response && response.error
                    ? String(response.error) : "Could not start the party.";
                root.changed();
                return;
            }
            const created = root.payload(response);
            const partyId = created && created.publicId ? String(created.publicId) : "";
            if (partyId.length === 0) {
                root.lastError = "The party response carried no party.";
                root.changed();
                return;
            }
            root.followedPartyId = partyId;
            root.followedPartyKind = root.kindFor(root.targetType);
            root.changed();
            if (root.router && typeof root.router.navigate === "function") {
                root.router.navigate("/party/" + encodeURIComponent(partyId));
            }
        });
    }

    function addToParty() {
        if (!root.api || root.followedPartyId.length === 0) return;
        const requestId = "qt-" + String(Date.now()) + "-" + String(Math.floor(Math.random() * 1000000000));
        root.lastError = "";
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.followedPartyId) + "/queue", {
            requestId: requestId,
            item: { type: root.targetType, id: root.targetId }
        }, function(response) {
            if (!response || response.ok !== true) {
                root.lastError = response && response.error
                    ? String(response.error) : "Could not add the item to the party.";
            }
            root.changed();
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
