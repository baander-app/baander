import QtQuick

/**
 * The synced lines of a song. With the focus on it, Up, Down, Home and End choose a line, and Return, Enter or Space
 * emits `lineActivated`. The owner centres the active line, but not while the list has the focus.
 */
ListView {
    id: root
    /** The line being sung, where the choice starts, or -1. */
    property int activeIndex: -1
    signal lineActivated(int index)
    /** The focus has left the list. */
    signal focusLost()

    clip: true
    boundsBehavior: Flickable.StopAtBounds
    activeFocusOnTab: true
    keyNavigationEnabled: false
    highlightFollowsCurrentItem: false
    onActiveFocusChanged: {
        if (root.activeFocus) root.currentIndex = Math.max(0, root.activeIndex);
        else root.focusLost();
    }

    Accessible.role: Accessible.List
    Accessible.name: "Lyrics"

    Keys.onPressed: event => {
        const target = DesktopKeys.rowFor(event, root.currentIndex, root.count);
        if (target >= 0) {
            root.currentIndex = target;
            root.positionViewAtIndex(target, ListView.Contain);
        } else if (DesktopKeys.activates(event)) root.lineActivated(root.currentIndex);
        else return;
        event.accepted = true;
    }
}
