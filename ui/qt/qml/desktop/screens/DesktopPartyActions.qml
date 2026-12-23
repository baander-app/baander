import QtQuick
import Baander.Desktop.Components

/**
 * Party menu entries for one media item: Start a jam/watch party when the member may host,
 * a room submenu when they own party rooms, and Add to party while following a party of
 * the same kind. Asks what applies on prepare(). Results show as toasts.
 */
QtObject {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var controller: null

    property string targetType: ""
    property string targetId: ""
    /** The file an episode plays from; empty leaves the choice to the server. */
    property string targetVideoId: ""
    property bool targetUnavailable: false

    property bool loading: false
    property bool loaded: false
    /** What `party.choices` says of the item, or null. */
    property var choices: null
    readonly property bool mayHost: root.choices !== null && root.choices.mayHost
    readonly property var rooms: root.choices !== null ? root.choices.rooms : []
    readonly property string followedPartyId: root.choices !== null ? root.choices.addTo : ""
    property int generation: 0

    readonly property ClientActions actions: ClientActions { client: root.client }

    signal changed()

    function prepare(type, id, unavailable, videoId) {
        root.generation += 1;
        root.targetType = String(type || "");
        root.targetId = String(id || "");
        root.targetVideoId = String(videoId || "");
        root.targetUnavailable = unavailable === true;
        root.choices = null;
        root.loading = root.targetId.length > 0;
        root.loaded = !root.loading;
        root.changed();
        if (!root.loading) return;
        const generation = root.generation;
        root.actions.call("party.choices", { type: root.targetType }, function(reply) {
            if (generation !== root.generation) return;
            root.loading = false;
            root.loaded = true;
            root.choices = reply.ok ? reply.value : null;
            root.changed();
        });
    }

    function entries() {
        const out = [];
        if (root.choices === null) return out;
        const party = root.choices.kind === "jam" ? "a jam" : "a watch party";
        const available = !root.targetUnavailable && root.targetId.length > 0;
        if (root.mayHost) {
            out.push({ id: "partyStart", label: "Start " + party, enabled: available });
            if (root.rooms.length > 0) {
                out.push({
                    id: "partyStartInRoom",
                    label: "Start " + party + " in room",
                    submenu: root.rooms.map(room => ({ id: "partyRoom:" + room.publicId, label: String(room.name || "Party room") })),
                    enabled: available
                });
            }
        }
        if (root.followedPartyId.length > 0) out.push({ id: "partyAdd", label: "Add to party", enabled: available });
        return out;
    }

    function menuEntries() {
        const entries = root.entries();
        return entries.length === 0 ? [] : [{ separator: true }].concat(entries);
    }

    /** The item with these further parameters. */
    function withItem(parameters) {
        const item = { type: root.targetType, id: root.targetId };
        return Object.assign(item, root.targetVideoId.length > 0 ? { videoId: root.targetVideoId } : {}, parameters);
    }

    function startParty(roomId) {
        root.actions.call("party.start", root.withItem(roomId.length > 0 ? { roomId: roomId } : {}), function(reply) {
            if (!reply.ok) {
                DesktopToasts.error(reply.error);
                return;
            }
            const partyId = reply.value.publicId;
            if (root.choices !== null) root.choices = Object.assign({}, root.choices, { addTo: partyId });
            root.changed();
            if (root.controller && root.controller.party) root.controller.party.enter(partyId);
            if (root.router && typeof root.router.navigate === "function") {
                root.router.navigate("/party/" + encodeURIComponent(partyId));
            }
        });
    }

    function addToParty() {
        if (root.followedPartyId.length === 0) return;
        root.actions.call("party.addItem", root.withItem({ publicId: root.followedPartyId }), function(reply) {
            if (reply.ok) DesktopToasts.success(reply.value.message);
            else DesktopToasts.error(reply.error);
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
