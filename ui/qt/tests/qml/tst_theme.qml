import QtQuick
import QtTest
import Baander.Theme

TestCase {
    name: "Theme"

    Component {
        id: label

        Text {
            text: "Bånder"
            color: Theme.color.foreground
            font.family: Theme.font.ui
            font.pixelSize: Theme.text.label.size
            font.weight: Theme.text.label.weight
            font.letterSpacing: Theme.text.label.letterSpacing
            font.capitalization: Theme.text.label.capitalization
            lineHeight: Theme.text.label.lineHeight
            lineHeightMode: Text.ProportionalHeight
        }
    }

    function test_a_text_role_styles_an_item() {
        const item = createTemporaryObject(label, this);
        compare(item.font.pixelSize, 24);
        compare(item.font.weight, Font.DemiBold);
        compare(item.font.capitalization, Font.AllUppercase);
        verify(Qt.colorEqual(item.color, "#f0f0f2"));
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

    function test_the_safe_area_insets_the_canvas() {
        compare(Theme.safeArea.horizontal, Theme.canvas.width * 0.05);
        compare(Theme.safeArea.vertical, Theme.canvas.height * 0.05);
    }
}
