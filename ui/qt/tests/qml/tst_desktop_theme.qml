import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components

TestCase {
    id: testCase
    name: "DesktopTheme"
    when: windowShown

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

    function cleanup() {
        DesktopTheme.textScale = 1;
        DesktopTheme.reducedMotion = false;
        DesktopTheme.highContrast = false;
        DesktopTheme.applyTheme("dark", "violet");
    }

    function test_the_text_scale_enlarges_every_role_and_the_controls() {
        const item = createTemporaryObject(label, this);
        const button = createTemporaryObject(buttonComponent, this);
        compare([button.implicitHeight, DesktopTheme.scaled(34)], [32, 34]);
        DesktopTheme.textScale = 1.3;
        compare(item.font.pixelSize, 20);
        compare(item.lineHeight, 30);
        compare([DesktopTheme.text.caption.size, DesktopTheme.text.title.size], [16, 31]);
        compare([button.implicitHeight, DesktopTheme.scaled(34)], [42, 44]);
    }

    Component { id: buttonComponent; DesktopButton { text: "Play" } }
    Component { id: spinnerComponent; DesktopSpinner { width: 20; height: 20 } }
    Component { id: skeletonComponent; DesktopSkeleton { width: 40; height: 20 } }

    function test_reduced_motion_ends_transitions_and_keeps_placeholders_still() {
        const turning = createTemporaryObject(spinnerComponent, testCase.Window.window.contentItem);
        verify(findChild(findChild(turning, "spinnerGlyph"), "spinnerTurn").running);
        DesktopTheme.reducedMotion = true;
        const durations = DesktopTheme.duration;
        compare([durations.hover, durations.fast, durations.normal, durations.slow], [0, 0, 0, 0]);
        const skeleton = createTemporaryObject(skeletonComponent, testCase.Window.window.contentItem);
        const spinner = createTemporaryObject(spinnerComponent, testCase.Window.window.contentItem);
        const glyph = findChild(spinner, "spinnerGlyph");
        const shade = skeleton.opacity;
        tryVerify(() => glyph.opacity < 0.9);
        verify(!findChild(glyph, "spinnerTurn").running);
        compare(skeleton.opacity, shade);
    }

    function luminance(color) {
        const linear = part => part <= 0.04045 ? part / 12.92 : Math.pow((part + 0.055) / 1.055, 2.4);
        return 0.2126 * linear(color.r) + 0.7152 * linear(color.g) + 0.0722 * linear(color.b);
    }

    function contrast(first, second) {
        const lights = [luminance(first), luminance(second)].sort((a, b) => b - a);
        return (lights[0] + 0.05) / (lights[1] + 0.05);
    }

    function test_high_contrast_strengthens_muted_text_and_borders_in_every_mood() {
        for (const mood of DesktopTheme.moodNames) {
            DesktopTheme.highContrast = false;
            DesktopTheme.applyMood(mood);
            const usual = Qt.color(DesktopTheme.color.mutedForeground);
            const fills = () => [contrast(DesktopTheme.color.accentText, DesktopTheme.color.input), contrast(DesktopTheme.color.primary, DesktopTheme.color.input)];
            const usualFills = fills();
            DesktopTheme.highContrast = true;
            const colors = DesktopTheme.color;
            verify(contrast(colors.mutedForeground, colors.background) > contrast(usual, colors.background), mood);
            verify(contrast(colors.mutedForeground, colors.card) >= 7, mood);
            verify(contrast(colors.border, colors.card) >= 3, mood);
            verify(contrast(colors.inputBoundary, colors.card) >= 4.5, mood);
            // What a slider or a switch has filled stays as easy to see.
            fills().forEach((fill, index) => verify(fill >= usualFills[index], mood));
        }
        DesktopTheme.highContrast = false;
        verify(Qt.colorEqual(DesktopTheme.color.mutedForeground, DesktopTheme.moodPalettes[DesktopTheme.mood].mutedForeground));
    }
}
