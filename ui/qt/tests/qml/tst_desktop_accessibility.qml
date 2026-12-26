import QtQuick
import QtQuick.Window
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

/** What a screen reader and the keyboard get from the shared desktop controls. */
TestCase {
    id: testCase
    name: "DesktopAccessibility"
    when: windowShown
    width: 1024
    height: 768

    ScreenReader { id: reader }

    function init() { reader.spoken(); }

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    /** `item` has the role and the name, and of `on` and `off` only the first are its states. */
    function hears(item, role, name, on, off) {
        const heard = reader.read(item);
        compare(heard.role, role);
        compare(heard.name, name);
        for (const state of on || []) verify(heard.states.indexOf(state) >= 0, name + " is not " + state + ": " + heard.states);
        for (const state of off || []) verify(heard.states.indexOf(state) < 0, name + " is " + state);
        return heard;
    }

    Component { id: text; DesktopText { text: "Loading" } }
    Component { id: button; DesktopButton { text: "Save" } }
    Component { id: iconButton; DesktopIconButton { iconName: "shuffle" } }
    Component { id: toggle; DesktopSwitch { accessibleName: "Crossfade" } }
    Component { id: tick; DesktopCheckBox { text: "Subtitles" } }
    Component { id: slider; DesktopSlider { accessibleName: "Volume"; to: 1; value: 0.5; valueText: "50 percent" } }
    Component { id: field; DesktopTextField { label: "Name" } }
    Component { id: area; DesktopTextArea { label: "Notes" } }
    Component { id: row; DesktopListRow { title: "One"; subtitle: "Two"; trailingText: "3" } }
    Component { id: tabs; DesktopTabs { model: [{ key: "a", label: "First" }, { key: "b", label: "Second" }]; currentKey: "a" } }
    Component { id: combo; DesktopComboBox { label: "Order"; options: [{ value: "az", label: "A to Z" }, { value: "za", label: "Z to A" }]; value: "az" } }
    Component { id: dialog; DesktopDialog { title: "Delete playlist"; message: "This cannot be undone."; showCancel: true } }
    Component { id: menu; DesktopMenu { accessibleName: "Waterloo"
        model: [{ id: "play", label: "Play" }, { separator: true }, { id: "gone", label: "Delete", enabled: false }, { id: "add", label: "Add" }] } }
    Component { id: failure; DesktopErrorState { title: "Lyrics unavailable"; message: "No connection" } }

    function test_text_and_buttons() {
        hears(create(text), "StaticText", "Loading");
        const save = create(button);
        hears(save, "Button", "Save", [], ["checkable"]);
        let clicks = 0;
        save.clicked.connect(() => clicks += 1);
        verify(reader.act(save, "Press"));
        compare(clicks, 1);
        // The label of a button is no second object.
        compare(reader.children(save), []);
    }

    function test_a_button_with_a_state_says_it_when_it_is_off_too() {
        const shuffle = create(iconButton, { accessibleName: "Shuffle", tooltip: "Shuffle: off", twoState: true });
        compare(hears(shuffle, "Button", "Shuffle", ["checkable"], ["checked"]).description, "Shuffle: off");
        shuffle.checked = true;
        hears(shuffle, "Button", "Shuffle", ["checkable", "checked"]);
    }

    function test_the_ring_is_on_the_control_with_the_focus_data() {
        return [{ tag: "button", control: button }, { tag: "icon button", control: iconButton }, { tag: "switch", control: toggle },
                { tag: "check box", control: tick }, { tag: "slider", control: slider }, { tag: "list row", control: row }];
    }

    function test_the_ring_is_on_the_control_with_the_focus(data) {
        const item = create(data.control);
        const control = data.tag === "slider" ? item.control : item;
        const ring = findChild(item, "focusRing");
        verify(!ring.visible);
        // Any key: no control has the focus.
        keyClick(Qt.Key_F20);
        control.forceActiveFocus(Qt.TabFocusReason);
        verify(ring.visible);
        control.focus = false;
        verify(!ring.visible);

        mouseClick(control);
        control.forceActiveFocus(Qt.MouseFocusReason);
        verify(!ring.visible, "a click leaves no ring");
        keyClick(Qt.Key_Shift);
        verify(!ring.visible, "Shift is held for clicks too");
        keyClick(Qt.Key_F20);
        verify(ring.visible);
    }

    Component {
        id: cardWithButton
        FocusScope {
            id: card
            readonly property alias button: button
            readonly property alias ring: ring
            width: 200
            height: 100
            activeFocusOnTab: true
            DesktopFocusRing { id: ring; control: card }
            DesktopButton { id: button; text: "Options" }
        }
    }

    Component {
        id: requests
        Item {
            id: scope
            property var names: ["Ada", "Bo", "Cy", "Di", "Ed"]
            readonly property alias rows: rows
            width: 300
            height: 200
            Column {
                ArrowGroup {}
                Repeater {
                    id: rows
                    model: DesktopRowModel { items: scope.names.map(name => ({ publicId: name })) }
                    Row {
                        readonly property alias admit: admit
                        readonly property alias decline: decline
                        readonly property string name: JSON.parse(model.json).publicId
                        DesktopButton { id: admit; text: "Admit"; Accessible.name: text + ": " + parent.name }
                        DesktopButton { id: decline; text: "Decline"; Accessible.name: text + ": " + parent.name }
                    }
                }
            }
        }
    }

    function test_the_next_row_gets_the_focus_when_one_goes() {
        const list = create(requests);
        const focused = () => String(testCase.Window.window.activeFocusItem.Accessible.name);
        waitForRendering(list);
        list.rows.itemAt(2).decline.forceActiveFocus();
        // The focused row moves up before it goes.
        list.names = ["Bo", "Cy", "Di", "Ed"];
        waitForRendering(list);
        compare(focused(), "Decline: Cy");
        list.names = ["Bo", "Di", "Ed"];
        tryVerify(() => focused() === "Decline: Di");
        list.names = ["Bo"];
        tryVerify(() => focused() === "Decline: Bo");
        list.names = [];
        wait(20);
        list.names = ["Fay"];
        wait(20);
        verify(focused() !== "Admit: Fay" && focused() !== "Decline: Fay", "a new row takes no focus");
    }

    Component {
        id: requestsBelow
        FocusScope {
            id: page
            property var names: ["Ada", "Bo", "Cy"]
            property string answered: ""
            property alias above: above
            readonly property alias rows: rows
            width: 400
            height: 300
            DesktopButton { id: above; text: "Refresh" }
            Column {
                y: 50
                visible: page.names.length > 0
                ArrowGroup {}
                Repeater {
                    id: rows
                    model: DesktopRowModel { items: page.names.map(name => ({ publicId: name })) }
                    Row {
                        readonly property string name: JSON.parse(model.json).publicId
                        DesktopButton { text: "Open"; Accessible.name: text + ": " + parent.name }
                        DesktopButton { text: "Read"; Accessible.name: text + ": " + parent.name; visible: page.answered !== parent.name }
                        DesktopButton { text: "Delete"; Accessible.name: text + ": " + parent.name }
                    }
                }
            }
        }
    }

    function test_the_control_above_gets_the_focus_when_the_last_row_goes() {
        const page = create(requestsBelow, { names: ["Ada"] });
        waitForRendering(page);
        page.rows.itemAt(0).children[2].forceActiveFocus();
        page.names = [];
        tryVerify(() => page.above.activeFocus);
    }

    function test_a_row_that_goes_behind_a_dialog_leaves_the_focus_to_the_next() {
        const page = create(requestsBelow);
        const confirm = create(dialog);
        const focused = () => String(testCase.Window.window.activeFocusItem.Accessible.name);
        waitForRendering(page);
        page.rows.itemAt(1).children[2].forceActiveFocus();
        confirm.open();
        tryVerify(() => confirm.opened && confirm.contentItem.Window.activeFocusItem === confirm.confirmButton);
        page.names = ["Ada", "Cy"];
        wait(20);
        confirm.close();
        tryVerify(() => focused() === "Delete: Cy");
    }

    function test_a_control_that_hides_leaves_the_focus_to_the_one_before_it() {
        const page = create(requestsBelow);
        const focused = () => String(testCase.Window.window.activeFocusItem.Accessible.name);
        waitForRendering(page);
        page.rows.itemAt(1).children[1].forceActiveFocus();
        page.answered = "Bo";
        // The one after it moves to its place, and Return would delete the row.
        tryVerify(() => focused() === "Open: Bo");
    }

    Component {
        id: ticks
        Item {
            property alias list: list
            property alias above: above
            property int rows: 60
            width: 300
            height: 260
            DesktopButton { id: above; text: "Back" }
            ListView {
                id: list
                y: 60
                width: 300
                height: 200
                clip: true
                // Its own would go on to the rows below the last control.
                keyNavigationEnabled: false
                highlightFollowsCurrentItem: false
                model: parent.rows
                delegate: Item {
                    width: 300
                    height: 30
                    DesktopButton { visible: index % 25 === 3; text: "Row " + index }
                }
                ArrowGroup {}
                FocusReveal { view: list }
            }
        }
    }

    function test_the_arrow_keys_pass_rows_without_a_control() {
        const page = create(ticks);
        const focused = () => String(testCase.Window.window.activeFocusItem.Accessible.name);
        waitForRendering(page);
        page.above.forceActiveFocus();
        keyClick(Qt.Key_Tab);
        compare(focused(), "Row 3");
        for (const name of ["Row 28", "Row 53", "Row 53"]) {
            keyClick(Qt.Key_Down);
            compare(focused(), name);
            const top = testCase.Window.window.activeFocusItem.mapToItem(page.list, 0, 0).y;
            verify(top >= 0 && top <= 170, name + " is out of sight");
        }
        keyClick(Qt.Key_Up);
        compare(focused(), "Row 28");
        page.rows = 0;
        tryVerify(() => page.above.activeFocus);
    }

    Component {
        id: listOnPage
        DesktopScrollArea {
            property alias list: inner.listView
            width: 300
            height: 200
            Column {
                width: parent.width
                Repeater { model: 6; DesktopButton { text: "Above " + index } }
                DesktopListView {
                    id: inner
                    width: 280
                    height: 300
                    model: 40
                    delegate: DesktopButton { text: "Row " + index }
                }
            }
        }
    }

    function test_a_page_shows_the_control_that_a_list_in_it_scrolls_to() {
        const page = create(listOnPage);
        const seen = () => {
            const item = testCase.Window.window.activeFocusItem;
            const y = item.mapToItem(page, 0, 0).y;
            const inList = item.mapToItem(page.list, 0, 0).y;
            return y >= 0 && y + item.height <= page.height && inList >= 0 && inList + item.height <= page.list.height;
        };
        waitForRendering(page);
        page.list.itemAtIndex(0).forceActiveFocus();
        for (const key of [Qt.Key_End, Qt.Key_Up, Qt.Key_Home, Qt.Key_Down, Qt.Key_End]) {
            keyClick(key);
            verify(seen(), testCase.Window.window.activeFocusItem.text + " is out of sight");
        }
        page.list.positionViewAtBeginning();
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        keyClick(Qt.Key_Tab);
        compare(testCase.Window.window.activeFocusItem.text, "Row 39");
        verify(seen(), "Tab does not show the row it comes back to");
    }

    function test_only_the_control_that_gets_the_keys_has_a_ring() {
        const card = create(cardWithButton);
        keyClick(Qt.Key_F20);
        card.forceActiveFocus();
        verify(card.ring.visible);
        verify(!card.button.focusRing.visible);
        card.button.forceActiveFocus();
        verify(card.activeFocus);
        verify(!card.ring.visible);
        verify(card.button.focusRing.visible);
    }

    function test_switch_and_check_box() {
        const crossfade = create(toggle);
        hears(crossfade, "Switch", "Crossfade", ["checkable"], ["checked"]);
        verify(reader.act(crossfade, "Toggle"));
        hears(crossfade, "Switch", "Crossfade", ["checked"]);
        const subtitles = create(tick, { checked: true });
        hears(subtitles, "CheckBox", "Subtitles", ["checkable", "checked"]);
    }

    function test_slider_and_fields() {
        compare(hears(create(slider).control, "Slider", "Volume").description, "50 percent");
        const name = create(field);
        hears(name.input, "EditableText", "Name");
        name.errorText = "Give a name";
        compare(reader.read(name.input).description, "Give a name");
        wait(0);
        verify(reader.spoken().indexOf("Give a name") >= 0);
        hears(create(area).area, "EditableText", "Notes");
        hears(create(field, { label: "", placeholderText: "Search" }).input, "EditableText", "Search");
        // Qt gives a password no name.
        const password = create(field, { label: "Password", echoMode: TextInput.Password, text: "secret" });
        const heard = hears(password.input, "EditableText", "", ["password"]);
        compare(heard.description, "Password");
        verify(!heard.value.includes("secret"), "reads " + heard.value);
        password.errorText = "Too short";
        compare(reader.read(password.input).description, "Password. Too short");
    }

    function test_rows_and_tabs() {
        const one = create(row, { selected: true });
        hears(one, "ListItem", "One, Two, 3", ["selectable", "selected"]);
        const bar = create(tabs);
        const first = bar.repeater.itemAt(0);
        hears(first, "PageTab", "First", ["selected"]);
        hears(bar.repeater.itemAt(1), "PageTab", "Second", ["selectable"], ["selected"]);
    }

    function test_combo_box_moves_the_focus_through_its_options() {
        const order = create(combo, { width: 200 });
        const closed = hears(order, "ComboBox", "Order", [], ["expanded"]);
        compare(closed.description, "A to Z");
        order.open();
        tryVerify(() => order.popup.opened);
        const focused = () => testCase.Window.window.activeFocusItem;
        tryVerify(() => reader.read(focused()).role === "ListItem");
        hears(focused(), "ListItem", "A to Z", ["selected"]);
        keyClick(Qt.Key_Down);
        hears(focused(), "ListItem", "Z to A");
        keyClick(Qt.Key_Return);
        tryVerify(() => !order.popup.opened);
        compare(order.value, "za");
    }

    function test_dialog_and_menu_name_themselves() {
        const remove = create(dialog);
        remove.open();
        tryVerify(() => remove.opened);
        hears(remove.contentItem.parent, "Dialog", "Delete playlist");
        remove.close();

        const actions = create(menu);
        actions.showAt(20, 20);
        tryVerify(() => actions.opened);
        hears(actions.contentItem.parent, "PopupMenu", "Waterloo");
        const focused = () => testCase.Window.window.activeFocusItem;
        tryVerify(() => reader.read(focused()).name === "Play");
        compare(reader.read(focused()).role, "MenuItem");
        // Neither the separator nor the disabled entry takes the focus.
        keyClick(Qt.Key_Down);
        compare(reader.read(focused()).name, "Add");
        keyClick(Qt.Key_Escape);
        tryVerify(() => !actions.opened);
    }

    function test_a_failed_read_names_what_is_missing() {
        const lyrics = create(failure);
        const heard = hears(lyrics, "AlertMessage", "Lyrics unavailable");
        compare(heard.description, "No connection");
    }

    // ---- keys ----

    Component {
        id: longPage
        DesktopScrollArea {
            property alias buttons: buttons
            width: 300
            height: 200
            Column {
                width: parent.width
                spacing: 40
                Repeater {
                    id: buttons
                    model: 12
                    DesktopButton { text: "Button " + index }
                }
            }
        }
    }

    function test_the_page_scrolls_to_the_control_that_tab_reaches() {
        const page = create(longPage);
        const visibleNow = item => {
            const y = item.mapToItem(page, 0, 0).y;
            return y >= 0 && y + item.height <= page.height;
        };
        page.buttons.itemAt(0).forceActiveFocus();
        for (let i = 1; i < 12; ++i) {
            keyClick(Qt.Key_Tab);
            const button = page.buttons.itemAt(i);
            verify(button.activeFocus, "button " + i);
            verify(visibleNow(button), "button " + i + " is off the page");
        }
        for (let i = 10; i >= 0; --i) {
            keyClick(Qt.Key_Tab, Qt.ShiftModifier);
            verify(visibleNow(page.buttons.itemAt(i)), "button " + i + " is off the page on the way back");
        }
        // Focus that does not come from Tab leaves the page where it is.
        page.buttons.itemAt(11).forceActiveFocus();
        verify(!visibleNow(page.buttons.itemAt(11)));
    }

    Component {
        id: layer
        Item {
            property alias fence: fence
            property alias before: before
            property alias first: first
            property alias last: last
            width: 400
            height: 200
            DesktopButton { id: before; text: "Page" }
            FocusScope {
                id: scope
                y: 60
                width: 400
                height: 100
                DesktopButton { id: first; text: "First" }
                DesktopButton { id: last; x: 100; text: "Last" }
            }
            DesktopButton { y: 160; text: "Page too" }
            TabFence { id: fence; scope: scope; active: true }
        }
    }

    function test_tab_stays_in_a_layer_over_the_page() {
        const page = create(layer);
        page.first.forceActiveFocus();
        keyClick(Qt.Key_Tab);
        verify(page.last.activeFocus);
        keyClick(Qt.Key_Tab);
        verify(page.first.activeFocus);
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        verify(page.last.activeFocus);
        page.fence.active = false;
        keyClick(Qt.Key_Tab);
        verify(!page.first.activeFocus && !page.last.activeFocus);
        page.first.forceActiveFocus();
        page.fence.active = true;
        page.before.forceActiveFocus();
        keyClick(Qt.Key_Tab);
        verify(page.first.activeFocus);
    }

    Component {
        id: longLayer
        FocusScope {
            id: scope
            property alias buttons: longButtons
            width: 300
            height: 120
            DesktopScrollArea {
                anchors.fill: parent
                Column {
                    Repeater { id: longButtons; model: 12; DesktopButton { text: "Button " + index } }
                }
            }
            TabFence { scope: scope; active: true }
        }
    }

    function test_a_layer_scrolls_to_the_control_that_tab_reaches() {
        const layer = create(longLayer);
        const visibleNow = item => item.mapToItem(layer, 0, 0).y >= 0 && item.mapToItem(layer, 0, item.height).y <= layer.height;
        layer.buttons.itemAt(0).forceActiveFocus();
        for (const i of [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 0]) {
            keyClick(Qt.Key_Tab);
            verify(layer.buttons.itemAt(i).activeFocus && visibleNow(layer.buttons.itemAt(i)), "button " + i);
        }
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        verify(visibleNow(layer.buttons.itemAt(11)));
    }

    function test_keys_with_a_modifier_belong_to_the_shell() {
        compare(DesktopKeys.rowFor({ key: Qt.Key_Down, modifiers: Qt.NoModifier }, 1, 5), 2);
        compare(DesktopKeys.rowFor({ key: Qt.Key_Down, modifiers: Qt.KeypadModifier }, 1, 5), 2);
        compare(DesktopKeys.rowFor({ key: Qt.Key_Down, modifiers: Qt.ShiftModifier }, 1, 5), -1);
    }

    Component {
        id: listLayer
        FocusScope {
            id: scope
            property alias list: list
            property alias close: close
            width: 400
            height: 200
            ListView {
                id: list
                width: 200
                height: 200
                activeFocusOnTab: true
                model: 3
                delegate: Item { width: 200; height: 20 }
            }
            DesktopButton { id: close; x: 200; visible: false; text: "Close" }
            TabFence { scope: scope; active: true }
        }
    }

    /** The focused row is no stop of Tab itself, so the focus chain never comes back to it. */
    function test_tab_in_a_layer_starts_from_the_list_around_a_row() {
        const layer = create(listLayer);
        layer.list.forceActiveFocus();
        verify(layer.list.itemAtIndex(0).activeFocus);
        keyClick(Qt.Key_Tab);
        verify(layer.list.activeFocus);
        layer.close.visible = true;
        keyClick(Qt.Key_Tab);
        verify(layer.close.activeFocus);
        keyClick(Qt.Key_Tab);
        verify(layer.list.activeFocus);
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        verify(layer.close.activeFocus);
    }

    // ---- groups of controls ----

    /** A button, four cards in rows of three, of which each holds another button, and a button. */
    Component {
        id: grid
        Column {
            property alias before: before
            property alias cards: cards
            property alias after: after
            DesktopButton { id: before; text: "Before" }
            Flow {
                width: 330
                spacing: 10

                ArrowGroup {}

                Repeater {
                    id: cards
                    model: 4
                    FocusScope {
                        readonly property alias more: more
                        width: 100
                        height: 80
                        activeFocusOnTab: true
                        DesktopButton { id: more; x: 60; y: 50; width: 30; height: 24; text: "More" }
                    }
                }
            }
            DesktopButton { id: after; text: "After" }
        }
    }

    Component {
        id: longList
        ListView {
            width: 200
            height: 90
            model: 200
            cacheBuffer: 0
            highlightFollowsCurrentItem: false

            ArrowGroup {}
            FocusReveal { view: parent }

            delegate: DesktopButton { width: 200; height: 30; text: "Row " + index }
        }
    }

    /** Rows of an array, which a change replaces, with two controls each. */
    Component {
        id: replacedList
        ListView {
            property var titles: Array.from({ length: 40 }, (_, index) => "Song " + index)
            width: 200
            height: 90
            model: titles
            highlightFollowsCurrentItem: false

            ArrowGroup {}
            FocusReveal { view: parent }

            delegate: Item {
                width: 200
                height: 30
                DesktopButton { width: 80; height: 24; text: "Move " + modelData }
                DesktopButton { x: 100; width: 80; height: 24; text: "Remove " + modelData }
            }
        }
    }

    function focused() { return testCase.Window.window.activeFocusItem; }

    function test_a_grid_is_one_tab_stop_with_arrow_keys_inside() {
        const page = create(grid);
        waitForRendering(page);
        const card = index => page.cards.itemAt(index);
        const press = (key, item, modifiers) => {
            keyClick(key, modifiers || Qt.NoModifier);
            compare(focused(), item);
        };
        page.before.forceActiveFocus();
        press(Qt.Key_Tab, card(0));
        // Right passes the button in a card, up and down stay in the column.
        press(Qt.Key_Right, card(0).more);
        press(Qt.Key_Right, card(1));
        press(Qt.Key_Left, card(0).more);
        press(Qt.Key_Down, card(3).more);
        press(Qt.Key_Left, card(3));
        press(Qt.Key_Up, card(0));
        press(Qt.Key_End, card(3));
        press(Qt.Key_Right, card(3).more);
        press(Qt.Key_Right, card(3).more);
        press(Qt.Key_Home, card(0));
        press(Qt.Key_Down, card(3));
        // Tab leaves, and comes back to where it was from either side.
        press(Qt.Key_Tab, page.after);
        press(Qt.Key_Tab, card(3), Qt.ShiftModifier);
        press(Qt.Key_Tab, page.before, Qt.ShiftModifier);
        press(Qt.Key_Tab, card(3));
        // A click goes where it is.
        mouseClick(card(1).more);
        verify(card(1).more.activeFocus);
        press(Qt.Key_Tab, page.after);
        // The control it would come back to can be gone.
        card(1).visible = false;
        press(Qt.Key_Tab, card(3).more, Qt.ShiftModifier);
    }

    function test_arrow_keys_reach_the_rows_a_list_has_not_made_yet() {
        const list = create(longList);
        waitForRendering(list);
        list.itemAtIndex(0).forceActiveFocus(Qt.TabFocusReason);
        for (let i = 1; i <= 20; ++i) {
            keyClick(Qt.Key_Down);
            compare(focused().text, "Row " + i);
        }
        verify(list.contentY > 0);
        keyClick(Qt.Key_End);
        compare(focused().text, "Row 199");
        keyClick(Qt.Key_Down);
        compare(focused().text, "Row 199");
        // The row keeps the focus out of sight.
        list.contentY = 0;
        waitForRendering(list);
        compare(focused().text, "Row 199");
        keyClick(Qt.Key_Up);
        compare(focused().text, "Row 198");
        list.contentY = 0;
        waitForRendering(list);
        keyClick(Qt.Key_Home);
        compare(focused().text, "Row 0");
    }

    function test_the_focus_keeps_its_place_when_a_list_is_replaced() {
        const list = create(replacedList);
        waitForRendering(list);
        list.itemAtIndex(0).children[1].forceActiveFocus(Qt.TabFocusReason);
        for (let i = 0; i < 7; ++i) keyClick(Qt.Key_Down);
        compare(focused().text, "Remove Song 7");
        list.titles = list.titles.filter(title => title !== "Song 7");
        tryVerify(() => focused().text === "Remove Song 8");
        keyClick(Qt.Key_Down);
        compare(focused().text, "Remove Song 9");
        // The last one is gone.
        keyClick(Qt.Key_End);
        compare(focused().text, "Remove Song 39");
        list.titles = list.titles.slice(0, -1);
        tryVerify(() => focused().text === "Remove Song 38");
        // The focus that a list gives back shows no ring to someone who clicks.
        mouseClick(focused());
        list.titles = list.titles.slice(0, -1);
        tryVerify(() => focused().text === "Remove Song 37");
        verify(!focused().focusRing.visible);
        list.titles = [];
        keyClick(Qt.Key_Down);
        list.titles = ["One"];
        list.itemAtIndex(0).children[0].forceActiveFocus(Qt.TabFocusReason);
        compare(focused().text, "Move One");
    }
}
