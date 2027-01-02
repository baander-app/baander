package app.baander.design

import androidx.compose.foundation.text.BasicText
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.ReadOnlyComposable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.LinkAnnotation
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.TextLinkStyles
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.Font
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontStyle
import androidx.compose.ui.text.font.FontVariation
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.intl.LocaleList
import androidx.compose.ui.text.style.BaselineShift
import androidx.compose.ui.text.style.LineBreak
import androidx.compose.ui.text.style.LineHeightStyle
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.text.withLink
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.TextUnit
import androidx.compose.ui.unit.em
import androidx.compose.ui.unit.sp

/** The variable font [resource] with the four weights of the type roles. Android falls back to its own fonts for other scripts. */
private fun family(resource: Int) = FontFamily(
    listOf(400, 500, 600, 700).map { weight ->
        Font(resource, FontWeight(weight), variationSettings = FontVariation.Settings(FontVariation.weight(weight)))
    },
)

private val Geist = family(R.font.geist)
private val GeistMono = family(R.font.geist_mono)

private fun voiceOf(language: String) = SpanStyle(localeList = if (language.isEmpty()) null else LocaleList(language))

/** A screen reader reads these [words], or the [part] of them, in the voice of their [language], if that is known. */
fun inLanguage(words: String, language: String, part: String = words): AnnotatedString = buildAnnotatedString {
    append(words)
    val from = if (language.isEmpty() || part.isEmpty()) -1 else words.indexOf(part)
    if (from >= 0) addStyle(voiceOf(language), from, from + part.length)
}

/** Centers a line in its height, as a browser does. */
private val CenteredLines = LineHeightStyle(LineHeightStyle.Alignment.Center, LineHeightStyle.Trim.None)

/** Text in one of the type roles. [cut] keeps it on one line. What needs more than its [lines] ends in an ellipsis. */
@Composable
fun Text(
    text: String,
    role: TextRole,
    modifier: Modifier = Modifier,
    color: Color = BaanderTheme.colors.foreground,
    weight: Int = role.weight,
    align: TextAlign = TextAlign.Unspecified,
    cut: Boolean = false,
    heading: Boolean = false,
    lines: Int = if (cut) 1 else Int.MAX_VALUE,
) {
    val shown = if (role.uppercase) text.uppercase() else text
    val rules = remember(text) { scriptRules(text) }
    BasicText(
        text = shown,
        modifier = if (heading) modifier.semantics { heading() } else modifier,
        style = role.style(rules).copy(color = color, fontWeight = FontWeight(weight), textAlign = align),
        maxLines = lines,
        overflow = TextOverflow.Ellipsis,
    )
}

/**
 * A paragraph to read at length, in type of the [size] that somebody has chosen for that, and not in a role. A [headline] in it is
 * larger and bolder. The words are in this [language], if that is known. [onLayout] hears where they stand.
 */
@Composable
fun ReadingText(
    text: String,
    size: Dp,
    color: Color,
    modifier: Modifier = Modifier,
    heading: Boolean = false,
    headline: Boolean = false,
    language: String = "",
    onLayout: (TextLayoutResult) -> Unit = {},
) {
    val rules = remember(text) { scriptRules(text) }
    val high = with(LocalDensity.current) { (if (headline) size * 1.3f else size).toSp() }
    val line = maxOf(if (headline) 1.25f else 1.6f, rules.lineHeight)
    BasicText(
        remember(text, language) { inLanguage(text, language) },
        if (heading || headline) modifier.semantics { heading() } else modifier,
        TextRole.Body.style(rules).run { copy(color = color, fontSize = high, lineHeight = high * line, fontWeight = if (headline) FontWeight(600) else fontWeight) },
        onTextLayout = onLayout,
    )
}

