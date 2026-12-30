import QtQuick
import QtTest
import Baander.Theme
import Baander.Components

TestCase {
    name: "Theme"

    Component {
        id: label

        TypeText {
            text: "Bånder"
            typeRole: Theme.text.label
        }
    }

    function test_a_text_role_styles_an_item() {
        const item = createTemporaryObject(label, this);
        compare(item.font.pixelSize, 24);
        compare(item.font.weight, Font.DemiBold);
        compare(item.font.capitalization, Font.AllUppercase);
        compare(item.font.family, Theme.font.ui);
        verify(Math.abs(item.font.letterSpacing - Theme.text.label.letterSpacing) < 0.01);
        compare(item.lineHeight, Theme.text.label.size * Theme.text.label.lineHeight);
        compare(item.lineHeightMode, Text.FixedHeight);
        compare(item.clip, true);
        verify(Qt.colorEqual(item.color, "#f0f0f2"));
    }

    function test_all_ten_roles_are_present_and_use_only_weights_400_to_700() {
        const roles = ["hero", "titleLg", "title", "subtitle", "body", "bodySm", "caption", "label", "timecode", "monoSm"];
        for (const name of roles) {
            const role = Theme.text[name];
            verify(role !== undefined, name);
            verify(role.weight >= 400 && role.weight <= 700, name + ": " + role.weight);
            compare(role.mono, name === "timecode" || name === "monoSm", name);
        }
        compare(Theme.font.weightRegular, 400);
        compare(Theme.font.weightMedium, 500);
        compare(Theme.font.weightSemiBold, 600);
        compare(Theme.font.weightBold, 700);
        compare(Theme.text.label.capitalization, Font.AllUppercase);
        compare(Theme.text.body.capitalization, Font.MixedCase);
    }

    function test_body_text_is_at_least_the_couch_distance_minimum() {
        verify(Theme.text.body.size >= Theme.text.minimumSize);
        compare(Theme.text.minimumSize, 24);
    }

    function test_focus_pairs_the_ring_colour_with_a_scale_step() {
        verify(Qt.colorEqual(Theme.focus.ringColor, Theme.color.ring));
        verify(Theme.focus.ringWidth > 0);
        verify(Theme.focus.scale > 1);
    }

    function test_the_margins_and_the_sizes_of_the_canvas() {
        verify(Theme.safeArea.vertical >= 48, "the way back for a mouse stands in it");
        verify(Theme.safeArea.horizontal > 0 && Theme.safeArea.horizontal <= Theme.canvas.width * 0.05);
        verify(Theme.canvas.small > Theme.canvas.normal && Theme.canvas.normal > Theme.canvas.large);
        compare(Theme.canvas.large, 1);
    }
}
