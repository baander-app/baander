import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Shell

TestCase {
    id: testCase
    name: "DesktopTitleBar"
    when: windowShown
    width: 800
    height: 600

    Component {
        id: fakeWindowComponent
        QtObject {
            property int visibility: Window.Windowed
            property int minimizeCalls: 0
            property int maximizeCalls: 0
            property int normalCalls: 0
            property int closeCalls: 0
            property int moveCalls: 0
            property int resizeCalls: 0
            property int lastEdges: 0

            function showMinimized() {
                minimizeCalls += 1
                visibility = Window.Minimized
            }
            function showMaximized() {
                maximizeCalls += 1
                visibility = Window.Maximized
            }
            function showNormal() {
                normalCalls += 1
                visibility = Window.Windowed
            }
            function close() { closeCalls += 1 }
            function startSystemMove() {
                moveCalls += 1
                return true
            }
            function startSystemResize(edges) {
                resizeCalls += 1
                lastEdges = edges
                return true
            }
        }
    }

    Component {
        id: titleBarComponent
        DesktopTitleBar {}
    }

    Component {
        id: resizeHandlesComponent
        DesktopResizeHandles {}
    }

    Component {
        id: fakeMenuComponent
        QtObject {
            property var entries: [
                { id: "toggle", label: "Pause", shortcut: "", enabled: true },
                { id: "next", label: "Next", shortcut: "", enabled: false },
                { separator: true },
                { id: "quit", label: "Quit", shortcut: "Ctrl+Q", enabled: true }
            ]
            property var triggered: []
            function trigger(id) { triggered = triggered.concat([id]) }
        }
    }

    function createFakeWindow() {
        return createTemporaryObject(fakeWindowComponent, testCase.Window.window.contentItem);
    }

    function test_title_bar_drags_and_controls_the_window() {
        const win = createFakeWindow();
        const bar = createTemporaryObject(titleBarComponent, testCase.Window.window.contentItem, {
            width: 800, targetWindow: win
        });
        verify(bar !== null);
        compare(bar.height, 32);
        compare(bar.maximized, false);
        compare(bar.maximizeButton.label, "Maximize");

        mousePress(bar.dragArea, 100, 16, Qt.LeftButton);
        mouseRelease(bar.dragArea, 100, 16, Qt.LeftButton);
        wait(0);
        compare(win.moveCalls, 0);

        mouseDrag(bar.dragArea, 100, 16, 12, 0);
        wait(0);
        compare(win.moveCalls, 1);

        mouseClick(bar.minimizeButton);
        wait(0);
        compare(win.minimizeCalls, 1);

        mouseClick(bar.maximizeButton);
        wait(0);
        compare(win.maximizeCalls, 1);
        compare(win.visibility, Window.Maximized);
        compare(bar.maximized, true);
        compare(bar.maximizeButton.label, "Restore");

        mouseClick(bar.maximizeButton);
        wait(0);
        compare(win.normalCalls, 1);
        compare(win.visibility, Window.Windowed);
        compare(bar.maximized, false);
        compare(bar.maximizeButton.label, "Maximize");

        mouseClick(bar.closeButton);
        wait(0);
        compare(win.closeCalls, 1);
    }

    function test_each_window_button_has_a_sign_and_a_tooltip() {
        const win = createFakeWindow();
        const bar = createTemporaryObject(titleBarComponent, testCase.Window.window.contentItem, {
            width: 800, targetWindow: win
        });
        const buttons = [bar.minimizeButton, bar.maximizeButton, bar.closeButton];
        compare(buttons.map(button => button.iconName), ["minimize", "maximize", "close"]);
        for (const name of ["minimize", "maximize", "restore", "close"]) verify(LucideIcons.has(name), name);
        for (const button of buttons) {
            mouseMove(button, button.width / 2, button.height / 2);
            tryVerify(() => button.tooltip.label !== null);
            compare(button.tooltip.label.text, button.label);
            const left = button.tooltip.bubble.mapToItem(testCase.Window.window.contentItem, 0, 0).x;
            verify(left >= 0 && left + button.tooltip.bubble.width <= testCase.Window.window.width, "the window shows all of it");
        }
        win.showMaximized();
        compare(bar.maximizeButton.iconName, "restore");
    }

    function test_the_signs_stand_out_in_every_mood_data() {
        return DesktopTheme.moodNames.map(mood => ({ tag: mood }));
    }

    function test_the_signs_stand_out_in_every_mood(row) {
        const bar = createTemporaryObject(titleBarComponent, testCase.Window.window.contentItem, { width: 800 });
        DesktopTheme.applyMood(row.tag);
        const channel = value => value <= 0.04045 ? value / 12.92 : Math.pow((value + 0.055) / 1.055, 2.4);
        const light = color => 0.2126 * channel(color.r) + 0.7152 * channel(color.g) + 0.0722 * channel(color.b) + 0.05;
        for (const button of [bar.minimizeButton, bar.maximizeButton, bar.closeButton]) {
            const pair = [light(button.dotColor), light(button.signColor)];
            verify(Math.max(...pair) / Math.min(...pair) >= 3, button.label);
        }
        DesktopTheme.applyMood("dark");
    }

    function test_menu_button_opens_the_application_menu() {
        const win = createFakeWindow();
        const menu = createTemporaryObject(fakeMenuComponent, testCase);
        const bar = createTemporaryObject(titleBarComponent, testCase.Window.window.contentItem, {
            width: 800, targetWindow: win, menu: menu
        });
        mouseClick(bar.menuButton);
        tryCompare(bar.menuPopup, "opened", true);
        compare(win.moveCalls, 0);
        const list = bar.menuPopup.listView;
        compare(list.count, 4);
        tryVerify(function() { return list.itemAtIndex(1) !== null; });
        mouseClick(list.itemAtIndex(1));
        compare(menu.triggered, []);
        mouseClick(list.itemAtIndex(0));
        compare(menu.triggered, ["toggle"]);
        tryCompare(bar.menuPopup, "opened", false);
    }

    function createBar(win, properties) {
        return createTemporaryObject(titleBarComponent, testCase.Window.window.contentItem,
            Object.assign({ width: 800, targetWindow: win, closeKey: "Ctrl+W" }, properties || {}));
    }

    function windowMenuEntry(bar, id) {
        const list = bar.windowMenu.listView;
        const index = bar.windowMenu.model.findIndex(entry => entry.id === id);
        tryVerify(() => list.itemAtIndex(index) !== null);
        return list.itemAtIndex(index);
    }

    function test_a_right_click_opens_the_window_menu() {
        const win = createFakeWindow();
        const bar = createBar(win);
        fullScreens.target = bar;
        fullScreens.clear();
        mouseClick(bar.dragArea, 300, 16, Qt.MiddleButton);
        compare(bar.windowMenu.opened, false);
        const choose = id => {
            mouseClick(bar.dragArea, 300, 16, Qt.RightButton);
            tryCompare(bar.windowMenu, "opened", true);
            wait(0);
            mouseClick(windowMenuEntry(bar, id));
            tryCompare(bar.windowMenu, "opened", false);
        };
        choose("maximize");
        compare(win.maximizeCalls, 1);
        compare(bar.windowMenu.model.map(entry => entry.label), ["Restore", "Minimize", "Move", "Full screen", undefined, "Close"]);
        choose("maximize");
        compare(win.normalCalls, 1);
        compare(bar.windowMenu.model[0].label, "Maximize");
        choose("minimize");
        compare(win.minimizeCalls, 1);
        choose("fullScreen");
        compare(fullScreens.count, 1);
        compare(bar.windowMenu.model[5].shortcut, "Ctrl+W");
        choose("close");
        compare(win.closeCalls, 1);
        compare(win.moveCalls, 0);
    }

    function test_the_keyboard_opens_the_window_menu() {
        const win = createFakeWindow();
        const bar = createBar(win);
        keyClick(Qt.Key_Space, Qt.AltModifier);
        tryCompare(bar.windowMenu, "opened", true);
        tryVerify(() => bar.windowMenu.listView.activeFocus);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Return);
        compare(win.minimizeCalls, 1);
        tryCompare(bar.windowMenu, "opened", false);
        bar.visible = false;
        keyClick(Qt.Key_Space, Qt.AltModifier);
        compare(bar.windowMenu.opened, false);
    }

    function test_move_waits_for_a_press_anywhere_in_the_window() {
        const win = createFakeWindow();
        const bar = createBar(win);
        const move = () => {
            keyClick(Qt.Key_Space, Qt.AltModifier);
            tryCompare(bar.windowMenu, "opened", true);
            mouseClick(windowMenuEntry(bar, "move"));
            tryCompare(bar.windowMenu, "opened", false);
            verify(bar.moveArea.visible);
            compare(bar.moveArea.cursorShape, Qt.SizeAllCursor);
            compare(win.moveCalls, 0);
        };
        move();
        keyClick(Qt.Key_Escape);
        verify(!bar.moveArea.visible);
        mouseClick(testCase, 400, 400);
        compare(win.moveCalls, 0);
        move();
        mousePress(testCase, 400, 400);
        compare(win.moveCalls, 1);
        verify(!bar.moveArea.visible);
        mouseRelease(testCase, 400, 400);
    }

    SignalSpy { id: fullScreens; signalName: "fullScreenRequested" }

    function test_the_buttons_take_the_side_and_order_of_the_desktop_data() {
        return [
            { tag: "right", left: [], right: ["minimize", "maximize", "close"] },
            { tag: "left", left: ["close", "maximize", "minimize"], right: [] },
            { tag: "split", left: ["close"], right: ["minimize", "maximize"] },
            { tag: "no minimize", left: [], right: ["maximize", "close"] }
        ];
    }

    function test_the_buttons_take_the_side_and_order_of_the_desktop(row) {
        const win = createFakeWindow();
        const menu = createTemporaryObject(fakeMenuComponent, testCase);
        const bar = createBar(win, { menu: menu, leftButtons: row.left, rightButtons: row.right });
        const buttons = { minimize: bar.minimizeButton, maximize: bar.maximizeButton, close: bar.closeButton };
        const shown = Object.keys(buttons).filter(name => buttons[name].visible);
        compare(shown.sort(), row.left.concat(row.right).sort());
        const inOrder = names => names.slice().sort((a, b) => buttons[a].x - buttons[b].x);
        const left = shown.filter(name => buttons[name].x < bar.width / 2);
        compare(inOrder(left), row.left);
        compare(inOrder(shown.filter(name => left.indexOf(name) < 0)), row.right);
        compare(bar.menuButton.x, 6);
        for (const name of left) verify(buttons[name].x >= bar.menuButton.x + bar.menuButton.width);
        if (row.right.length > 0) compare(buttons[row.right[row.right.length - 1]].x + bar.closeButton.width, bar.width - 4);
        mouseClick(bar.closeButton);
        compare(win.closeCalls, 1);
    }

    function test_without_a_menu_there_is_no_button() {
        const bar = createTemporaryObject(titleBarComponent, testCase.Window.window.contentItem, { width: 800 });
        compare(bar.menuButton.visible, false);
    }

    function test_title_bar_double_click_toggles_maximize() {
        const win = createFakeWindow();
        const bar = createTemporaryObject(titleBarComponent, testCase.Window.window.contentItem, {
            width: 800, targetWindow: win
        });
        mouseDoubleClickSequence(bar.dragArea, 120, 16);
        wait(0);
        compare(win.maximizeCalls, 1);
        compare(bar.maximized, true);
        mouseDoubleClickSequence(bar.dragArea, 120, 16);
        wait(0);
        compare(win.normalCalls, 1);
        compare(bar.maximized, false);
    }

    function test_title_bar_uses_the_containing_window_by_default() {
        const bar = createTemporaryObject(titleBarComponent, testCase.Window.window.contentItem, {
            width: 800
        });
        compare(bar.hostWindow, testCase.Window.window);
    }

    function test_resize_handles_start_system_resize_and_hide_when_maximized() {
        const win = createFakeWindow();
        const handles = createTemporaryObject(resizeHandlesComponent, testCase.Window.window.contentItem, {
            width: 800, height: 600, targetWindow: win
        });
        verify(handles !== null);
        verify(handles.visible);

        mousePress(handles, 2, 300, Qt.LeftButton);
        mouseRelease(handles, 2, 300, Qt.LeftButton);
        wait(0);
        compare(win.resizeCalls, 1);
        compare(win.lastEdges, Qt.LeftEdge);

        mousePress(handles, 798, 598, Qt.LeftButton);
        mouseRelease(handles, 798, 598, Qt.LeftButton);
        wait(0);
        compare(win.resizeCalls, 2);
        compare(win.lastEdges, Qt.RightEdge | Qt.BottomEdge);

        win.visibility = Window.Maximized;
        wait(0);
        verify(!handles.visible);
        mousePress(handles, 2, 300, Qt.LeftButton);
        mouseRelease(handles, 2, 300, Qt.LeftButton);
        wait(0);
        compare(win.resizeCalls, 2);
    }
}
