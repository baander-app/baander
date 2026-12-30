import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property var entries: []
    readonly property Item currentScreen: entries.length > 0 ? entries[entries.length - 1].screen : null
    readonly property int depth: entries.length

    signal pushed(var screen)
    signal popped(var screen)
    signal backAtRoot()

    focus: false

    Item {
        id: container
        anchors.fill: parent
    }

    function isDescendant(item, ancestor) {
        let node = item;
        while (node) {
            if (node === ancestor) return true;
            node = node.parent;
        }
        return false;
    }

    function focusedInScreen(screen) {
        const item = root.Window.activeFocusItem;
        return item && isDescendant(item, screen) ? item : null;
    }

    /** A page that opens where nobody can see it takes the focus from no other. */
    function focusScreen(screen) {
        if (!screen || !root.enabled) return;
        if (typeof screen.focusInitial === "function") screen.focusInitial();
        else if (screen.initialFocusItem) screen.initialFocusItem.forceActiveFocus();
        else screen.forceActiveFocus();
    }

    function saveCurrent() {
        if (entries.length === 0) return;
        const entry = entries[entries.length - 1];
        const screen = entry.screen;
        if (!screen) return;
        entry.focusItem = focusedInScreen(screen);
        if (typeof screen.saveState === "function") entry.state = screen.saveState();
        screen.visible = false;
        screen.enabled = false;
    }

    function reset(component, properties) {
        const previous = entries;
        entries = [];
        for (let i = 0; i < previous.length; ++i) {
            if (previous[i].screen) previous[i].screen.destroy();
        }
        return push(component, properties);
    }

    function push(component, properties) {
        saveCurrent();
        const screen = component.createObject(container, properties || {});
        if (!screen) return null;
        screen.width = Qt.binding(function() { return container.width; });
        screen.height = Qt.binding(function() { return container.height; });
        screen.visible = true;
        screen.enabled = true;
        entries = entries.concat([{ screen: screen, state: undefined, focusItem: null }]);
        focusScreen(screen);
        pushed(screen);
        return screen;
    }

    function pop() {
        if (entries.length <= 1) {
            backAtRoot();
            return false;
        }
        const top = entries[entries.length - 1];
        const removed = top.screen;
        entries = entries.slice(0, entries.length - 1);
        const entry = entries[entries.length - 1];
        const screen = entry.screen;
        if (screen) {
            screen.visible = true;
            screen.enabled = true;
            if (typeof screen.restoreState === "function") screen.restoreState(entry.state);
            const target = entry.focusItem;
            if (root.enabled && target && target.visible && isDescendant(target, screen)) target.forceActiveFocus();
            else focusScreen(screen);
        }
        if (removed) removed.destroy();
        popped(removed);
        return true;
    }

    Keys.onPressed: function(event) {
        if (event.key !== Qt.Key_Escape && event.key !== Qt.Key_Back) return;
        if (entries.length > 1) {
            pop();
            event.accepted = true;
        } else {
            backAtRoot();
        }
    }
}
