import QtQuick
import QtTest
import Baander.Theme
import Baander.Components

TestCase {
    id: testCase
    name: "FocusAndNavigation"
    when: windowShown
    width: 1728
    height: 972

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    Component {
        id: tileComponent

        MediaTile { item: ({ title: "Glass Harbour" }) }
    }

    Component {
        id: focusFixture

        FocusScope {
            width: 800
            height: 600
            property alias firstButton: firstButton
            property alias secondButton: secondButton

            FocusButton {
                id: firstButton
                objectName: "firstButton"
                x: 100
                y: 100
                text: "First"
            }

            FocusButton {
                id: secondButton
                objectName: "secondButton"
                x: 100
                y: 220
                text: "Second"
                variant: "primary"
            }
        }
    }

    Component {
        id: gridScreenComponent

        FocusScope {
            id: page
            property var items: []
            property alias grid: grid

            function focusInitial() {
                grid.focusInitial();
            }

            function saveState() {
                return grid.saveState();
            }

            function restoreState(state) {
                grid.restoreState(state);
            }

            MediaGrid {
                id: grid
                anchors.fill: parent
                model: page.items
            }
        }
    }

    Component {
        id: detailScreenComponent

        FocusScope {
            id: page
            property string screenTitle: ""
            property string screenSubtitle: ""
            property alias header: header

            function focusInitial() {
                header.focusInitial();
            }

            DetailHeader {
                id: header
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.top: parent.top
                title: page.screenTitle
                subtitle: page.screenSubtitle
                showSecondaryAction: false
            }
        }
    }

    Component {
        id: stackHostComponent

        FocusScope {
            id: host
            width: 1728
            height: 972
            property alias stack: stack

            NavigationStack {
                id: stack
                anchors.fill: parent
            }
        }
    }

    function activeFocusLeaves(item) {
        let count = 0;
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) count += activeFocusLeaves(children[i]);
        if (item.activeFocus === true && count === 0) count = 1;
        return count;
    }

    function visibleFocusRings(item) {
        let count = 0;
        if (item.focusRing !== undefined && item.focusRing !== null && item.focusRing.visible === true) count += 1;
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) count += visibleFocusRings(children[i]);
        return count;
    }

    function pressKey(key) {
        keyClick(key);
        wait(0);
    }

    function itemsForNavigation() {
        const list = [];
        const letters = "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
        for (let i = 0; i < 24; ++i) {
            list.push({
                title: letters.charAt(i % letters.length) + " title " + (i + 1),
                subtitle: "Artist " + (i + 1)
            });
        }
        return list;
    }

    function init() { Motion.reduced = true; }

    function test_the_focus_grows_in_a_short_time() {
        const tile = createTemporaryObject(tileComponent, testCase.Window.window.contentItem);
        Motion.reduced = false;
        verify(Motion.move <= 120);
        tile.forceActiveFocus();
        verify(tile.scale < Theme.focus.scale);
        tryVerify(() => Math.abs(tile.scale - Theme.focus.scale) < 0.0001);
    }

    function test_focusable_uses_ring_and_scale() {
        const fixture = createTemporaryObject(focusFixture, testCase.Window.window.contentItem);
        verify(fixture !== null);
        fixture.firstButton.forceActiveFocus();
        wait(0);

        verify(fixture.firstButton.activeFocus);
        compare(fixture.firstButton.focusRing.visible, true);
        verify(Qt.colorEqual(fixture.firstButton.focusRing.ringColor, Theme.focus.ringColor));
        compare(fixture.firstButton.focusRing.strokeWidth, Theme.focus.ringWidth);
        compare(fixture.firstButton.scale, 1, "a button has the ring alone");
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);

        fixture.secondButton.forceActiveFocus();
        wait(0);

        verify(fixture.secondButton.activeFocus);
        verify(!fixture.firstButton.activeFocus);
        fuzzyCompare(fixture.firstButton.scale, 1, 0.0001);
        compare(fixture.secondButton.scale, 1);
        compare(fixture.secondButton.focusRing.visible, true);
        compare(fixture.firstButton.focusRing.visible, false);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);
    }

    function test_back_restores_focus_and_scroll_from_detail() {
        const host = createTemporaryObject(stackHostComponent, testCase.Window.window.contentItem);
        verify(host !== null);
        const stack = host.stack;
        const screen = stack.push(gridScreenComponent, { items: itemsForNavigation() });
        verify(screen !== null);
        wait(0);

        compare(stack.depth, 1);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);
        verify(host.Window.activeFocusItem !== null);
        compare(screen.grid.currentIndex, 0);

        screen.grid.activated.connect(function(index, item) {
            stack.push(detailScreenComponent, {
                screenTitle: item.title,
                screenSubtitle: item.subtitle
            });
        });

        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Right);
        pressKey(Qt.Key_Right);

        compare(screen.grid.currentIndex, 14);
        verify(screen.grid.flickable.contentY > 0);
        const savedY = screen.grid.flickable.contentY;
        const savedFocus = host.Window.activeFocusItem;
        verify(savedFocus !== null);
        verify(savedFocus.activeFocus);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);

        pressKey(Qt.Key_Return);

        compare(stack.depth, 2);
        compare(stack.currentScreen.screenTitle, "O title 15");
        verify(!screen.visible);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);
        verify(stack.currentScreen.header.primaryButton.activeFocus);
        compare(host.Window.activeFocusItem, stack.currentScreen.header.primaryButton);

        pressKey(Qt.Key_Escape);

        compare(stack.depth, 1);
        verify(screen.visible);
        compare(screen.grid.currentIndex, 14);
        compare(screen.grid.flickable.contentY, savedY);
        compare(host.Window.activeFocusItem, savedFocus);
        verify(savedFocus.activeFocus);
        verify(savedFocus.focusRing.visible);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);
    }

    function test_back_key_pops_detail_and_keeps_one_focus_owner() {
        const host = createTemporaryObject(stackHostComponent, testCase.Window.window.contentItem);
        verify(host !== null);
        const stack = host.stack;
        stack.push(gridScreenComponent, { items: itemsForNavigation() });
        wait(0);
        pressKey(Qt.Key_Down);

        const gridScreen = stack.currentScreen;
        const savedFocus = host.Window.activeFocusItem;
        const savedY = gridScreen.grid.flickable.contentY;
        stack.push(detailScreenComponent, { screenTitle: "Detail", screenSubtitle: "Subtitle" });
        wait(0);

        compare(stack.depth, 2);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);

        pressKey(Qt.Key_Back);

        compare(stack.depth, 1);
        compare(host.Window.activeFocusItem, savedFocus);
        compare(stack.currentScreen.grid.flickable.contentY, savedY);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);
    }
}
