pragma Singleton
import QtQuick
import Baander.DesktopTheme

/**
 * The papers that the pages of an issue can be shown on and the colours of what is drawn on each, also as the parts of a
 * picture's address below `image://pages/`.
 */
QtObject {
    id: root

    readonly property string warm: root.multiplied(DesktopTheme.reader.paper.warm)
    readonly property string dimmed: root.multiplied(DesktopTheme.reader.paper.dimmed)
    readonly property string inverted: DesktopTheme.reader.paper.inverted.join(",")

    /** What white is on each paper, which the edge around a mark has too. */
    readonly property var whites: ({
        printed: DesktopTheme.reader.marks.light.edge, warm: DesktopTheme.reader.paper.warm,
        dimmed: DesktopTheme.reader.paper.dimmed, inverted: DesktopTheme.reader.marks.inverted.edge
    })

    /** The matrix that multiplies a page with `colour`. */
    function multiplied(colour) {
        return [colour.r, 0, 0, 0, 0, colour.g, 0, 0, 0, 0, colour.b, 0].map(share => +share.toFixed(6)).join(",");
    }

    /**
     * The colours of the marks on this paper: `yellow`, `green`, `blue` and `pink`, each with its `fill` and its `line`, and
     * `find`, `selection` and `cursor`, with the `edge` around a find and the cursor.
     */
    function inkOf(paper) { return paper === "inverted" ? DesktopTheme.reader.marks.inverted : DesktopTheme.reader.marks.light; }

    /** Whether a highlight multiplies this paper, as ink does. On an inverted page it would vanish, so it lies over that one. */
    function takesInk(paper) { return paper !== "inverted"; }

    /** The highlights for the picture itself, or empty where they lie over it. */
    function marksOf(paper, highlights) {
        if (!root.takesInk(paper)) return "";
        const ink = root.inkOf(paper);
        return highlights.map(mark => [String(ink[mark.color].fill).slice(1)].concat(...mark.boxes.map(box =>
            [box.left, box.top, box.width, box.height].map(share => Math.round(share * 10000)))).join(",")).join("_");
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
