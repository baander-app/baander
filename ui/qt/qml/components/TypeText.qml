import QtQuick
import Baander.Theme
import Baander.Typography

/** Text styled with a theme role plus the script rules for the characters it contains. */
Text {
    id: root
    property QtObject typeRole: Theme.text.body
    /** Semantic weight override for emphasis; defaults to the role's weight. */
    property int fontWeight: root.typeRole.weight
    /** Render this text in the mono family while keeping the role's size and weight. */
    property bool mono: false
    readonly property bool monoFont: root.typeRole.mono || root.mono
    readonly property var scriptRules: Typography.textRules(root.text, root.typeRole, Theme.font, root.mono)
    readonly property string family: root.scriptRules.family

    // Titles and names come from a server or a file. As rich text they could load pictures and pose as the app.
    textFormat: Text.PlainText
    color: Theme.color.foreground
    font.family: root.family
    font.pixelSize: root.scriptRules.size
    font.weight: root.fontWeight
    font.letterSpacing: root.scriptRules.letterSpacing
    font.capitalization: root.typeRole.capitalization
    font.features: root.monoFont ? ({ "tnum": 1 }) : ({})
    lineHeight: root.scriptRules.lineHeightPx
    lineHeightMode: root.scriptRules.lineHeightMode
    wrapMode: Text.NoWrap
    elide: Text.ElideRight
    // The screens run from left to right, and a name stays beside its picture also when its script does not.
    horizontalAlignment: Text.AlignLeft
    verticalAlignment: Text.AlignVCenter
    // A text item never paints outside its own bounds, even when a parent constrains it below
    // its implicit line box. Size containers from implicitHeight instead of clipping glyphs.
    clip: true
}
