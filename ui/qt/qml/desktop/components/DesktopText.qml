import QtQuick
import Baander.DesktopTheme
import Baander.Typography

/** A Text item styled with one of DesktopTheme.text's roles and the script rules for its text. */
Text {
    id: root
    property QtObject typeRole: DesktopTheme.text.body
    /** Role's weight; set `fontWeight` to override without changing the role. */
    property int fontWeight: root.typeRole.weight
    /** The size in which the member reads running text, or 0 for the size of the role. */
    property real readingSize: 0
    /** How far apart those lines are, by the size. */
    property real readingLine: 1.6
    /** Render this text in the mono family while keeping the role's size and weight. */
    property bool mono: false
    /**
     * Fit mode: `elide` is a single line with right ellipsis, `wrap` wraps words, breaks one that is
     * longer than a line, and takes its implicit height from the wrapped lines, and `bounded` wraps inside an explicit
     * height. `maxLines` bounds a `wrap` label with a trailing ellipsis.
     */
    property string fit: "elide"
    property int maxLines: 0
    /** The title of a page or of a part of it, by which a screen reader moves through the page. */
    property bool heading: false
    readonly property bool monoFont: root.typeRole.mono || root.mono
    readonly property var shownRole: root.readingSize <= 0 ? root.typeRole : ({
        size: root.readingSize, lineHeight: root.readingLine, weight: root.typeRole.weight, letterSpacing: root.typeRole.letterSpacing,
        capitalization: root.typeRole.capitalization, mono: root.typeRole.mono
    })
    readonly property var scriptRules: Typography.textRules(root.text, root.shownRole, DesktopTheme.font, root.mono)
    readonly property string family: root.scriptRules.family
    /** How far its one line reaches, which is less than the width where it is cut at a letter. */
    readonly property real lineEnd: Math.min(root.width, Math.ceil(root.contentWidth))

    color: DesktopTheme.color.foreground
    font.family: root.family
    font.pixelSize: root.scriptRules.size
    font.weight: root.fontWeight
    font.letterSpacing: root.scriptRules.letterSpacing
    font.capitalization: root.typeRole.capitalization
    font.features: root.monoFont ? ({ "tnum": 1 }) : ({})
    lineHeight: root.scriptRules.lineHeightPx
    lineHeightMode: root.scriptRules.lineHeightMode
    verticalAlignment: Text.AlignVCenter
    wrapMode: root.fit === "elide" ? Text.NoWrap : Text.Wrap
    elide: root.fit === "elide" || root.maxLines > 0 ? Text.ElideRight : Text.ElideNone
    maximumLineCount: root.maxLines > 0 ? root.maxLines : 0
    // A text item never paints outside its own bounds, even when a parent constrains it below
    // its implicit line box. Size containers from implicitHeight instead of clipping glyphs.
    clip: true
    // Names and descriptions come from the server, and AutoText would render markup in them and
    // fetch the source of an <img> tag. A caller with markup of its own sets another format.
    textFormat: Text.PlainText

    // A control that names itself with this text sets `Accessible.ignored` on it.
    Accessible.role: root.heading ? Accessible.Heading : Accessible.StaticText
    Accessible.name: root.text
    Accessible.ignored: root.text.length === 0
}
