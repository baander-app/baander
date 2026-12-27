pragma Singleton
import QtQuick

/**
 * Typography engine shared by the TV and desktop text primitives. It combines
 * a generated text role with the script rules from the design language and
 * returns the values a QML Text needs: resolved size, weight, family, tracking
 * and a pixel line box. The web app reads the same role and script rules from
 * its token CSS; keeping the conversion here means both clients lay out text
 * to the same CSS line-height (a multiple of the font size) rather than Qt's
 * ProportionalHeight, which multiplies the font's larger natural line box.
 *
 * Scripts are detected from code points because QML has no Unicode property
 * escapes. Latin, Latin Extended, Vietnamese and Cyrillic stay in the UI
 * family; kana and Hangul select their bundled CJK face so Japanese and Korean
 * glyphs do not fall through to the default Simplified Chinese order.
 */
QtObject {
    id: root

    /** A text has characters that only the East Asian fonts have, which are not there from the start. */
    signal eastAsianShown()

    /**
     * Those among them that are no letters, such as stars, notes, circled numbers and full-width signs. The other fonts
     * have none of them.
     */
    readonly property var eastAsianSigns: /[\u20DD-\u20DE\u2160-\u217B\u21B8-\u21CC\u21E9-\u21F5\u2213-\u2215\u221D\u221F\u2225-\u2226\u222C-\u222E\u2266-\u226B\u2276-\u2277\u228A-\u228B\u22A0\u22BF\u22DA-\u22DB\u22EF-\u2307\u2312-\u2318\u2329-\u232A\u23BE-\u23CC\u23DA-\u23DB\u2469-\u2473\u2476-\u24E9\u24EB-\u24FE\u2600-\u262F\u2640-\u266C\u2672-\u271A\u273D-\u2756\u277F-\u27A1\u2934-\u2935\u29BF-\u29FB\u2B05-\u2B95\u2F00-\u3002\u3004-\u301B\u301D-\u33FF\uFE10-\uFE19\uFE30-\uFE6B\uFF01-\uFF5A\uFF5C\uFF5E-\uFFEE\u{1F100}-\u{1F251}]/u

    readonly property real cjkLineHeight: 1.6
    readonly property real thaiLineHeight: 1.8
    readonly property real burmeseLineHeight: 2
    readonly property real burmeseSizeBoost: 2
    readonly property real inputLineHeight: 2
    readonly property real inputLetterSpacing: 0
    readonly property string japaneseFamily: "Noto Sans JP"
    readonly property string koreanFamily: "Noto Sans KR"

    function isThai(cp) {
        return cp >= 0x0E00 && cp <= 0x0E7F;
    }

    function isMyanmar(cp) {
        return (cp >= 0x1000 && cp <= 0x109F)
            || (cp >= 0xA9E0 && cp <= 0xA9FF)
            || (cp >= 0xAA60 && cp <= 0xAA7F)
            || (cp >= 0x116D0 && cp <= 0x116FF);
    }

    function isHangul(cp) {
        return (cp >= 0x1100 && cp <= 0x11FF)
            || (cp >= 0x3130 && cp <= 0x318F)
            || (cp >= 0xA960 && cp <= 0xA97F)
            || (cp >= 0xAC00 && cp <= 0xD7FF);
    }

    function isKana(cp) {
        return (cp >= 0x3040 && cp <= 0x30FF)
            || (cp >= 0x31F0 && cp <= 0x31FF)
            || (cp >= 0x1B000 && cp <= 0x1B16F);
    }

    function isHan(cp) {
        return (cp >= 0x2E80 && cp <= 0x2EFF)
            || (cp >= 0x3005 && cp <= 0x3007)
            || (cp >= 0x3021 && cp <= 0x3029)
            || (cp >= 0x3038 && cp <= 0x303B)
            || (cp >= 0x3400 && cp <= 0x4DBF)
            || (cp >= 0x4E00 && cp <= 0x9FFF)
            || (cp >= 0xF900 && cp <= 0xFAFF)
            || (cp >= 0x20000 && cp <= 0x2EBEF)
            || (cp >= 0x2F800 && cp <= 0x2FA1F)
            || (cp >= 0x30000 && cp <= 0x323AF);
    }

    function isCyrillic(cp) {
        return (cp >= 0x0400 && cp <= 0x052F)
            || (cp >= 0x1C80 && cp <= 0x1C8F)
            || (cp >= 0x2DE0 && cp <= 0x2DFF)
            || (cp >= 0xA640 && cp <= 0xA69F);
    }

    function isDigit(cp) {
        return (cp >= 0x0030 && cp <= 0x0039)
            || (cp >= 0x0660 && cp <= 0x0669)
            || (cp >= 0x06F0 && cp <= 0x06F9)
            || (cp >= 0x0966 && cp <= 0x096F)
            || (cp >= 0x09E6 && cp <= 0x09EF)
            || (cp >= 0x0A66 && cp <= 0x0A6F)
            || (cp >= 0x0AE6 && cp <= 0x0AEF)
            || (cp >= 0x0B66 && cp <= 0x0B6F)
            || (cp >= 0x0BE6 && cp <= 0x0BEF)
            || (cp >= 0x0C66 && cp <= 0x0C6F)
            || (cp >= 0x0CE6 && cp <= 0x0CEF)
            || (cp >= 0x0D66 && cp <= 0x0D6F)
            || (cp >= 0x0E50 && cp <= 0x0E59)
            || (cp >= 0x0ED0 && cp <= 0x0ED9)
            || (cp >= 0x0F20 && cp <= 0x0F29)
            || (cp >= 0x1040 && cp <= 0x1049)
            || (cp >= 0x1090 && cp <= 0x1099)
            || (cp >= 0x17E0 && cp <= 0x17E9)
            || (cp >= 0x1810 && cp <= 0x1819)
            || (cp >= 0xFF10 && cp <= 0xFF19);
    }

    function isSpace(cp) {
        return cp === 0x0009 || cp === 0x000A || cp === 0x000B || cp === 0x000C || cp === 0x000D
            || cp === 0x0020 || cp === 0x00A0 || cp === 0x1680
            || (cp >= 0x2000 && cp <= 0x200D)
            || cp === 0x2028 || cp === 0x2029 || cp === 0x202F || cp === 0x205F
            || cp === 0x3000 || cp === 0xFEFF;
    }

    function isPunctuation(cp) {
        return (cp >= 0x0021 && cp <= 0x002F)
            || (cp >= 0x003A && cp <= 0x0040)
            || (cp >= 0x005B && cp <= 0x0060)
            || (cp >= 0x007B && cp <= 0x007E)
            || (cp >= 0x00A1 && cp <= 0x00BF)
            || (cp >= 0x2000 && cp <= 0x206F)
            || (cp >= 0x2E00 && cp <= 0x2E7F)
            || (cp >= 0x3001 && cp <= 0x3003)
            || (cp >= 0x3008 && cp <= 0x301F)
            || cp === 0x30FB
            || (cp >= 0xFF01 && cp <= 0xFF0F)
            || (cp >= 0xFF1A && cp <= 0xFF20)
            || (cp >= 0xFF3B && cp <= 0xFF40)
            || (cp >= 0xFF5B && cp <= 0xFF65);
    }

    function isBurmeseNeutral(cp) {
        return isSpace(cp) || isDigit(cp) || isPunctuation(cp);
    }

    /** Which scripts a string contains, as far as the typography rules care. */
    function scriptProfile(text) {
        const value = text === null || text === undefined ? "" : String(text);
        let thai = false;
        let hangul = false;
        let kana = false;
        let han = false;
        let cyrillic = false;
        let burmese = false;
        let hasOther = false;
        for (let i = 0; i < value.length; ++i) {
            const cp = value.codePointAt(i);
            if (cp > 0xFFFF) ++i;
            if (isThai(cp)) thai = true;
            if (isMyanmar(cp)) burmese = true;
            else if (!isBurmeseNeutral(cp)) hasOther = true;
            if (isHangul(cp)) hangul = true;
            if (isKana(cp)) kana = true;
            if (isHan(cp)) han = true;
            if (isCyrillic(cp)) cyrillic = true;
        }
        return { thai, burmese, burmeseOnly: burmese && !hasOther, hangul, kana, han, cyrillic };
    }

    /** Script adjustments encoded as tokens, one decision for the whole element. */
    function scriptTokens(profile) {
        const cjk = profile.han || profile.kana || profile.hangul;
        const tokens = [];
        if (cjk || profile.thai || profile.burmese) tokens.push("no-tracking");
        if (cjk) tokens.push("cjk");
        if (profile.thai) tokens.push("thai");
        if (profile.burmese) tokens.push("burmese");
        if (profile.burmeseOnly) tokens.push("burmese-only");
        return tokens;
    }

    function familyFor(profile, mono, fonts) {
        const uiFamily = fonts && fonts.ui ? String(fonts.ui) : "Geist";
        const monoFamily = fonts && fonts.mono ? String(fonts.mono) : "Geist Mono";
        if (mono) return monoFamily;
        if (profile.kana) return root.japaneseFamily;
        if (profile.hangul) return root.koreanFamily;
        return uiFamily;
    }

    /**
     * Resolves a role's text rules for the scripts present in the text. The most
     * demanding script sets the line-height minimum, any Thai, Burmese, Hangul or
     * CJK character removes tracking for the whole element, and wholly Burmese
     * text adds the two-pixel size step. lineHeight stays the CSS multiplier;
     * lineHeightPx is the resolved line box for Qt's FixedHeight mode.
     */
    function textRules(text, role, fonts, monoOverride) {
        const profile = scriptProfile(text);
        const cjk = profile.han || profile.kana || profile.hangul;
        root.noteFonts(text, profile);
        const noTracking = cjk || profile.thai || profile.burmese;
        let minimumLineHeight = 0;
        if (cjk) minimumLineHeight = root.cjkLineHeight;
        if (profile.thai) minimumLineHeight = Math.max(minimumLineHeight, root.thaiLineHeight);
        if (profile.burmese) minimumLineHeight = Math.max(minimumLineHeight, root.burmeseLineHeight);
        const size = role.size + (profile.burmeseOnly ? root.burmeseSizeBoost : 0);
        const lineHeight = Math.max(role.lineHeight, minimumLineHeight);
        const mono = role.mono === true || monoOverride === true;
        return {
            profile: profile,
            tokens: scriptTokens(profile),
            size: size,
            weight: role.weight,
            letterSpacing: noTracking ? 0 : role.letterSpacing,
            lineHeight: lineHeight,
            lineHeightPx: size * lineHeight,
            lineHeightMode: Text.FixedHeight,
            capitalization: role.capitalization,
            mono: mono,
            family: familyFor(profile, mono, fonts),
        };
    }

    /**
     * A name for the middle of a text. One in a script that runs from right to left would otherwise take the numbers and
     * signs around it along to its other side.
     */
    function isolated(name) {
        return /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFC]/.test(name) ? "\u2068" + name + "\u2069" : name;
    }

    function noteFonts(text, profile) {
        if (profile.han || profile.kana || profile.hangul || root.eastAsianSigns.test(text)) root.eastAsianShown();
    }

    /** Somebody types `text`, which no rules of this file see otherwise. */
    function noteInput(text) { root.noteFonts(text, scriptProfile(text)); }

    /** Typed values carry no language, so inputs take zero tracking and line-height 2. */
    function inputRules(role) {
        return {
            size: role.size,
            weight: role.weight,
            letterSpacing: root.inputLetterSpacing,
            lineHeight: root.inputLineHeight,
            capitalization: Font.MixedCase,
            mono: role.mono === true,
        };
    }

    /** Builds the font value for a text input or text area from the body role. */
    function inputFont(role, fonts) {
        const rules = inputRules(role);
        return Qt.font({
            family: rules.mono ? fonts.mono : fonts.ui,
            pixelSize: rules.size,
            weight: rules.weight,
            letterSpacing: rules.letterSpacing,
        });
    }
}
