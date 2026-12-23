import QtQuick
import QtQuick.Controls.Basic
import Baander.Desktop.Components

/**
 * The account's party for a shell that shows something else: what happens in it, what it says to a start
 * that it holds, and what it played once it ends.
 */
Item {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    /** AppController, whose `party` plays the party here. */
    property var controller: null
    property var router: null

    readonly property var playback: root.controller && root.controller.party ? root.controller.party : null
    /** The party in brief as `party.current` describes it, or null. */
    readonly property var current: currentWatch.state
    /** The page on screen shows the party itself. */
    readonly property bool onScreen: root.current !== null && root.router !== null
        && (root.router.path === root.pathOf(root.current.publicId)
            || !!root.current.roomId && root.router.path === "/party/rooms/" + encodeURIComponent(root.current.roomId))
    /** What a screen reader was last told. */
    property string announced: ""
    readonly property alias startDialog: startDialog
    readonly property alias recapDialog: recapDialog

    function pathOf(partyId) { return "/party/" + encodeURIComponent(partyId); }

    function openParty(partyId) { root.router.navigate(root.pathOf(partyId)); }

    function tell(news) {
        root.announced = news.text;
        root.Accessible.announce(news.text);
        switch (news.kind) {
        case "request":
            if (!root.onScreen) DesktopToasts.offer(news.text, "Show", () => root.openParty(news.publicId));
            break;
        case "notice":
            DesktopToasts.show(news.text, "info");
            break;
        case "farewell":
            DesktopToasts.error(news.text);
            break;
        case "ended":
            recapDialog.show(news.publicId, news.byAdministrator);
            break;
        }
    }

    ClientWatch {
        id: currentWatch
        client: root.client
        name: "party.current"
    }

    ClientWatch {
        client: root.client
        name: "party.news"
        onStateChanged: if (state !== null) root.tell(state)
    }

    DesktopDialog {
        id: startDialog
        objectName: "partyStartHeldDialog"
        readonly property var held: root.playback && root.playback.pendingStart ? root.playback.pendingStart : ({})
        readonly property bool holds: startDialog.held.title !== undefined
        parent: Overlay.overlay
        title: "Leave the party to play this?"
        message: startDialog.held.addable === true
            ? "You can leave the party and play it on your own, or add it to the party instead."
            : "Playing it on your own means leaving the party."
        confirmText: "Leave and play"
        alternativeText: startDialog.held.addable === true ? "Add to party" : ""
        onAccepted: root.playback.resolvePendingStart("leave")
        onAlternativeChosen: root.playback.resolvePendingStart("add")
        // It also closes when the party that held the start is over.
        onRejected: if (startDialog.holds) root.playback.resolvePendingStart("cancel")
        onHoldsChanged: {
            if (startDialog.holds) startDialog.open();
            else startDialog.close();
        }
    }

    PartyRecapDialog {
        id: recapDialog
        client: root.client
    }
}
