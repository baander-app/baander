import QtQuick
import QtQuick.Window
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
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
        control.forceActiveFocus(Qt.TabFocusReason);
        verify(ring.visible);
        control.focus = false;
        verify(!ring.visible);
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
}
