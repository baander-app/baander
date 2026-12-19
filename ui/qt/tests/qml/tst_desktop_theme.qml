import QtQuick
import QtTest
import Baander.DesktopTheme

TestCase {
    name: "DesktopTheme"

    Component {
        id: label
        Text {
            property QtObject typeRole: DesktopTheme.text.body
            text: "Bånder"
            color: DesktopTheme.color.foreground
            font.family: DesktopTheme.font.ui
            font.pixelSize: typeRole.size
            font.weight: typeRole.weight
            font.letterSpacing: typeRole.letterSpacing
            font.capitalization: typeRole.capitalization
            lineHeight: typeRole.lineHeight
            lineHeightMode: Text.ProportionalHeight
        }
    }

    function test_web_scale_typography_and_default_colors() {
        const item = createTemporaryObject(label, this);
        verify(item !== null);
        compare(item.font.pixelSize, 15);
        compare(item.font.weight, Font.Normal);
        verify(Qt.colorEqual(item.color, "#f0f0f2"));
        verify(Qt.colorEqual(DesktopTheme.color.primary, "#a78bfa"));
        verify(Qt.colorEqual(DesktopTheme.color.primaryForeground, "#000000"));
        compare(DesktopTheme.text.title.size, 24);
        compare(DesktopTheme.text.bodySm.size, 13);
        compare(DesktopTheme.text.minimumSize, 11);
        compare(DesktopTheme.text.label.capitalization, Font.AllUppercase);
        compare(DesktopTheme.text.label.letterSpacing, 1.44);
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
