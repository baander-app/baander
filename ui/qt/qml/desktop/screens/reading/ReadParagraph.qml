import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A paragraph or a headline of a page that is read as text, with the outline around each find that it has on the page, too. */
Item {
    id: root
    /** As the client core has it: whether it is a `headline`, and its `pieces`, each with its `text` and whether that is a `match`. */
    property var paragraph: ({ headline: false, pieces: [] })
    /** The size in which the member reads. */
    property real size: 0
    property string paper: ""
    property alias color: words.color
    readonly property bool headline: root.paragraph.headline === true
    /** Of the letters. A headline is larger than the text. */
    readonly property real letters: root.headline ? root.size * 1.3 : root.size

    readonly property alias words: words
    readonly property alias finds: finds
    /** The find at each line that it stands in, as shares of the words. */
    readonly property var boxes: {
        const pieces = root.paragraph.pieces, boxes = [];
        // The places depend on the width and the letters as well, and the layout can have the words of before.
        const isLaidOut = layout.width > 0 && layout.contentHeight > 0 && layout.length === pieces.reduce((sum, piece) => sum + piece.text.length, 0);
        let from = 0;
        for (const piece of isLaidOut ? pieces : []) {
            if (piece.match) boxes.push(...root.linesOf(from, from + piece.text.length));
            from += piece.text.length;
        }
        return boxes;
    }

    implicitHeight: words.implicitHeight
    height: implicitHeight

    /** The boxes around the letters from `from` to before `end`. */
    function linesOf(from, end) {
        const boxes = [];
        const first = layout.positionToRectangle(0), lineHeight = words.lineHeight;
        for (let at = from; at < end; ++at) {
            const left = layout.positionToRectangle(at), right = layout.positionToRectangle(at + 1);
            const line = Math.round((left.y - first.y) / left.height);
            // The place after the last letter of a line is at the start of the next one.
            const to = right.y === left.y ? right.x : left.x;
            const open = boxes[boxes.length - 1];
            if (open && open.line === line) open.right = to;
            else boxes.push({ line: line, left: left.x, right: to });
        }
        return boxes.map(box => ({
            left: box.left / words.width, top: box.line * lineHeight / words.height, width: (box.right - box.left) / words.width, height: first.height / words.height
        }));
    }

    DesktopText {
        id: words
        width: root.width
        text: root.paragraph.pieces.map(piece => piece.text).join("")
        heading: root.headline
        readingSize: root.letters
        readingLine: root.headline ? 1.25 : 1.6
        fontWeight: root.headline ? DesktopTheme.font.weightSemiBold : words.typeRole.weight
        fit: "wrap"

        Repeater {
            id: finds
            model: root.boxes

            delegate: MarkOutline {
                required property var modelData
                box: modelData
                border.color: PagePaper.inkOf(root.paper).find
                edge: PagePaper.inkOf(root.paper).edge
            }
        }
    }

    // Text does not tell where its letters stand. This has the same lines.
    TextEdit {
        id: layout
        width: words.width
        visible: false
        readOnly: true
        text: words.text
        textFormat: TextEdit.PlainText
        font: words.font
        wrapMode: TextEdit.Wrap
        Accessible.ignored: true
    }
}
