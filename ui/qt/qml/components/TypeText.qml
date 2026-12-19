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
    readonly property var scriptRules: Typography.textRules(root.text, root.typeRole)
    readonly property string family: root.monoFont ? Theme.font.mono : Theme.font.ui

    color: Theme.color.foreground
    font.family: root.family
    font.pixelSize: root.scriptRules.size
    font.weight: root.fontWeight
    font.letterSpacing: root.scriptRules.letterSpacing
    font.capitalization: root.typeRole.capitalization
    font.features: root.monoFont ? ({ "tnum": 1 }) : ({})
    lineHeight: root.scriptRules.lineHeight
    lineHeightMode: Text.ProportionalHeight
    wrapMode: Text.NoWrap
    elide: Text.ElideRight
    verticalAlignment: Text.AlignVCenter
}
