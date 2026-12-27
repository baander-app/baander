import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The party's part of the video player's controls: "Invite people" for a video of the person's own, and
 * for a party the button that opens its panel, with how many take part and how many ask to.
 */
Row {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: null
    /** The player is open. */
    property bool active: false
    /** What plays is a title of the server that a party can go on with. */
    property bool offered: false
    /** VideoPlayerSession and the position it is at. */
    property var session: null
    property real position: 0
    property bool panelOpen: false

    readonly property var playback: root.controller && root.controller.party ? root.controller.party : null
    readonly property var current: root.active ? currentWatch.state : null
    /** What happened in the party while the player covers the page and its toasts; empty again a moment later. */
    property string notice: ""
    readonly property alias inviteButton: inviteButton
    readonly property alias chip: chip

    /** A party runs from this player now, with its link to pass on. */
    signal entered(string partyId)
    signal panelRequested()

    spacing: 4

    function show(text) {
        root.notice = text;
        noticeTime.restart();
    }

    /** The title that plays, as `party.start` takes it. */
    function videoForParty() {
        const video = root.session.episodeId.length > 0
            ? { type: "episode", id: root.session.episodeId, videoId: root.session.videoId }
            : { type: "video", id: root.session.videoId };
        return { current: video, position: root.position, queue: [] };
    }

    ClientWatch {
        id: currentWatch
        client: root.client
        name: "party.current"
        active: root.active
    }

    ClientWatch {
        client: root.client
        name: "party.news"
        active: root.active
        onStateChanged: if (state !== null && (state.kind === "request" || state.kind === "notice")) root.show(state.text)
    }

    Timer {
        id: noticeTime
        interval: 8000
        onTriggered: root.notice = ""
    }

    PartyInviteButton {
        id: inviteButton
        client: root.client
        controller: root.controller
        size: "icon"
        offered: root.active && root.offered && root.playback !== null && root.playback.sessionId === ""
            && root.session !== null && String(root.session.videoId || "").length > 0 && root.session.playsLocalFile !== true
        readPlayback: root.videoForParty
        onEntered: partyId => root.entered(partyId)
        onRefused: answer => root.show(answer.error)
    }

    PartyChip {
        id: chip
        party: root.current
        height: Math.max(implicitHeight, inviteButton.implicitHeight)
        variant: "ghost"
        twoState: true
        checked: root.panelOpen
        onClicked: root.panelRequested()
    }
}
