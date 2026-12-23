import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Scroll area of a page that keeps its scroll position and focused card across Back, Forward and a
 * reload of its data. The position is stored with the router's history entry and applied once `ready`;
 * a new entry starts at the top, also when the page stays loaded because only its query changed. A card
 * takes part by naming itself in `positionKey`.
 */
DesktopScrollArea {
    id: root
    property var router: null
    /** Whether the data that gives the page its height is loaded. */
    property bool ready: true
    /** The position still to be restored, as `position()` returns it. */
    property var pending: null
    /** Whether the loaded page is laid out, so that `position()` describes it. */
    property bool settled: false
    /**
     * The window whose frames lay out the loaded page, null once it is settled. Counts drawn frames,
     * because an animation's clock runs on while a frame is late.
     */
    readonly property var layoutWindow: root.ready && !root.settled ? root.Window.window : null
    property int frames: 0
    /** Whether the next focus change comes from Tab. */
    property bool tabbed: false

    function position() {
        let item = root.Window.activeFocusItem;
        while (item && item !== root && !item.positionKey) item = item.parent;
        return { y: root.flickableItem.contentY, key: item && item !== root ? String(item.positionKey) : "" };
    }

    function findCard(item, key) {
        if (!item.visible) return null;
        if (item.positionKey === key) return item;
        for (let i = 0; i < item.children.length; ++i) {
            const found = root.findCard(item.children[i], key);
            if (found) return found;
        }
        return null;
    }

    function restore() {
        if (root.pending === null || !root.ready) return;
        const flickable = root.flickableItem;
        flickable.contentY = Math.max(0, Math.min(root.pending.y, flickable.contentHeight - flickable.height));
        const card = root.pending.key.length > 0 ? root.findCard(flickable.contentItem, root.pending.key) : null;
        if (card === null) return;
        // Focus inside the page's scopes only, so a field in use elsewhere keeps the keyboard.
        card.focus = true;
        root.focus = true;
    }

    function reveal(item) {
        const flickable = root.flickableItem;
        let parent = item;
        while (parent && parent !== flickable.contentItem) parent = parent.parent;
        if (!parent) return;
        const room = DesktopTheme.focus.ringOffset + DesktopTheme.focus.ringWidth;
        const top = item.mapToItem(flickable.contentItem, 0, 0).y - room;
        const bottom = top + item.height + 2 * room;
        const y = Math.min(top, Math.max(bottom - flickable.height, flickable.contentY));
        flickable.contentY = Math.max(0, Math.min(y, flickable.contentHeight - flickable.height));
    }

    Keys.onShortcutOverride: event => {
        root.tabbed = event.key === Qt.Key_Tab || event.key === Qt.Key_Backtab;
    }

    // Not for a click or a window that returns: both focus a card where the member scrolled to.
    Window.onActiveFocusItemChanged: {
        const item = root.Window.activeFocusItem;
        if (!root.tabbed || !item) return;
        root.tabbed = false;
        root.reveal(item);
    }

    onLayoutWindowChanged: {
        root.frames = 0;
        if (root.layoutWindow) root.layoutWindow.update();
    }

    onReadyChanged: {
        if (root.ready || !root.settled) return;
        root.pending = root.position();
        root.settled = false;
    }

    Component.onCompleted: {
        if (!root.router || typeof root.router.recall !== "function") return;
        root.pending = root.router.recall("position") || null;
    }

    resources: [
        Connections {
            target: root.router
            ignoreUnknownSignals: true
            function onLeaving() {
                root.router.remember("position", root.pending !== null ? root.pending : root.position());
            }
            function onRouteChanged() {
                if (typeof root.router.recall !== "function") return;
                root.pending = root.router.recall("position") || { y: 0, key: "" };
                root.settled = false;
            }
        },
        Connections {
            target: root.flickableItem
            function onContentHeightChanged() { root.restore(); }
            function onMovementStarted() { root.pending = null; }
        },
        Connections {
            target: root.ScrollBar.vertical
            function onPressedChanged() { root.pending = null; }
        },
        Connections {
            target: root.layoutWindow
            function onAfterAnimating() {
                root.restore();
                // The first frame lays out the loaded content, so its height is final by the second.
                if (++root.frames < 2) {
                    root.layoutWindow.update();
                    return;
                }
                root.pending = null;
                root.settled = true;
            }
        }
    ]
}
