import QtQuick
import QtTest
import Baander.Theme
import Baander.Components
import Baander.Test

TestCase {
    id: testCase
    name: "OnScreenKeyboard"
    when: windowShown
    width: 1920
    height: 1080

    ScreenReader { id: reader }

    Component {
        id: keyboardComponent
        OnScreenKeyboard { width: 620 }
    }

    Component {
        id: textComponent
        TypedText {
            width: 620
            placeholder: "Search your library"
            icon: "search"
        }
    }

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function openKeyboard(properties) {
        const keyboard = create(keyboardComponent, properties);
        keyboard.focusInitial();
        return keyboard;
    }

    function focusedKey(keyboard) {
        const index = keyboard.keyItems().findIndex(key => key.activeFocus);
        return keyboard.keys[index] ?? "";
    }

    function press(key, times) {
        for (let i = 0; i < (times ?? 1); ++i) keyClick(key);
    }

    function test_the_arrows_and_ok_type() {
        const keyboard = openKeyboard();
        compare(focusedKey(keyboard), "a");
        press(Qt.Key_Return);
        press(Qt.Key_Right);
        press(Qt.Key_Return, 2);
        press(Qt.Key_Left);
        press(Qt.Key_Return);
        compare(keyboard.text, "abba");
        verify(keyboard.keyRepeater.itemAt(0).focusRing.visible);

        keyboard.focusKey(keyboard.keys.indexOf("delete"));
        press(Qt.Key_Return);
        compare(keyboard.text, "abb");
        keyboard.focusKey(keyboard.keys.indexOf("space"));
        press(Qt.Key_Return);
        compare(keyboard.text, "abb ");
    }

    function test_every_layout_has_its_signs_data() {
        return [
            { tag: "search", layout: "search", columns: 6, signs: "å0719", missing: ":/" },
            { tag: "address", layout: "address", columns: 9, signs: "h0:/.-_[]", missing: "å " },
            { tag: "digits", layout: "digits", columns: 3, signs: "0123456789", missing: "a" }
        ];
    }

    function test_every_layout_has_its_signs(data) {
        const keyboard = openKeyboard({ layout: data.layout, columns: data.columns });
        for (const sign of data.signs) verify(keyboard.keys.includes(sign), sign);
        for (const sign of data.missing) verify(!keyboard.keys.includes(sign), sign);
        verify(keyboard.keys.includes("delete"));
        // The keys lie beside each other and fill the width that they have.
        for (let i = 0; i < keyboard.keyCount; ++i) {
            const key = keyboard.keyRepeater.itemAt(i), next = keyboard.keyRepeater.itemAt(i + 1);
            verify(key.x >= 0 && key.x + key.width <= keyboard.width + 0.5, keyboard.keys[i]);
            verify(key.y + key.height <= keyboard.height, keyboard.keys[i]);
            verify(!next || next.y > key.y || next.x > key.x + key.width, keyboard.keys[i]);
        }
        const last = keyboard.keyRepeater.itemAt(keyboard.keyCount - 1);
        fuzzyCompare(last.x + last.width, keyboard.width, 0.5);
    }

    function test_the_arrows_reach_every_key() {
        const keyboard = openKeyboard();
        const seen = new Set();
        for (let row = 0; row < keyboard.rowCount; ++row) {
            for (let column = 0; column < 6; ++column) {
                seen.add(focusedKey(keyboard));
                press(Qt.Key_Right);
            }
            seen.add(focusedKey(keyboard));
            press(Qt.Key_Left, 6);
            press(Qt.Key_Down);
        }
        compare(seen.size, keyboard.keyCount);
        press(Qt.Key_Up);
        compare(focusedKey(keyboard), "2");
        press(Qt.Key_Right, 4);
        compare(focusedKey(keyboard), "6");
        press(Qt.Key_Down);
        compare(focusedKey(keyboard), "space");
    }

    function test_a_real_keyboard_types_signs_and_deletes() {
        const keyboard = openKeyboard();
        const typed = createTemporaryObject(spyComponent, testCase, { target: keyboard, signalName: "typed" });
        keyClick(Qt.Key_Space);
        compare(keyboard.text, "", "a space alone looks like nothing");
        for (const sign of ["1", "9", " ", "k", "x"]) keyClick(sign);
        compare(keyboard.text, "19 kx");
        keyClick(Qt.Key_Backspace);
        compare(keyboard.text, "19 k");
        compare(typed.count, 7);
        // Shortcuts and keys without a sign stay what they are.
        keyClick("a", Qt.ControlModifier);
        keyClick("a", Qt.AltModifier);
        keyClick(Qt.Key_F5);
        compare(keyboard.text, "19 k");
        compare(focusedKey(keyboard), "a", "typing moves no focus");
    }

    Component {
        id: spyComponent
        SignalSpy {}
    }

    function test_letters_that_no_test_can_press() {
        const keyboard = openKeyboard();
        const press = (text, modifiers) => keyboard.type({ text: text, key: 0, modifiers: modifiers ?? Qt.NoModifier });
        verify(press("é") && press("美") && press("@", Qt.ControlModifier | Qt.AltModifier));
        verify(!press("a", Qt.MetaModifier) && !press("\u0001") && !press("\u007f") && !press(""));
        compare(keyboard.text, "é美@");
        // The digits of a remote have a key and no text.
        verify(keyboard.type({ text: "", key: Qt.Key_7, modifiers: Qt.NoModifier }));
        keyboard.text += "😀";
        keyClick(Qt.Key_Backspace);
        compare(keyboard.text, "é美@7");
    }

    function test_an_address_has_no_spaces_and_a_pin_only_digits() {
        const address = openKeyboard({ layout: "address", columns: 9 });
        for (const sign of ["H", ":", "8"]) keyClick(sign);
        verify(!address.type({ text: " ", key: Qt.Key_Space, modifiers: Qt.NoModifier }));
        compare(address.text, "H:8");
        const pin = openKeyboard({ layout: "digits", columns: 3, maxLength: 4 });
        for (const sign of ["1", "x", "2", "3", "4", "5"]) keyClick(sign);
        compare(pin.text, "1234");
    }

    function test_a_screen_reader_hears_the_keys() {
        const keyboard = openKeyboard();
        const key = keyboard.keyRepeater.itemAt(keyboard.keys.indexOf("delete"));
        compare(reader.read(key).role, "Button");
        compare(reader.read(key).name, "Delete");
        keyboard.text = "ab";
        verify(reader.act(key, "Press"));
        compare(keyboard.text, "a");
    }

    function test_the_text_has_one_line_until_it_needs_more() {
        const field = create(textComponent);
        compare(field.label.text, "Search your library");
        const height = field.height;
        field.text = "abba";
        compare(field.label.text, "abba");
        compare(field.height, height);
        field.text = "a very long search that goes on and on beyond the end";
        tryVerify(() => field.height > height);
        verify(field.label.mapToItem(field, 0, field.label.height).y <= field.height);
        verify(!field.label.truncated);
    }
}
