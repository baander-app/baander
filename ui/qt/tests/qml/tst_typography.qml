import QtQuick
import QtTest
import Baander.Theme
import Baander.Components
import Baander.Typography
import Baander.DesktopTheme
import Baander.Desktop.Components

TestCase {
    name: "Typography"

    Component { id: tvText; TypeText {} }
    Component { id: desktopText; DesktopText {} }
    Component { id: desktopField; DesktopTextField { width: 240 } }
    Component { id: desktopArea; DesktopTextArea { width: 240; height: 120 } }

    function test_tv_text_shows_markup_literally() {
        const name = "Bad <img src=\"http://127.0.0.1:1/x.png\" width=\"400\" height=\"400\"> <b>name</b>";
        const label = createTemporaryObject(tvText, this, { text: name });
        const reference = createTemporaryObject(tvText, this, { text: "Bad name" });
        compare(label.implicitHeight, reference.implicitHeight);
        verify(label.implicitWidth > reference.implicitWidth * 4);
    }

    function test_script_profile_and_tokens_match_the_design_rules() {
        const thai = Typography.scriptProfile("ไทย");
        compare(thai.thai, true);
        compare(thai.burmese, false);
        compare(thai.hangul, false);
        compare(thai.han, false);
        compare(Typography.scriptTokens(thai).join(" "), "no-tracking thai");

        const burmese = Typography.scriptProfile("မြန်မာ");
        compare(burmese.burmese, true);
        compare(burmese.burmeseOnly, true);
        compare(Typography.scriptTokens(burmese).join(" "), "no-tracking burmese burmese-only");

        const mixedBurmese = Typography.scriptProfile("Bånder မြန်မာ");
        compare(mixedBurmese.burmese, true);
        compare(mixedBurmese.burmeseOnly, false);
        compare(Typography.scriptTokens(mixedBurmese).join(" "), "no-tracking burmese");

        const japanese = Typography.scriptProfile("日本語");
        compare(japanese.han, true);
        compare(japanese.kana, false);
        compare(Typography.scriptTokens(japanese).join(" "), "no-tracking cjk");

        const korean = Typography.scriptProfile("한국어");
        compare(korean.hangul, true);
        compare(Typography.scriptTokens(korean).join(" "), "no-tracking cjk");

        const latin = Typography.scriptProfile("Bånder");
        compare(latin.thai || latin.burmese || latin.hangul || latin.kana || latin.han || latin.cyrillic, false);
        compare(Typography.scriptTokens(latin).length, 0);
    }

    function test_script_rules_override_role_tracking_line_height_and_burmese_size() {
        const label = DesktopTheme.text.label;
        const thai = Typography.textRules("ไทย", label);
        compare(thai.letterSpacing, 0);
        compare(thai.lineHeight, 1.8);
        compare(thai.lineHeightPx, label.size * 1.8);
        compare(thai.lineHeightMode, Text.FixedHeight);
        compare(thai.size, label.size);

        const burmese = Typography.textRules("မြန်မာ", label);
        compare(burmese.letterSpacing, 0);
        compare(burmese.lineHeight, 2.0);
        compare(burmese.lineHeightPx, (label.size + 2) * 2.0);
        compare(burmese.size, label.size + 2);

        const mixedBurmese = Typography.textRules("Bånder မြန်မာ", label);
        compare(mixedBurmese.lineHeight, 2.0);
        compare(mixedBurmese.lineHeightPx, label.size * 2.0);
        compare(mixedBurmese.size, label.size);

        const cjk = Typography.textRules("日本語", label);
        compare(cjk.letterSpacing, 0);
        compare(cjk.lineHeight, 1.6);
        compare(cjk.lineHeightPx, label.size * 1.6);
        compare(cjk.size, label.size);

        const thaiAndBurmese = Typography.textRules("ไทย မြန်မာ", label);
        compare(thaiAndBurmese.lineHeight, 2.0);
        compare(thaiAndBurmese.size, label.size);

        const latin = Typography.textRules("Bånder", label);
        compare(latin.letterSpacing, label.letterSpacing);
        compare(latin.lineHeight, label.lineHeight);
        compare(latin.lineHeightPx, label.size * label.lineHeight);
        compare(latin.size, label.size);

        const longRole = Typography.textRules("日本語", DesktopTheme.text.hero);
        compare(longRole.letterSpacing, 0);
        compare(longRole.lineHeight, 1.6);
        compare(Typography.textRules("日本語", DesktopTheme.text.bodySm).lineHeight, 1.6);

        const japanese = Typography.textRules("日本語です", DesktopTheme.text.body, DesktopTheme.font);
        compare(japanese.family, "Noto Sans JP");
        const korean = Typography.textRules("한국어", DesktopTheme.text.body, DesktopTheme.font);
        compare(korean.family, "Noto Sans KR");
        const chinese = Typography.textRules("中文", DesktopTheme.text.body, DesktopTheme.font);
        compare(chinese.family, DesktopTheme.font.ui);
        const japaneseMono = Typography.textRules("日本語です", DesktopTheme.text.body, DesktopTheme.font, true);
        compare(japaneseMono.family, DesktopTheme.font.mono);
    }

    function test_text_primitives_apply_roles_scripts_and_tabular_mono() {
        const thai = createTemporaryObject(desktopText, this, { text: "ไทย", typeRole: DesktopTheme.text.label });
        compare(thai.font.letterSpacing, 0);
        compare(thai.lineHeight, DesktopTheme.text.label.size * 1.8);
        compare(thai.lineHeightMode, Text.FixedHeight);
        compare(thai.clip, true);
        compare(thai.font.capitalization, Font.AllUppercase);

        const burmese = createTemporaryObject(desktopText, this, { text: "မြန်မာ", typeRole: DesktopTheme.text.label });
        compare(burmese.font.pixelSize, DesktopTheme.text.label.size + 2);
        compare(burmese.lineHeight, (DesktopTheme.text.label.size + 2) * 2.0);

        const japanese = createTemporaryObject(desktopText, this, { text: "日本語です", typeRole: DesktopTheme.text.title });
        compare(japanese.font.letterSpacing, 0);
        compare(japanese.lineHeight, DesktopTheme.text.title.size * 1.6);
        compare(japanese.font.family, "Noto Sans JP");
        compare(japanese.lineHeightMode, Text.FixedHeight);

        const latin = createTemporaryObject(desktopText, this, { text: "Bånder", typeRole: DesktopTheme.text.label });
        verify(Math.abs(latin.font.letterSpacing - DesktopTheme.text.label.letterSpacing) < 0.01);
        compare(latin.lineHeight, DesktopTheme.text.label.size * DesktopTheme.text.label.lineHeight);

        const mono = createTemporaryObject(desktopText, this, { text: "1:23:45", typeRole: DesktopTheme.text.timecode });
        compare(mono.font.family, DesktopTheme.font.mono);
        compare(mono.font.weight, DesktopTheme.text.timecode.weight);
        compare(mono.font.features.tnum, 1);
        compare(mono.lineHeight, DesktopTheme.text.timecode.size * DesktopTheme.text.timecode.lineHeight);

        const tvMono = createTemporaryObject(tvText, this, { text: "1:23:45", typeRole: Theme.text.timecode });
        compare(tvMono.font.family, Theme.font.mono);
        compare(tvMono.font.features.tnum, 1);

        const tvLatin = createTemporaryObject(tvText, this, { text: "Bånder", typeRole: Theme.text.body });
        compare(tvLatin.font.family, Theme.font.ui);
        compare(tvLatin.font.features.tnum, undefined);

        const tvKorean = createTemporaryObject(tvText, this, { text: "한국어", typeRole: Theme.text.body });
        compare(tvKorean.font.family, "Noto Sans KR");
        compare(tvKorean.lineHeight, Theme.text.body.size * 1.6);
        compare(tvKorean.clip, true);

        const forcedMono = createTemporaryObject(desktopText, this, {
            text: "user-public-id-123456", typeRole: DesktopTheme.text.bodySm, mono: true
        });
        compare(forcedMono.font.family, DesktopTheme.font.mono);
        compare(forcedMono.font.pixelSize, DesktopTheme.text.bodySm.size);
        compare(forcedMono.font.weight, DesktopTheme.text.bodySm.weight);
        compare(forcedMono.font.features.tnum, 1);

        const forcedMonoTv = createTemporaryObject(tvText, this, { text: "12:34", typeRole: Theme.text.body, mono: true });
        compare(forcedMonoTv.font.family, Theme.font.mono);
        compare(forcedMonoTv.font.pixelSize, Theme.text.body.size);
    }

    function test_input_rules_apply_zero_tracking_line_height_two_and_body_role() {
        const rules = Typography.inputRules(DesktopTheme.text.body);
        compare(rules.size, DesktopTheme.text.body.size);
        compare(rules.weight, DesktopTheme.text.body.weight);
        compare(rules.letterSpacing, 0);
        compare(rules.lineHeight, 2);
        compare(Typography.inputLineHeight, 2);

        const field = createTemporaryObject(desktopField, this);
        verify(field !== null);
        compare(field.inputLineHeight, 2);
        compare(field.inputRules.lineHeight, 2);
        compare(field.inputRules.letterSpacing, 0);
        compare(field.input.font.family, DesktopTheme.font.ui);
        compare(field.input.font.pixelSize, DesktopTheme.text.body.size);
        compare(field.input.font.weight, DesktopTheme.text.body.weight);
        compare(field.input.font.letterSpacing, 0);
        verify(field.input.height >= DesktopTheme.text.body.size * 2);

        const area = createTemporaryObject(desktopArea, this);
        verify(area !== null);
        compare(area.inputLineHeight, 2);
        compare(area.inputRules.lineHeight, 2);
        compare(area.inputRules.letterSpacing, 0);
        compare(area.area.font.family, DesktopTheme.font.ui);
        compare(area.area.font.pixelSize, DesktopTheme.text.body.size);
        compare(area.area.font.weight, DesktopTheme.text.body.weight);
        compare(area.area.font.letterSpacing, 0);

        const monoRules = Typography.inputRules(DesktopTheme.text.monoSm);
        compare(monoRules.mono, true);
        const monoFont = Typography.inputFont(DesktopTheme.text.monoSm, DesktopTheme.font);
        compare(monoFont.family, DesktopTheme.font.mono);
        compare(monoFont.pixelSize, DesktopTheme.text.monoSm.size);
        compare(monoFont.letterSpacing, 0);
    }

    SignalSpy {
        id: eastAsian
        target: Typography
        signalName: "eastAsianShown"
    }

    function test_a_text_asks_for_the_east_asian_fonts_data() {
        return [
            { tag: "Latin", text: "Café – Ñandú", asks: false },
            { tag: "Cyrillic", text: "Кириллица", asks: false },
            { tag: "Thai", text: "ไทย", asks: false },
            { tag: "Chinese", text: "Live in 北京", asks: true },
            { tag: "Japanese", text: "こんにちは", asks: true },
            { tag: "Korean", text: "한국어", asks: true },
            { tag: "star", text: "★", asks: true },
            { tag: "note", text: "La la ♪", asks: true },
            { tag: "brackets", text: "「Live」", asks: true },
            { tag: "full width", text: "ＡＢＣ", asks: true },
            { tag: "half-width katakana", text: "ﾊ", asks: true },
            { tag: "bopomofo", text: "ㄅㄆ", asks: true },
            { tag: "circled number", text: "⑳", asks: true },
            { tag: "beyond the first plane", text: "🈂", asks: true },
            { tag: "signs of the client", text: "→ − · … – — ™ • × ′", asks: false }
        ];
    }

    function test_a_text_asks_for_the_east_asian_fonts(data) {
        eastAsian.clear();
        const shown = createTemporaryObject(desktopText, this, { text: data.text });
        compare(eastAsian.count > 0, data.asks);
        eastAsian.clear();
        Typography.noteInput(data.text);
        compare(eastAsian.count > 0, data.asks);
    }

    function test_bundled_font_families_load_and_resolve_weights() {
        const families = Qt.fontFamilies();
        const expected = [
            "Geist", "Geist Mono", "Noto Sans", "Noto Sans Mono", "Noto Sans Thai",
            "Noto Sans Myanmar", "Noto Sans SC", "Noto Sans TC", "Noto Sans JP", "Noto Sans KR"
        ];
        for (const family of expected) {
            verify(families.indexOf(family) >= 0, family);
        }
        const head = createTemporaryObject(desktopText, this, { text: "Title", typeRole: DesktopTheme.text.title });
        compare(head.font.family, "Geist");
        compare(head.font.weight, 600);
        const mono = createTemporaryObject(desktopText, this, { text: "123", typeRole: DesktopTheme.text.monoSm });
        compare(mono.font.family, "Geist Mono");
        compare(mono.font.weight, 400);
        compare(mono.font.features.tnum, 1);
    }
}
