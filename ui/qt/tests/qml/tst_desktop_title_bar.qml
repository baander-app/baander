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
