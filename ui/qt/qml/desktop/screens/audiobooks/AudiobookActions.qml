import QtQuick
import Baander.Desktop.Components

/** What a member does with a book: playing, opening and marking it, also from a menu, which has an administrator's corrections too. */
Item {
    id: root
    property var client: null
    property var controller: null
    property var router: null
    /** The book as the client core describes it, or null. */
    property var book: null
    /** The `AudiobookCorrections` of the page, or null where the menu offers none. */
    property var corrections: null

    readonly property alias busy: marking.busy
    readonly property alias menu: menu
    readonly property var marks: root.book && root.book.marks ? root.book.marks : []

    readonly property var playing: root.controller && root.controller.nowPlaying ? root.controller.nowPlaying : ({})
    /** The player has the book open, though it may stand still. */
    readonly property bool isOpen: root.book !== null && root.playing.kind === "spoken" && root.playing.id === root.book.publicId
    readonly property bool isPlaying: root.isOpen && root.playing.playing === true
    readonly property string playText: root.isPlaying ? "Pause" : root.isOpen ? "Continue" : root.book ? String(root.book.playText || "Play") : ""

    /** Goes on where the member stopped, or stops the book while it plays. */
    function play() {
        if (root.isPlaying) root.controller.togglePlaying();
        else root.start({});
    }

    /** Plays from a time in the book, in seconds. */
    function playFrom(position) { root.start({ position: position }); }

    function start(place) {
        playback.call("spoken.start", Object.assign({ item: root.book.publicId }, place), answer => {
            if (!answer.ok) DesktopToasts.refused(answer);
        });
    }

    function open() {
        if (root.book && root.router) root.router.navigate(AudiobookRoutes.book(root.book.publicId));
    }

    function mark(finished) {
        marking.call("audiobooks.setFinished", { audiobookId: root.book.publicId, finished: finished }, answer => {
            if (!answer.ok) DesktopToasts.refused(answer);
        });
    }

    /** Opens the menu at a point of `source`. */
    function openMenu(source, x, y) {
        if (!root.book) return;
        const at = root.mapFromItem(source, x, y);
        menu.showAt(at.x, at.y);
    }

    ClientActions { id: playback; client: root.client }
    ClientActions { id: marking; client: root.client }

    DesktopMenu {
        id: menu
        objectName: "audiobookMenu"
        accessibleName: root.book ? root.book.fullName : ""
        model: [{ id: "play", label: root.playText }, { id: "open", label: "Open" }]
            .concat(root.marks.map(mark => ({ id: mark.finished ? "finished" : "unfinished", label: mark.label, enabled: !root.busy })),
                    root.corrections && root.corrections.offered ? [{ separator: true }].concat(root.corrections.choices) : [])
        onTriggered: id => {
            if (id === "play") root.play();
            else if (id === "open") root.open();
            else if (id === "finished" || id === "unfinished") root.mark(id === "finished");
            else root.corrections.start(id, root.book);
        }
    }
}