/** A text in pieces, of which those that match are bold and stand out of the quiet [color]. All are in this [language], if that is known. */
@Composable
internal fun PassageText(pieces: List<PassagePiece>, color: Color, modifier: Modifier = Modifier, lines: Int = Int.MAX_VALUE, language: String = "") {
    val role = TextRole.BodySm
    val match = SpanStyle(BaanderTheme.colors.foreground, fontWeight = FontWeight.Bold)
    val text = remember(pieces, match, language) {
        buildAnnotatedString {
            withStyle(voiceOf(language)) { for (piece in pieces) if (piece.isMatch) withStyle(match) { append(piece.text) } else append(piece.text) }
        }
    }
    val rules = remember(text) { scriptRules(text.text) }
    BasicText(text, modifier, role.style(rules).copy(color = color), overflow = TextOverflow.Ellipsis, maxLines = lines)
}

/** A part of a paragraph with what the hand or the printer has given it. One that is [isRaised] is small and stands higher, as the number of a note does. */
@Immutable
data class SetPiece(val text: String, val isBold: Boolean = false, val isItalic: Boolean = false, val isRaised: Boolean = false)

/** A paragraph in pieces that differ in their type. They are shown as they come, whatever looks like markup in them. */
@Composable
fun SetText(pieces: List<SetPiece>, role: TextRole, modifier: Modifier = Modifier, color: Color = BaanderTheme.colors.foreground) {
    val text = remember(pieces) {
        buildAnnotatedString {
            for (piece in pieces) {
                val style = SpanStyle(
                    fontWeight = if (piece.isBold) FontWeight.Bold else null,
                    fontStyle = if (piece.isItalic) FontStyle.Italic else null,
                    fontSize = if (piece.isRaised) 0.75.em else TextUnit.Unspecified,
                    baselineShift = if (piece.isRaised) BaselineShift.Superscript else null,
                )
                withStyle(style) { append(piece.text) }
            }
        }
    }
    val rules = remember(text) { scriptRules(text.text) }
    BasicText(text, modifier, role.style(rules).copy(color = color))
}

/** A part of a text. One with an [address] is a link that leads there. */
@Immutable
data class LinkPiece(val text: String, val address: String? = null)

/** A text in pieces, of which some are links. No ring fits around a part of a text, so a link with the focus stands on the ring's color. */
@Composable
fun LinkedText(pieces: List<LinkPiece>, role: TextRole, onOpen: (String) -> Unit, modifier: Modifier = Modifier) {
    val colors = BaanderTheme.colors
    val currentOnOpen by rememberUpdatedState(onOpen)
    val text = remember(pieces, colors) {
        val styles = TextLinkStyles(
            SpanStyle(colors.accentText, textDecoration = TextDecoration.Underline),
            focusedStyle = SpanStyle(colors.background, background = colors.ring),
            pressedStyle = SpanStyle(background = colors.pressed),
        )
        buildAnnotatedString {
            for (piece in pieces) {
                val address = piece.address
                if (address == null) append(piece.text) else withLink(LinkAnnotation.Url(address, styles) { currentOnOpen(address) }) { append(piece.text) }
            }
        }
    }
    val rules = remember(text) { scriptRules(text.text) }
    BasicText(text, modifier, role.style(rules).copy(color = colors.foreground))
}

/** A code that a person types on another device. */
@Composable
fun CodeText(code: String, modifier: Modifier = Modifier) = BasicText(
    code,
    modifier,
    TextRole.Hero.style(ScriptRules.None).copy(fontFamily = GeistMono, letterSpacing = 0.08.em, color = BaanderTheme.colors.foreground),
)

/** A typed value has no language, so a field gives every script the same room. */
@Composable
internal fun inputStyle(): TextStyle {
    val role = TextRole.Body
    val size = role.currentSize
    return role.style(ScriptRules.None).copy(letterSpacing = 0.em, lineHeight = size * 2f, color = BaanderTheme.colors.foreground)
}

