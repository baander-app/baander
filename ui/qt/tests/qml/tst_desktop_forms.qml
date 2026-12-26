import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Window
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Test

/** What the keyboard does in dialogs, forms and long pages, and what a screen reader hears of an error. */
TestCase {
    id: testCase
    name: "DesktopForms"
    when: windowShown
    width: 1024
    height: 768

    ScreenReader { id: reader }
    HeldKey { id: held }

    function init() { reader.spoken(); }

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function opened(component, properties) {
        const dialog = create(component, properties);
        dialog.open();
        tryCompare(dialog, "opened", true);
        wait(0);
        return dialog;
    }

    /** Until a reader has said `text`; `tryVerify` alone asks once more after that, when `spoken` is empty again. */
    function hears(text) {
        let said = [];
        tryVerify(() => {
            said = said.concat(reader.spoken());
            return said.indexOf(text) >= 0;
        });
    }

    Component {
        id: form
        DesktopDialog {
            id: formDialog
            property var decisions: []
            property Item name: null
            property Item notes: null
            title: "New playlist"
            confirmText: "Create"
            onAccepted: decisions = decisions.concat("accepted")
            onRejected: decisions = decisions.concat("rejected")
            contentComponent: Component {
                Column {
                    width: parent ? parent.width : 0
                    DesktopTextField { width: parent.width; label: "Name"; Component.onCompleted: formDialog.name = this }
                    DesktopTextArea { width: parent.width; label: "Notes"; Component.onCompleted: formDialog.notes = this }
                }
            }
        }
    }
    Component { id: question; DesktopDialog { title: "Delete playlist"; message: "This cannot be undone."; danger: true } }
    Component { id: notice; DesktopDialog { title: "Party"; message: "The party is over." } }
    Component {
        id: popup
        DesktopPopup {
            accessibleName: "Rename"
            modal: true
            focus: true
            property Item field: field
            contentItem: Column { DesktopTextField { id: field; width: 200; label: "Name"; text: "Kitchen" } }
        }
    }

    function test_a_form_opens_with_the_focus_in_its_first_field() {
        const dialog = opened(form);
        tryCompare(dialog.name.input, "activeFocus", true);
        const rename = opened(popup);
        tryCompare(rename.field.input, "activeFocus", true);
        compare(rename.field.input.selectedText, "Kitchen");
    }

    function test_a_question_opens_with_the_focus_on_its_safe_answer() {
        tryCompare(opened(question).cancelButton, "activeFocus", true);
        tryCompare(opened(notice).confirmButton, "activeFocus", true);
    }

    function test_a_dialog_opened_again_starts_where_it_did_before() {
        const dialog = opened(question);
        tryCompare(dialog.cancelButton, "activeFocus", true);
        dialog.confirmButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(dialog, "visible", false);
        dialog.open();
        tryCompare(dialog, "opened", true);
        tryCompare(dialog.cancelButton, "activeFocus", true);
        dialog.close();

        const entry = opened(form);
        entry.notes.focusInput();
        keyClick(Qt.Key_Escape);
        tryCompare(entry, "visible", false);
        entry.open();
        tryCompare(entry, "opened", true);
        tryCompare(entry.name.input, "activeFocus", true);
    }

    Component {
        id: opener
        Column {
            id: openerColumn
            property alias button: openButton
            property alias dialog: openedDialog
            property alias allow: allowSwitch
            property int presses: 0
            DesktopButton {
                id: openButton
                text: "Share"
                onClicked: { openerColumn.presses += 1; openedDialog.open(); }
            }
            DesktopPopup {
                id: openedDialog
                accessibleName: "Share"
                modal: true
                focus: true
                contentItem: Column { DesktopSwitch { id: allowSwitch; accessibleName: "Let others edit" } }
            }
        }
    }

    function test_a_held_return_presses_nothing_in_the_dialog_it_opened() {
        const column = create(opener);
        column.button.forceActiveFocus();
        keyPress(Qt.Key_Return);
        tryCompare(column.dialog, "opened", true);
        tryCompare(column.allow, "activeFocus", true);
        held.repeat(column.allow, Qt.Key_Return);
        keyRelease(Qt.Key_Return);
        compare(column.allow.checked, false);
        keyClick(Qt.Key_Return);
        compare(column.allow.checked, true);

        // A control that keeps the focus goes on, as for a step that is repeated.
        keyClick(Qt.Key_Escape);
        tryCompare(column.dialog, "visible", false);
        column.button.forceActiveFocus();
        column.button.clicked.connect(column.dialog.close);
        const before = column.presses;
        keyPress(Qt.Key_Return);
        held.repeat(column.button, Qt.Key_Return);
        keyRelease(Qt.Key_Return);
        compare(column.presses, before + 2);
    }

    Component {
        id: refusal
        DesktopDialog {
            title: "Delete library"
            danger: true
            holdsInput: false
            contentComponent: Component { DesktopErrorText { text: "The library is being scanned." } }
        }
    }
    Component {
        id: secret
        DesktopDialog {
            title: "New secret"
            confirmText: "Done"
            showCancel: false
            contentComponent: Component { DesktopTextField { accessibleName: "Client secret"; readOnly: true; text: "s3cret" } }
        }
    }

    function test_content_that_nobody_fills_in_leaves_the_dialog_as_it_is() {
        const dialog = opened(refusal);
        tryCompare(dialog.cancelButton, "activeFocus", true);
        mouseClick(testCase.Window.window.contentItem, 4, 4);
        tryCompare(dialog, "opened", false);
        // The focus in the field would have a reader say the secret.
        tryCompare(opened(secret).confirmButton, "activeFocus", true);
    }

    Component {
        id: fencedList
        Column {
            property alias entries: entries
            property alias closer: closer
            FocusScope {
                id: fenced
                width: 200
                height: 120
                TabFence { scope: fenced; active: true }
                DesktopButton { id: closer; text: "Close" }
                Column {
                    id: entries
                    y: 40
                    ArrowGroup {}
                    DesktopButton { text: "First" }
                    DesktopButton { text: "Second" }
                }
            }
            DesktopButton { text: "Outside" }
        }
    }

    function test_tab_from_a_list_stays_in_a_layer_over_the_page() {
        const column = create(fencedList);
        column.entries.children[0].forceActiveFocus();
        keyClick(Qt.Key_Tab);
        verify(column.closer.activeFocus);
        keyClick(Qt.Key_Backtab);
        verify(DesktopKeys.holds(column.entries, testCase.Window.window.activeFocusItem));
    }

    function test_escape_closes_a_form_from_any_field() {
        for (const field of ["name", "notes"]) {
            const dialog = opened(form);
            dialog[field].focusInput();
            wait(0);
            keyClick(Qt.Key_Escape);
            tryCompare(dialog, "opened", false);
            compare(dialog.decisions, ["rejected"]);
        }
    }

    function test_return_in_a_field_accepts_a_form() {
        const dialog = opened(form);
        dialog.name.focusInput();
        keyClick(Qt.Key_Return);
        tryCompare(dialog, "opened", false);
        compare(dialog.decisions, ["accepted"]);

        const search = opened(form, { returnAccepts: false });
        search.name.focusInput();
        keyClick(Qt.Key_Return);
        compare(search.decisions, []);
        search.confirmButton.enabled = false;
        search.returnAccepts = true;
        keyClick(Qt.Key_Enter);
        compare(search.decisions, []);
        search.confirmButton.enabled = true;
        // In several lines it begins the next one.
        search.notes.focusInput();
        keyClick(Qt.Key_Return);
        compare(search.decisions, []);
        compare(search.notes.text, "\n");
    }

    function test_a_click_outside_keeps_a_form_and_closes_a_notice() {
        const dialog = opened(form);
        mouseClick(testCase.Window.window.contentItem, 4, 4);
        wait(0);
        compare(dialog.opened, true);
        dialog.close();
        tryCompare(dialog, "visible", false);
        const told = opened(notice);
        mouseClick(testCase.Window.window.contentItem, 4, 4);
        tryCompare(told, "opened", false);
    }

    Component {
        id: fields
        Column {
            property alias before: before
            property alias area: area
            property alias after: after
            DesktopTextField { id: before; width: 200; label: "Before" }
            DesktopTextArea { id: area; width: 200; label: "Notes" }
            DesktopButton { id: after; text: "After" }
        }
    }

    function test_tab_leaves_a_text_area() {
        const column = create(fields);
        column.before.focusInput();
        keyClick(Qt.Key_Tab);
        tryCompare(column.area.area, "activeFocus", true);
        keyClick(Qt.Key_Tab);
        tryCompare(column.after, "activeFocus", true);
        keyClick(Qt.Key_Backtab);
        tryCompare(column.area.area, "activeFocus", true);
        keyClick(Qt.Key_Backtab);
        tryCompare(column.before.input, "activeFocus", true);
        compare(column.area.text, "");
    }

    Component {
        id: longPage
        FocusScope {
            id: page
            property alias button: button
            property alias area: area
            property alias list: list
            width: 400
            height: 300
            Keys.onPressed: event => event.accepted = DesktopKeys.scrolls(event, page)
            DesktopScrollArea {
                id: area
                width: 300
                height: 300
                Column {
                    DesktopButton { id: button; text: "First" }
                    Rectangle { width: 10; height: 2000 }
                }
            }
            ListView {
                id: list
                x: 300
                width: 100
                height: 100
                model: 50
                delegate: DesktopButton { text: "Row " + index }
            }
        }
    }

    function test_the_paging_keys_scroll_what_holds_the_focus() {
        const page = create(longPage);
        const view = page.area.flickableItem;
        page.forceActiveFocus();
        keyClick(Qt.Key_PageDown);
        compare(view.contentY, 270);
        page.button.forceActiveFocus();
        keyClick(Qt.Key_PageDown);
        compare(view.contentY, 540);
        keyClick(Qt.Key_PageUp);
        compare(view.contentY, 270);
        keyClick(Qt.Key_End);
        compare(view.contentY, view.contentHeight - view.height);
        keyClick(Qt.Key_Home);
        compare(view.contentY, 0);
        keyClick(Qt.Key_PageUp);
        compare(view.contentY, 0);
        keyClick(Qt.Key_PageDown, Qt.ControlModifier);
        keyClick(Qt.Key_Down, Qt.ControlModifier);
        compare(view.contentY, 0);
        keyClick(Qt.Key_Down);
        compare(view.contentY, DesktopTheme.scaled(48));
        keyClick(Qt.Key_Up);
        compare(view.contentY, 0);
        page.list.itemAtIndex(0).forceActiveFocus();
        keyClick(Qt.Key_PageDown);
        compare(page.list.contentY, 90);
        compare(view.contentY, 0);
    }

    Component {
        id: longNotice
        DesktopDialog { title: "Report"; message: Array(200).fill("One line of a long report.").join("\n") }
    }

    function test_the_paging_keys_scroll_a_long_dialog() {
        const dialog = opened(longNotice);
        const view = dialog.contentItem;
        verify(view.contentHeight > view.height);
        dialog.confirmButton.forceActiveFocus();
        keyClick(Qt.Key_PageDown);
        verify(view.contentY > 0);
        keyClick(Qt.Key_Home);
        compare(view.contentY, 0);
    }

    Component {
        id: longText
        Column {
            id: textColumn
            property alias button: button
            property alias area: area
            Keys.onPressed: event => event.accepted = DesktopKeys.scrolls(event, textColumn)
            DesktopButton { id: button; text: "Lyrics" }
            DesktopScrollArea {
                id: area
                width: 200
                height: 100
                readable: true
                Accessible.role: Accessible.StaticText
                Accessible.name: "Lyrics"
                Rectangle { implicitWidth: 10; implicitHeight: 500 }
            }
        }
    }

    function test_a_long_text_is_a_tab_stop_that_the_arrow_keys_scroll() {
        const column = create(longText);
        column.button.forceActiveFocus();
        keyClick(Qt.Key_Tab);
        tryCompare(column.area, "activeFocus", true);
        keyClick(Qt.Key_Down);
        verify(column.area.flickableItem.contentY > 0);
        keyClick(Qt.Key_Up);
        compare(column.area.flickableItem.contentY, 0);
        column.button.forceActiveFocus();
        column.area.readable = false;
        keyClick(Qt.Key_Tab);
        compare(column.area.activeFocus, false);
    }

    Component {
        id: genres
        DesktopComboBox {
            width: 200
            accessibleName: "Genre"
            value: "Ambient"
            options: ["Ambient", "Blues", "Drum and bass", "Drone", { label: "Dub", value: "dub", disabled: true }, "Disco"]
        }
    }

    function test_typed_letters_find_an_option() {
        const box = create(genres);
        const list = box.popup.contentItem.children[0];
        box.forceActiveFocus();
        keyClick("b");
        tryCompare(box.popup, "opened", true);
        compare(list.currentIndex, 1);
        // The same letter again goes on through its options and passes the disabled one over.
        box.typed = "";
        for (const index of [2, 3, 5, 2]) {
            keyClick("d");
            compare(list.currentIndex, index);
        }
        box.typed = "";
        for (const letter of "drum a") keyClick(letter);
        compare(list.currentIndex, 2);
        compare(box.popup.opened, true);
        box.typed = "";
        keyClick(Qt.Key_Return);
        compare(box.value, "Drum and bass");
        tryCompare(box.popup, "opened", false);
    }

    Component {
        id: failing
        Item {
            property alias message: message
            DesktopErrorText { id: message; width: 200 }
        }
    }

    function test_an_error_is_spoken_when_it_appears_and_changes() {
        const place = create(failing);
        wait(0);
        compare(reader.spoken(), []);
        compare(place.message.visible, false);
        place.message.text = "The password is wrong.";
        hears("The password is wrong.");
        compare(reader.read(place.message).role, "AlertMessage");
        // The same error once more, after another try.
        place.message.text = "";
        place.message.text = "The password is wrong.";
        hears("The password is wrong.");
        place.message.failed = false;
        place.message.text = "Saving…";
        wait(0);
        compare(reader.spoken(), []);
        // Out of sight, as in a closed dialog.
        place.visible = false;
        place.message.failed = true;
        place.message.text = "No connection.";
        wait(0);
        compare(reader.spoken(), []);
        place.visible = true;
        hears("No connection.");
    }
}
