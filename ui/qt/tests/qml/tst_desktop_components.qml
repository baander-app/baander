import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Window
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components

TestCase {
    id: testCase
    name: "DesktopComponents"
    when: windowShown
    width: 1024
    height: 768

    /** A focus ring shows after a key only, also when the test before used the pointer. */
    function init() { keyClick(Qt.Key_F24); }

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function pressKey(key) {
        keyClick(key);
        wait(0);
    }

    Component {
        id: buttonComponent
        DesktopButton { text: "Save" }
    }

    function test_button_clicks_and_focuses_with_keyboard() {
        const button = create(buttonComponent, { variant: "primary", iconName: "check" });
        verify(button !== null);
        let clicks = 0;
        button.clicked.connect(function() { clicks += 1; });
        button.forceActiveFocus();
        wait(0);
        verify(button.activeFocus);
        verify(button.focusRing.visible);
        pressKey(Qt.Key_Return);
        compare(clicks, 1);
        button.enabled = false;
        pressKey(Qt.Key_Return);
        compare(clicks, 1);
        compare(button.variant, "primary");
    }

    Component {
        id: bleedComponent
        Rectangle {
            id: page
            property alias area: area
            width: 200
            height: 100
            color: DesktopTheme.color.background
            Item {
                anchors.fill: parent
                anchors.margins: 20
                DesktopScrollArea {
                    id: area
                    anchors.fill: parent
                    bleed: 8
                    Rectangle {
                        width: parent.width
                        height: 30
                        color: DesktopTheme.color.card
                        Rectangle { x: -6; width: 6; height: 30; color: DesktopTheme.color.destructive }
                        Rectangle { x: parent.width; width: 6; height: 30; color: DesktopTheme.color.destructive }
                    }
                }
            }
        }
    }

    function test_a_scroll_area_shows_what_reaches_over_its_sides() {
        const page = create(bleedComponent);
        waitForRendering(page);
        compare(page.area.availableWidth, 160);
        const image = grabImage(page);
        verify(Qt.colorEqual(image.pixel(17, 30), DesktopTheme.color.destructive));
        verify(Qt.colorEqual(image.pixel(183, 30), DesktopTheme.color.destructive));
    }

    function test_checkable_button_and_icon_button_tooltip() {
        const button = create(buttonComponent, { checkable: true, text: "Mute" });
        let clicks = 0;
        button.clicked.connect(function() { clicks += 1; });
        button.activate();
        compare(button.checked, true);
        compare(clicks, 1);
        const icon = create(iconComponent, { iconName: "search", tooltip: "Search" });
        verify(icon.iconOnly);
        compare(icon.tooltip, "Search");
    }

    function test_a_button_shows_that_it_is_on_in_every_theme() {
        const icon = create(iconComponent, { iconName: "shuffle", variant: "ghost" });
        const tab = create(buttonComponent, { iconName: "queue", variant: "ghost" });
        for (const mood of DesktopTheme.moodNames) for (const accent of DesktopTheme.accentNames) {
            DesktopTheme.applyTheme(mood, accent);
            icon.checked = tab.checked = false;
            const off = String(icon.fillColor);
            compare(icon.onMark.visible, false);
            icon.checked = tab.checked = true;
            verify(String(icon.fillColor) !== off);
            verify(Qt.colorEqual(icon.fillColor, DesktopTheme.color.selected));
            verify(Qt.colorEqual(icon.icon.color, DesktopTheme.color.stateAccentText));
            // The neutral accent is close to the text colour, so the dot has to tell the states apart.
            compare(icon.onMark.visible, true);
            compare(tab.onMark.visible, false);
            verify(Qt.colorEqual(tab.foregroundColor, DesktopTheme.color.foreground));
        }
        DesktopTheme.applyTheme("dark", "violet");
    }

    function test_an_icon_only_button_centres_its_icon() {
        for (const size of ["iconXs", "iconSm", "icon", "iconLg", "sm"]) for (const width of [0, 48]) {
            const button = create(iconComponent, { iconName: "shuffle", size: size, alignment: Text.AlignLeft });
            if (width > 0) button.width = width;
            compare(button.icon.mapToItem(button, button.icon.width / 2, 0).x, button.width / 2, size);
        }
    }

    function test_hover_and_press_change_a_buttons_fill() {
        for (const variant of ["secondary", "ghost", "outline"]) {
            const button = create(buttonComponent, { variant: variant, x: 100, y: 100 });
            mouseMove(testCase.Window.window.contentItem, 10, 10);
            tryCompare(button, "hovered", false);
            const rest = String(button.fillColor);
            mouseMove(button, 10, 10);
            tryCompare(button, "hovered", true);
            verify(Qt.colorEqual(button.fillColor, DesktopTheme.color.hover));
            verify(String(button.fillColor) !== rest);
            mousePress(button, 10, 10);
            verify(Qt.colorEqual(button.fillColor, DesktopTheme.color.pressed));
            mouseRelease(button, 10, 10);
            button.checked = true;
            verify(button.hovered);
            verify(Qt.colorEqual(button.fillColor, DesktopTheme.color.selected));
            button.visible = false;
        }
    }

    Component {
        id: iconComponent
        DesktopIconButton { tooltip: "Search" }
    }

    function test_text_field_accepts_text() {
        const field = create(textFieldComponent, { placeholderText: "Search..." });
        let accepted = 0;
        field.accepted.connect(function() { accepted += 1; });
        field.focusInput();
        wait(0);
        keyClick(Qt.Key_A);
        keyClick(Qt.Key_B);
        compare(field.text, "ab");
        pressKey(Qt.Key_Return);
        compare(accepted, 1);
        field.errorText = "Required";
        wait(0);
        verify(field.hasError);
    }

    Component {
        id: textFieldComponent
        DesktopTextField { width: 200 }
    }

    function test_text_area_holds_multiline_text() {
        const area = create(textAreaComponent, { text: "line one\nline two" });
        verify(area !== null);
        area.focusInput();
        wait(0);
        compare(area.text, "line one\nline two");
        compare(area.scrollView.visible, true);
    }

    Component {
        id: textAreaComponent
        DesktopTextArea { width: 220; height: 120 }
    }

    function test_checkbox_and_switch_toggle() {
        const check = create(checkboxComponent, { text: "Remember me" });
        let toggles = 0;
        check.toggled.connect(function(value) { toggles += value ? 1 : -1; });
        check.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Space);
        compare(check.checked, true);
        compare(toggles, 1);
        check.toggle();
        compare(check.checked, false);

        const toggle = create(switchComponent, { text: "Enabled" });
        let changes = 0;
        toggle.toggled.connect(function() { changes += 1; });
        toggle.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        compare(toggle.checked, true);
        compare(changes, 1);
    }

    Component { id: checkboxComponent; DesktopCheckBox {} }
    Component { id: switchComponent; DesktopSwitch {} }

    function test_slider_and_combobox() {
        const slider = create(sliderComponent, { from: 0, to: 100, value: 42 });
        verify(slider !== null);
        compare(slider.value, 42);
        compare(slider.control.value, 42);
        slider.value = 64;
        wait(0);
        compare(slider.control.value, 64);

        const combo = create(comboComponent, {
            options: [{ label: "Albums", value: "albums" }, { label: "Artists", value: "artists" }],
            value: "albums"
        });
        compare(combo.currentLabel, "Albums");
        let selected = "";
        combo.optionSelected.connect(function(value) { selected = value; });
        combo.selectIndex(1);
        compare(selected, "artists");
        compare(combo.value, "artists");
        compare(combo.currentLabel, "Artists");
        combo.open();
        wait(0);
        compare(combo.popup.opened, true);
        combo.close();
        wait(0);
        compare(combo.popup.opened, false);
        verify(!combo.opensUpward);
        compare(combo.popup.y, combo.height + combo.popupGap);

        const bottomCombo = create(comboComponent, {
            y: testCase.height - 40,
            width: 180,
            options: [{ label: "Albums", value: "albums" }, { label: "Artists", value: "artists" }],
            value: "albums"
        });
        bottomCombo.open();
        wait(0);
        verify(bottomCombo.opensUpward);
        compare(bottomCombo.popup.height, bottomCombo.preferredPopupHeight());
        verify(bottomCombo.popup.y < 0);
        verify(bottomCombo.popup.height >= bottomCombo.optionCount * (bottomCombo.optionHeight + 2) + 6);
        bottomCombo.close();
        wait(0);
    }

    Component { id: sliderComponent; DesktopSlider { width: 200 } }
    Component { id: comboComponent; DesktopComboBox { width: 180 } }

    function test_slider_shows_a_value_that_came_before_its_range() {
        const slider = create(sliderComponent, { from: 0, to: 1, value: 5025 })
        compare(slider.control.value, 1)
        slider.to = 11000
        compare(slider.control.value, 5025)
        slider.from = 6000
        compare(slider.control.value, 6000)
        slider.from = 0
        compare(slider.control.value, 5025)
    }

    function test_slider_steps_by_key_from_the_value_it_shows() {
        const slider = create(sliderComponent, { value: 40 })
        const committed = []
        slider.committed.connect(value => {
            committed.push(value)
            slider.value = value
        })
        slider.control.forceActiveFocus()

        pressKey(Qt.Key_Right)
        pressKey(Qt.Key_Right)
        pressKey(Qt.Key_Left)

        compare(committed, [41, 42, 41])
        compare(slider.control.value, 41)

        slider.value = 70
        compare(slider.control.value, 70)
    }

    function test_the_filled_part_of_a_slider_is_thicker_than_the_empty_one() {
        const level = create(sliderComponent, { value: 25 })
        compare([level.filling.height, level.groove.height, level.filling.width], [4, 2, level.control.background.width / 4])
        compare(level.filling.y + 2, level.groove.y + 1)
        const upright = create(sliderComponent, { value: 25, orientation: Qt.Vertical })
        compare([upright.filling.width, upright.groove.width, upright.filling.height], [4, 2, upright.control.background.height / 4])
        compare(upright.filling.y + upright.filling.height, upright.control.background.height)
        compare(upright.filling.x + 2, upright.groove.x + 1)
    }

    function test_the_ring_over_a_page_is_told_from_white_and_black_paper() {
        const button = create(buttonComponent, { text: "Next page", onPaper: true })
        pressKey(Qt.Key_Shift)
        button.forceActiveFocus(Qt.TabFocusReason)
        const ring = button.focusRing
        verify(ring.visible && ring.edge.visible)
        // Two points of edge, the ring, and two points of edge, which fill the gap to the control as well.
        compare(ring.edge.width - ring.width, 4)
        compare(ring.edge.border.width, 6)
        for (const mood of ["light", "balanced", "dark", "black"]) {
            DesktopTheme.applyTheme(mood, "violet")
            verify(contrast(ring.border.color, ring.edge.border.color) >= 3, mood + ": " + contrast(ring.border.color, ring.edge.border.color))
        }
        DesktopTheme.applyTheme("dark", "violet")
        button.onPaper = false
        verify(!ring.edge.visible)
    }

    function test_a_mirrored_slider_begins_at_the_right() {
        const slider = create(sliderComponent, { from: 1, to: 11, value: 3, mirrored: true })
        const control = slider.control, fill = slider.filling
        compare(fill.width, control.background.width * 0.2)
        compare(fill.x + fill.width, control.background.width)
        verify(control.handle.x > control.width / 2)
        slider.committed.connect(value => slider.value = value)
        control.forceActiveFocus()
        pressKey(Qt.Key_Left)
        compare(slider.value, 4)
        pressKey(Qt.Key_Right)
        compare(slider.value, 3)
        mouseClick(control, 2, control.height / 2)
        compare(slider.value, 11)
        verify(control.handle.x < control.width / 2)

        const usual = create(sliderComponent, { from: 1, to: 11, value: 3 })
        compare(usual.control.background.children[0].x, 0)
    }

    function test_tabs_select_and_emit() {
        const tabs = create(tabsComponent, {
            model: [
                { key: "nowPlaying", label: "Now Playing" },
                { key: "queue", label: "Queue" },
                { key: "lyrics", label: "Lyrics" }
            ],
            currentKey: "nowPlaying"
        });
        let selected = "";
        tabs.tabSelected.connect(function(key) { selected = key; });
        compare(tabs.count, 3);
        tabs.select("queue");
        compare(tabs.currentKey, "queue");
        compare(selected, "queue");
        tabs.selectIndex(2);
        compare(selected, "lyrics");
        verify(tabs.itemAt(2).text === "Lyrics");
    }

    Component { id: tabsComponent; DesktopTabs { width: 320 } }

    function test_a_button_that_is_on_has_a_mark_besides_its_fill() {
        const tabs = create(tabsComponent, { model: ["queue", "lyrics"], currentKey: "lyrics" });
        compare([0, 1].map(i => tabs.itemAt(i).openLine.visible), [false, true]);
        verify(contrast(tabs.itemAt(1).openLine.color, DesktopTheme.color.sidebar) >= 3);
        const toggle = create(buttonComponent, { twoState: true, checked: true });
        verify(toggle.onMark.visible);
        verify(contrast(toggle.onMark.color, DesktopTheme.color.selected) >= 3);
        toggle.checked = false;
        verify(!toggle.onMark.visible);
        // A row of the sidebar has a heavier word for that.
        const row = create(buttonComponent, { twoState: true, checked: true, alignment: Text.AlignLeft });
        verify(!row.onMark.visible);
    }

    function luminance(color) {
        const linear = part => part <= 0.04045 ? part / 12.92 : Math.pow((part + 0.055) / 1.055, 2.4);
        return 0.2126 * linear(color.r) + 0.7152 * linear(color.g) + 0.0722 * linear(color.b);
    }

    function contrast(first, second) {
        const lights = [luminance(Qt.color(first)), luminance(Qt.color(second))].sort((a, b) => b - a);
        return (lights[0] + 0.05) / (lights[1] + 0.05);
    }

    function test_a_list_shows_the_current_option_and_the_chosen_one() {
        const combo = create(comboComponent, { options: ["A to Z", "Newest", "Oldest"], value: "Newest" });
        combo.forceActiveFocus();
        combo.open();
        tryVerify(() => combo.popup.opened);
        const option = index => combo.popup.contentItem.children[0].itemAtIndex(index);
        tryVerify(() => option(1) !== null && option(1).activeFocus);
        pressKey(Qt.Key_Down);
        compare([0, 1, 2].map(i => findChild(option(i), "chosenMark").visible), [false, true, false]);
        compare([0, 1, 2].map(i => findChild(option(i), "focusRing").visible), [false, false, true]);
        verify(Qt.colorEqual(option(1).color, DesktopTheme.color.selected));
        verify(Qt.colorEqual(option(2).color, DesktopTheme.color.hover));
        combo.close();
    }

    function test_the_keys_put_a_ring_around_the_current_menu_entry() {
        const menu = create(menuComponent, { model: ["Play", "Queue"] });
        menu.showAt(10, 10);
        tryVerify(() => menu.opened);
        pressKey(Qt.Key_Down);
        const ring = index => findChild(menu.listView.itemAtIndex(index), "focusRing");
        tryVerify(() => ring(1) !== null && ring(1).visible);
        verify(!ring(0).visible);
        mousePress(menu.listView.itemAtIndex(1), 5, 5);
        verify(!ring(1).visible);
        mouseRelease(menu.listView.itemAtIndex(1), 5, 5);
    }

    Component { id: fieldComponent; DesktopTextField { width: 300 } }

    function test_a_text_field_has_the_menu_of_the_app() {
        const field = create(fieldComponent, { text: "Paper satellites" });
        const input = field.input;
        const menu = () => findChild(input, "textMenu").menu;
        const enabled = () => menu().model.filter(entry => entry.enabled).map(entry => entry.id);
        input.forceActiveFocus();
        input.select(0, 6);
        mouseClick(input, 60, 10, Qt.RightButton);
        tryVerify(() => menu() !== null && menu().opened);
        compare(input.selectedText, "Paper ");
        verify(["cut", "copy", "delete", "selectAll"].every(id => enabled().indexOf(id) >= 0));
        menu().triggerIndex(6);
        tryCompare(input, "text", "satellites");
        tryVerify(() => !menu().visible);
        verify(input.activeFocus);

        for (const key of [Qt.Key_Menu, Qt.Key_F10]) {
            keyClick(key, key === Qt.Key_F10 ? Qt.ShiftModifier : Qt.NoModifier);
            tryVerify(() => menu().opened);
            keyClick(Qt.Key_Escape);
            tryVerify(() => !menu().visible);
        }
        keyClick(Qt.Key_X);
        verify(input.text.indexOf("x") >= 0);

        // A password can be replaced, but not copied.
        input.echoMode = TextInput.Password;
        input.selectAll();
        mouseClick(input, 60, 10, Qt.RightButton);
        tryVerify(() => menu().opened);
        verify(enabled().indexOf("copy") < 0 && enabled().indexOf("cut") < 0);
        verify(enabled().indexOf("delete") >= 0);
        menu().close();
    }

    Component {
        id: windowComponent
        Window {
            property alias area: area
            width: 200
            height: 200
            visible: true
            palette: DesktopPalette {}
            DesktopScrollArea {
                id: area
                anchors.fill: parent
                Item { width: 1; height: 2000 }
            }
        }
    }

    /** Qt draws the bar at 75 % opacity. */
    function test_the_scroll_bar_stands_out_in_every_theme() {
        const window = createTemporaryObject(windowComponent, testCase);
        const bar = window.area.ScrollBar.vertical.contentItem;
        for (const mood of DesktopTheme.moodNames) {
            DesktopTheme.applyTheme(mood, "violet");
            for (const surface of ["background", "card", "popover", "sidebar"]) {
                const below = Qt.color(DesktopTheme.color[surface]);
                const shown = Qt.tint(below, Qt.alpha(bar.color, 0.75));
                verify(contrast(shown, below) >= 3, mood + " " + surface);
            }
        }
        DesktopTheme.applyTheme("dark", "violet");
    }

    function test_icons_use_lucide_paths_with_a_fallback() {
        const music = create(desktopIconComponent, { name: "music" });
        verify(music.known);
        verify(music.path.indexOf("M") === 0);
        verify(LucideIcons.has("movies"));
        verify(LucideIcons.pathFor("movies").indexOf("M") === 0);
        const unknown = create(desktopIconComponent, { name: "unknown-icon" });
        verify(!unknown.known);
        compare(unknown.path, LucideIcons.pathFor("disc"));
    }

    Component { id: desktopIconComponent; DesktopIcon {} }

    function test_menu_triggers_the_chosen_entry() {
        const menu = create(menuComponent, {
            model: [
                { id: "play", label: "Play now" },
                { separator: true },
                { id: "queue", label: "Add to queue", shortcut: "Ctrl+Q" }
            ]
        });
        let triggered = "";
        menu.triggered.connect(function(id) { triggered = id; });
        menu.showAt(10, 10);
        wait(0);
        compare(menu.opened, true);
        menu.triggerIndex(2);
        wait(0);
        compare(triggered, "queue");
        compare(menu.opened, false);
    }

    Component { id: menuComponent; DesktopMenu {} }

    function test_dialog_accepts_and_rejects() {
        const dialog = create(dialogComponent, { title: "Delete playlist?", message: "This cannot be undone.", confirmText: "Delete", danger: true });
        let accepted = 0;
        let rejected = 0;
        dialog.accepted.connect(function() { accepted += 1; });
        dialog.rejected.connect(function() { rejected += 1; });
        dialog.open();
        wait(0);
        compare(dialog.opened, true);
        dialog.confirmButton.activate();
        wait(0);
        compare(accepted, 1);
        compare(dialog.opened, false);
        dialog.open();
        wait(0);
        dialog.cancelButton.activate();
        wait(0);
        compare(rejected, 1);
        compare(accepted, 1);
    }

    Component { id: dialogComponent; DesktopDialog { width: 420 } }

    function test_a_dialog_fits_a_message_set_as_it_opens() {
        const dialog = create(dialogComponent, { title: "Unpair companion", confirmText: "Unpair" });
        const fits = () => dialog.height >= dialog.bodyColumn.implicitHeight + dialog.topPadding + dialog.bottomPadding;
        dialog.message = "A message that is long enough to take more than a single line at the width of this dialog.";
        dialog.open();
        tryCompare(dialog, "opened", true);
        tryVerify(fits);
        const height = dialog.height;
        dialog.message += " It grows further while the dialog is open, and the buttons stay in view below its last line.";
        tryVerify(() => dialog.height > height && fits());
    }

    Component { id: filledCard; DesktopCard { width: 240; readonly property Item filling: Rectangle { parent: contentItem; width: 100; height: 40 } } }
    Component { id: filledPanel; DesktopPanel { width: 240; readonly property Item filling: Rectangle { parent: body; width: 100; height: 40 } } }

    function test_a_card_has_the_same_space_below_its_content_as_beside_it_data() {
        const rows = [];
        for (const scale of [1, 1.3]) {
            for (const [name, component, words] of [["card", filledCard, {}], ["card with a title", filledCard, { title: "Queue" }], ["panel", filledPanel, {}],
                ["panel with a title", filledPanel, { title: "Queue" }], ["panel with a title and a subtitle", filledPanel, { title: "Queue", subtitle: "3 tracks" }]])
                rows.push({ tag: name + " at " + scale, component: component, words: words, scale: scale });
        }
        return rows;
    }

    function test_a_card_has_the_same_space_below_its_content_as_beside_it(row) {
        DesktopTheme.textScale = row.scale;
        const card = create(row.component, row.words);
        waitForRendering(card);
        const end = card.filling.mapToItem(card, 0, card.filling.height);
        compare(end.x, card.padding);
        fuzzyCompare(card.height - end.y, card.padding, 0.01);
        DesktopTheme.textScale = 1;
    }

    function test_card_panel_badge_tooltip_and_states() {
        const card = create(cardComponent, { title: "Card", width: 240, height: 100 });
        compare(card.title, "Card");
        const panel = create(panelComponent, { title: "Panel", subtitle: "Sub", width: 240, height: 120 });
        compare(panel.title, "Panel");
        const badge = create(badgeComponent, { text: "New", variant: "primary" });
        verify(badge.implicitWidth > 0);
        const tooltip = create(tooltipComponent, { text: "Help", shown: true });
        verify(tooltip.visible);
        const empty = create(emptyComponent, { title: "Queue is empty", actionText: "Browse", width: 400, height: 220 });
        let acted = 0;
        empty.actionActivated.connect(function() { acted += 1; });
        empty.focusInitial();
        wait(0);
        compare(empty.actionButton.activeFocus, true);
        pressKey(Qt.Key_Return);
        compare(acted, 1);
        const error = create(errorComponent, { title: "Unavailable", message: "Try later", width: 400, height: 220 });
        let retried = 0;
        error.retryRequested.connect(function() { retried += 1; });
        error.retryButton.activate();
        compare(retried, 1);
        const skeleton = create(skeletonComponent, { animated: false });
        verify(skeleton !== null);
        const spinner = create(spinnerComponent, { running: false });
        verify(spinner !== null);
    }

    function test_labels_elide_and_text_stays_inside_their_containers() {
        const button = create(buttonComponent, {
            text: "A very long button label that cannot fit",
            width: 80
        });
        wait(0);
        verify(button.label.clip);
        compare(button.label.lineHeightMode, Text.FixedHeight);
        compare(button.label.elide, Text.ElideRight);
        verify(button.label.width <= button.width - 2 * button.horizontalPadding + 0.01);
        verify(button.label.implicitHeight <= button.height + 0.01);

        const badge = create(badgeComponent, { text: "A very long badge label", width: 60 });
        wait(0);
        verify(badge.label.clip);
        verify(badge.label.width <= badge.width);
        verify(badge.label.implicitHeight <= badge.height + 0.01);

        const check = create(checkboxComponent, { text: "A very long checkbox label", width: 90 });
        wait(0);
        verify(check.label.clip);
        compare(check.label.elide, Text.ElideRight);
        verify(check.label.x + check.label.width <= check.width + 0.01);
        verify(check.label.implicitHeight <= check.height + 0.01);

        const toggle = create(switchComponent, { text: "A very long switch label", width: 96 });
        wait(0);
        verify(toggle.label.clip);
        compare(toggle.label.elide, Text.ElideRight);
        verify(toggle.label.x + toggle.label.width <= toggle.width + 0.01);
        verify(toggle.label.implicitHeight <= toggle.height + 0.01);

        const tooltip = create(tooltipComponent, {
            text: "A long tooltip explanation that wraps instead of extending past the window edge",
            shown: true
        });
        wait(0);
        verify(tooltip.bubble.width <= 320);
        verify(tooltip.label.width <= 304);
        verify(tooltip.label.implicitHeight + 4 <= tooltip.bubble.height + 0.01);
        tooltip.shown = false;
    }

    Component { id: plainTextComponent; DesktopText {} }

    function test_server_text_with_markup_shows_literally() {
        // An AutoText label reserves the size an <img> tag declares and then fetches its source.
        const name = "Bad <img src=\"http://127.0.0.1:1/x.png\" width=\"400\" height=\"400\"> <b>name</b>";
        const label = createTemporaryObject(plainTextComponent, testCase, { text: name });
        const reference = createTemporaryObject(plainTextComponent, testCase, { text: "Bad name" });
        compare(label.textFormat, Text.PlainText);
        compare(label.implicitHeight, reference.implicitHeight);
        verify(label.implicitWidth > reference.implicitWidth * 4);
    }

    function test_uuids_are_valid_and_differ() {
        const pattern = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
        const seen = {};
        for (let i = 0; i < 50; ++i) {
            const id = DesktopUuid.create();
            verify(pattern.test(id));
            seen[id] = true;
        }
        compare(Object.keys(seen).length, 50);
    }

    function test_tooltip_uses_the_shell_layer_and_positions_below_its_target() {
        const host = create(hostComponent, {});
        DesktopTooltipLayer.host = host;
        const target = createTemporaryObject(targetComponent, testCase.Window.window.contentItem, {});
        const tooltip = create(tooltipComponent, { target: target, text: "Help", shown: true });
        wait(0);
        compare(tooltip.bubble.parent, host);
        verify(tooltip.bubble.visible);
        compare(tooltip.bubble.x, Math.round(10 + (80 - tooltip.bubble.width) / 2));
        compare(tooltip.bubble.y, 20 + 30 + 6);
        tooltip.shown = false;
        wait(0);
        compare(tooltip.bubble, null);
        DesktopTooltipLayer.host = null;
    }

    Component { id: hostComponent; Item { width: 400; height: 300 } }
    Component { id: targetComponent; Rectangle { x: 10; y: 20; width: 80; height: 30 } }
    Component { id: cardComponent; DesktopCard {} }
    Component { id: panelComponent; DesktopPanel {} }
    Component { id: badgeComponent; DesktopBadge {} }
    Component { id: tooltipComponent; DesktopTooltip { target: parent } }
    Component { id: emptyComponent; DesktopEmptyState {} }
    Component { id: errorComponent; DesktopErrorState {} }
    Component { id: skeletonComponent; DesktopSkeleton {} }
    Component { id: spinnerComponent; DesktopSpinner {} }

    function test_list_row_list_view_table_and_scroll_area() {
        const row = create(listRowComponent, { title: "Row one", subtitle: "Subtitle", iconName: "check", trailingText: "1" });
        let clicked = 0;
        row.clicked.connect(function() { clicked += 1; });
        row.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Space);
        compare(clicked, 1);
        compare(row.titleText.text, "Row one");

        const list = create(listViewComponent, {
            width: 260, height: 200,
            model: [{ title: "One" }, { title: "Two" }],
            delegate: listDelegate
        });
        tryCompare(list.listView, "count", 2);
        const table = create(tableComponent, {
            width: 320, height: 200,
            columns: ["Title", "Artist"],
            rows: [["One", "ABBA"], ["Two", "Queen"]]
        });
        compare(table.columns.length, 2);
        tryCompare(table.rowsView, "count", 2);
        const scroll = create(scrollComponent, { width: 300, height: 150 });
        verify(scroll !== null);
        compare(scroll.contentWidth, scroll.availableWidth);
    }

    Component { id: listRowComponent; DesktopListRow { width: 240 } }
    Component { id: listViewComponent; DesktopListView {} }
    Component {
        id: listDelegate
        DesktopListRow {
            width: ListView.view ? ListView.view.width : 240
            height: 40
            title: modelData.title
        }
    }
    Component { id: tableComponent; DesktopTable {} }
    Component { id: scrollComponent; DesktopScrollArea {} }

    function test_table_columns_take_their_share_of_the_width() {
        const table = create(tableComponent, { width: 400, columns: ["#", "Title"], rows: [["1", "One"]] });
        compare(table.columnWidth(0), 200);
        table.shares = [1, 3];
        compare(table.columnWidth(0), 100);
        compare(table.columnWidth(1), 300);
    }

    function test_a_table_row_keeps_the_focus_while_its_values_change() {
        const rows = first => Array.from({ length: 30 }, (_, index) => [String(first + index), "Row " + index]);
        const table = create(tableComponent, { width: 400, height: 200, columns: ["Uptime", "Worker"], rows: rows(0) });
        let clicked = -1;
        table.rowClicked.connect(index => clicked = index);
        verify(table.rowsOpen === false);
        waitForRendering(table);
        table.rowsView.itemAtIndex(0).forceActiveFocus();
        for (let presses = 0; presses < 12; ++presses) keyClick(Qt.Key_Down);
        const row = table.rowsView.itemAtIndex(12);
        verify(row.activeFocus);
        const top = row.mapToItem(table.rowsView, 0, 0).y;
        verify(top >= 0 && top + row.height <= table.rowsView.height, "row 12 is out of sight");
        table.rows = rows(100);
        verify(row.activeFocus);
        compare(row.Accessible.name, "Uptime: 112, Worker: Row 12");
        keyClick(Qt.Key_Return);
        compare(clicked, -1);
        table.rowsOpen = true;
        keyClick(Qt.Key_Return);
        compare(clicked, 12);
    }

    function test_dates_are_short_and_an_unreadable_one_is_empty() {
        const day = new Date(2026, 11, 19, 12);
        compare(DesktopRelativeTime.date(day.toISOString()), day.toLocaleDateString(Qt.locale(), Locale.ShortFormat));
        compare(DesktopRelativeTime.date("soon"), "");
        compare(DesktopRelativeTime.date(null), "");
    }

    Component { id: artworkComponent; DesktopArtwork { width: 96; height: 64 } }

    function test_artwork_requests_display_size_and_caches_textures() {
        const artwork = create(artworkComponent, {});
        verify(artwork !== null);
        compare(artwork.imageItem.cache, true);
        compare(artwork.imageItem.sourceSize.width, artwork.decodedSize.width);
        compare(artwork.imageItem.sourceSize.height, artwork.decodedSize.height);
        compare(artwork.decodedSize.width, Math.round(96 * Screen.devicePixelRatio));
        compare(artwork.decodedSize.height, Math.round(64 * Screen.devicePixelRatio));
    }
}