/** Digits that a person compares with those on another screen, far apart and in the middle. */
@Composable
internal fun codeStyle(): TextStyle = TextRole.Title.style(ScriptRules.None)
    .copy(fontFamily = GeistMono, letterSpacing = 0.2.em, textAlign = TextAlign.Center, color = BaanderTheme.colors.foreground)

private val TextRole.currentSize: TextUnit
    @Composable @ReadOnlyComposable get() = if (BaanderTheme.form == Form.Phone) phoneSize else size

/** As a multiple of the size. */
private val TextRole.currentLineHeight: Float
    @Composable @ReadOnlyComposable get() = if (BaanderTheme.form == Form.Phone) phoneLineHeight.value / phoneSize.value else lineHeight.value / size.value

/** The room of one line, unless a script needs more. Android enlarges large text less than small text, and a line goes by the size of its text. */
internal val TextRole.lineRoom: Dp
    @Composable @ReadOnlyComposable get() = with(LocalDensity.current) { currentSize.toDp() } * currentLineHeight

@Composable
private fun TextRole.style(rules: ScriptRules): TextStyle {
    val roleSize = currentSize
    val size = if (rules.isBurmese) (roleSize.value + 2).sp else roleSize
    val lineHeight = maxOf(currentLineHeight, rules.lineHeight)
    return TextStyle(
        fontFamily = if (mono) GeistMono else Geist,
        fontWeight = FontWeight(weight),
        fontSize = size,
        lineHeight = size * lineHeight,
        letterSpacing = if (rules.tracked) tracking else 0.em,
        fontFeatureSettings = if (mono) "tnum" else null,
        lineHeightStyle = CenteredLines,
        lineBreak = LineBreak.Simple.copy(strictness = LineBreak.Strictness.Strict),
    )
}

/**
 * What the scripts in a text ask of its role: the least line height as a multiple of the size, whether the role keeps
 * its tracking, and whether the whole text is Burmese, which is set 2 sp larger.
 */
internal data class ScriptRules(val lineHeight: Float, val tracked: Boolean, val isBurmese: Boolean) {
    companion object {
        val None = ScriptRules(lineHeight = 0f, tracked = true, isBurmese = false)
    }
}

/** Thai, the first of the scripts with a rule, starts here. */
private const val FirstSpecial = '\u0E00'

internal fun scriptRules(text: String): ScriptRules {
    if (text.all { it < FirstSpecial }) return ScriptRules.None
    val scripts = text.codePoints().toArray().filterNot(::isNeutral).map(Character.UnicodeScript::of).toSet()
    val lineHeight = when {
        Character.UnicodeScript.MYANMAR in scripts -> 2f
        Character.UnicodeScript.THAI in scripts -> 1.8f
        scripts.any(EastAsian::contains) -> 1.6f
        else -> return ScriptRules.None
    }
    return ScriptRules(lineHeight, tracked = false, isBurmese = scripts.singleOrNull() == Character.UnicodeScript.MYANMAR)
}

private val EastAsian = setOf(
    Character.UnicodeScript.HAN,
    Character.UnicodeScript.HANGUL,
    Character.UnicodeScript.HIRAGANA,
    Character.UnicodeScript.KATAKANA,
)

/** Digits, spaces, punctuation and invisible joiners belong to the script around them. */
private fun isNeutral(codePoint: Int): Boolean = when (Character.getType(codePoint).toByte()) {
    Character.DECIMAL_DIGIT_NUMBER, Character.LETTER_NUMBER, Character.OTHER_NUMBER,
    Character.CONNECTOR_PUNCTUATION, Character.DASH_PUNCTUATION, Character.START_PUNCTUATION, Character.END_PUNCTUATION,
    Character.INITIAL_QUOTE_PUNCTUATION, Character.FINAL_QUOTE_PUNCTUATION, Character.OTHER_PUNCTUATION,
    Character.SPACE_SEPARATOR, Character.LINE_SEPARATOR, Character.PARAGRAPH_SEPARATOR, Character.CONTROL, Character.FORMAT,
    -> true
    else -> false
}
