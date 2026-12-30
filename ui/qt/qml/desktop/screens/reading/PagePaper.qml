pragma Singleton
import QtQuick
import Baander.DesktopTheme

/** The papers that the pages of an issue can be shown on, as the last part of a picture's address below `image://pages/`. */
QtObject {
    id: root

    readonly property string warm: root.multiplied(DesktopTheme.reader.paper.warm)
    readonly property string dimmed: root.multiplied(DesktopTheme.reader.paper.dimmed)
    readonly property string inverted: DesktopTheme.reader.paper.inverted.join(",")

    /** The matrix that multiplies a page with `colour`. */
    function multiplied(colour) {
        return [colour.r, 0, 0, 0, 0, colour.g, 0, 0, 0, 0, colour.b, 0].map(share => +share.toFixed(6)).join(",");
    }

    /** Empty for a page as it is printed. */
    function coloursOf(paper) {
        switch (paper) {
        case "warm": return root.warm;
        case "dimmed": return root.dimmed;
        case "inverted": return root.inverted;
        default: return "";
        }
    }
}
