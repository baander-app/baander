import QtQuick
import Baander.Desktop.Components

/**
 * What a member does with a book or an episode: playing, opening and marking it, also from a menu, which has further
 * `links` and an administrator's corrections too.
 */
Item {
    id: root
    property var client: null
    property var controller: null
    property var router: null
    /** The book or the episode as the client core describes it, or null. */
    property var item: null
    /** The operation of the client core that marks it, and the parameter that names it there. */
    property string markName: ""
    property string markId: ""
    /** The route of its page. */
    property string path: ""
    /** Other pages that the menu leads to, as `{ id, label, path }`. */
    property var links: []
    /** The corrections that the menu offers, as `{ id, label }`. */
    property var choices: []

    readonly property alias busy: marking.busy
    readonly property alias menu: menu
    readonly property var marks: root.item && root.item.marks ? root.item.marks : []

    readonly property var playing: root.controller && root.controller.nowPlaying ? root.controller.nowPlaying : ({})
    /** The player has it open, though it may stand still. */
    readonly property bool isOpen: root.item !== null && root.playing.kind === "spoken" && root.playing.id === root.item.publicId
    readonly property bool isPlaying: root.isOpen && root.playing.playing === true
    readonly property string playText: root.isPlaying ? "Pause" : root.isOpen ? "Continue" : root.item ? String(root.item.playText || "Play") : ""
    readonly property string playIcon: root.isPlaying ? "pause" : "play"
    /** The chapter to mark, or -1 for an item that was not begun. */
    readonly property int chapter: root.isOpen ? root.playing.chapterIndex
        : root.item && typeof root.item.chapterIndex === "number" ? root.item.chapterIndex : -1

    signal correctionRequested(string id)

    /** Goes on where the member stopped, or stops the item while it plays. */
    function play() {
        if (root.isPlaying) root.controller.togglePlaying();
        else root.start({});
    }

    /** Plays from a time in the item, in seconds. */
    function playFrom(position) { root.start({ position: position }); }

    /** A start that something else has overtaken before the item opened says nothing. */
    function start(place) {
        playback.call("spoken.start", Object.assign({ item: root.item.publicId }, place), answer => {
            if (!answer.ok && answer.code !== "overtaken") DesktopToasts.refused(answer);
        });
    }

    function open() {
        if (root.item && root.router) root.router.navigate(root.path);
    }

    function mark(finished) {
        marking.call(root.markName, { [root.markId]: root.item.publicId, finished: finished }, answer => {
            if (!answer.ok) DesktopToasts.refused(answer);
        });
    }

    /** Opens the menu at a point of `source`. */
    function openMenu(source, x, y) {
        if (!root.item) return;
        const at = root.mapFromItem(source, x, y);
        menu.showAt(at.x, at.y);
    }

    ClientActions { id: playback; client: root.client }
    ClientActions { id: marking; client: root.client }

    DesktopMenu {
        id: menu
        objectName: "listeningMenu"
        accessibleName: root.item ? root.item.fullName : ""
        model: [{ id: "play", label: root.playText }, { id: "open", label: "Open" }].concat(root.links,
            root.marks.map(mark => ({ id: mark.finished ? "finished" : "unfinished", label: mark.label, enabled: !root.busy })),
            root.choices.length > 0 ? [{ separator: true }].concat(root.choices) : [])
        onTriggered: id => {
            const link = root.links.find(link => link.id === id);
            if (id === "play") root.play();
            else if (id === "open") root.open();
            else if (link) root.router.navigate(link.path);
            else if (id === "finished" || id === "unfinished") root.mark(id === "finished");
            else root.correctionRequested(id);
        }
    }
}
