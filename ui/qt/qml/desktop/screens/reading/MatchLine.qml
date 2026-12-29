import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The text around the found words of a page, with those words in bold. It comes from the file of an issue, so what would
 * be markup in it is escaped.
 */
DesktopText {
    id: root
    /** Pieces, each with its `text` and whether it is a `match`. */
    property var line: []
    readonly property string plainText: root.line.map(piece => piece.text).join("")

    function escaped(text) { return text.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;"); }

    text: root.line.map(piece => piece.match
        ? "<b><font color=\"" + DesktopTheme.color.foreground + "\">" + root.escaped(piece.text) + "</font></b>"
        : root.escaped(piece.text)).join("")
    textFormat: Text.StyledText
    typeRole: DesktopTheme.text.bodySm
    color: DesktopTheme.color.mutedForeground
    fit: "wrap"
    Accessible.name: root.plainText
}
