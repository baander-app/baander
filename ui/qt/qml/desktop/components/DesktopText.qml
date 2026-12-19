import QtQuick
import Baander.DesktopTheme
import Baander.Typography

/** A Text item styled with one of DesktopTheme.text's roles and the script rules for its text. */
Text {
    id: root
    property QtObject typeRole: DesktopTheme.text.body
    /** Semantic weight override for emphasis; defaults to the role's weight. */
    property int fontWeight: root.typeRole.weight
    readonly property var scriptRules: Typography.textRules(root.text, root.typeRole)
    readonly property string family: root.typeRole.mono ? DesktopTheme.font.mono : DesktopTheme.font.ui

    color: DesktopTheme.color.foreground
    font.family: root.family
    font.pixelSize: root.scriptRules.size
    font.weight: root.fontWeight
    font.letterSpacing: root.scriptRules.letterSpacing
    font.capitalization: root.typeRole.capitalization
    font.features: root.typeRole.mono ? ({ "tnum": 1 }) : ({})
    lineHeight: root.scriptRules.lineHeight
    lineHeightMode: Text.ProportionalHeight
    verticalAlignment: Text.AlignVCenter
    elide: Text.ElideRight
    wrapMode: Text.NoWrap
}
