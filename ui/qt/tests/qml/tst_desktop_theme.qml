import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components

TestCase {
    name: "DesktopTheme"

    Component {
        id: label
        DesktopText {
            text: "Bånder"
            typeRole: DesktopTheme.text.body
        }
    }

    Component {
        id: timecode
        DesktopText {
            text: "1:23:45"
            typeRole: DesktopTheme.text.timecode
        }
    }

    function test_web_scale_typography_and_default_colors() {
        const item = createTemporaryObject(label, this);
        verify(item !== null);
        compare(item.font.pixelSize, 15);
        compare(item.font.weight, Font.Normal);
        compare(item.font.family, DesktopTheme.font.ui);
        compare(item.lineHeight, DesktopTheme.text.body.size * DesktopTheme.text.body.lineHeight);
        compare(item.lineHeightMode, Text.FixedHeight);
        compare(item.clip, true);
        verify(Qt.colorEqual(item.color, "#f0f0f2"));
        verify(Qt.colorEqual(DesktopTheme.color.primary, "#a78bfa"));
        verify(Qt.colorEqual(DesktopTheme.color.primaryForeground, "#000000"));
        compare(DesktopTheme.text.title.size, 24);
        compare(DesktopTheme.text.bodySm.size, 13);
        compare(DesktopTheme.text.minimumSize, 11);
        compare(DesktopTheme.text.label.capitalization, Font.AllUppercase);
        compare(DesktopTheme.text.label.letterSpacing, 1.44);

        const mono = createTemporaryObject(timecode, this);
        compare(mono.font.family, DesktopTheme.font.mono);
        compare(mono.font.pixelSize, DesktopTheme.text.timecode.size);
        compare(mono.font.weight, DesktopTheme.text.timecode.weight);
        compare(mono.font.features.tnum, 1);
        compare(mono.lineHeight, DesktopTheme.text.timecode.size * DesktopTheme.text.timecode.lineHeight);
    }

    function test_all_ten_roles_are_present_and_carry_the_family_selection() {
        const roles = ["hero", "titleLg", "title", "subtitle", "body", "bodySm", "caption", "label", "timecode", "monoSm"];
        for (const name of roles) {
            const role = DesktopTheme.text[name];
            verify(role !== undefined, name);
            verify(role.weight >= 400 && role.weight <= 700, name + ": " + role.weight);
            compare(role.mono, name === "timecode" || name === "monoSm", name);
        }
        compare(DesktopTheme.font.weightRegular, 400);
        compare(DesktopTheme.font.weightMedium, 500);
        compare(DesktopTheme.font.weightSemiBold, 600);
        compare(DesktopTheme.font.weightBold, 700);
        compare(DesktopTheme.text.label.capitalization, Font.AllUppercase);
        compare(DesktopTheme.text.body.capitalization, Font.MixedCase);
    }

    function test_spacing_radii_durations_match_the_web_scale() {
        compare(DesktopTheme.space.xs, 4);
        compare(DesktopTheme.space.sm, 8);
        compare(DesktopTheme.space.md, 16);
        compare(DesktopTheme.space.lg, 24);
        compare(DesktopTheme.space.xl, 32);
        compare(DesktopTheme.radius.sm, 6);
        compare(DesktopTheme.radius.md, 8);
        compare(DesktopTheme.radius.lg, 12);
        compare(DesktopTheme.radius.xl, 16);
        compare(DesktopTheme.duration.hover, 60);
        compare(DesktopTheme.duration.fast, 150);
    }

    function test_mood_palettes_and_layout_metrics() {
        verify(Qt.colorEqual(DesktopTheme.moodPalettes.dark.background, "#000000"));
        verify(Qt.colorEqual(DesktopTheme.moodPalettes.warm.background, "#faf5ee"));
        verify(Qt.colorEqual(DesktopTheme.moodPalettes.cool.background, "#f0f4f8"));
        verify(Qt.colorEqual(DesktopTheme.moodPalettes.balanced.background, "#f5f5f5"));
        verify(!Qt.colorEqual(DesktopTheme.moodPalettes.warm.foreground, DesktopTheme.moodPalettes.dark.foreground));
        compare(DesktopTheme.focus.ringWidth, 2);
        compare(DesktopTheme.focus.ringOffset, 2);
        verify(Qt.colorEqual(DesktopTheme.focus.ringColor, DesktopTheme.color.ring));
        compare(DesktopTheme.layout.windowDefaultWidth, 1440);
        compare(DesktopTheme.layout.windowDefaultHeight, 900);
        compare(DesktopTheme.layout.sidebarWidth, 224);
        compare(DesktopTheme.layout.sidebarCollapsedWidth, 56);
        verify(DesktopTheme.layout.contextPanelWidth >= DesktopTheme.layout.contextPanelMinWidth);
        verify(DesktopTheme.layout.windowMinWidth < DesktopTheme.layout.windowDefaultWidth);
    }
}
