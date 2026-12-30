import QtQuick
import QtQuick.Shapes
import Baander.Theme

/** A QR code, whose rows hold true for each dark module. Its colours are those that every camera reads, in every look. */
Rectangle {
    id: root
    property var matrix: []
    readonly property int moduleCount: root.matrix ? root.matrix.length : 0
    readonly property bool hasMatrix: root.moduleCount > 0
    /** One rectangle for each run of dark modules, in modules. */
    readonly property string path: {
        const runs = [];
        for (let y = 0; y < root.moduleCount; ++y) {
            const row = root.matrix[y];
            for (let x = 0; x < row.length; ++x) {
                if (!row[x]) continue;
                const start = x;
                while (x + 1 < row.length && row[x + 1]) ++x;
                runs.push("M" + start + " " + y + "h" + (x + 1 - start) + "v1h" + (start - x - 1) + "z");
            }
        }
        return runs.join("");
    }

    Accessible.role: Accessible.Graphic
    Accessible.name: "QR code with the address and the code"

    color: "#ffffff"
    radius: Theme.radius.lg

    // Lines and not a picture, so that it is sharp on a screen of any size.
    Shape {
        x: Theme.space.sm
        y: Theme.space.sm
        visible: root.hasMatrix
        transform: Scale {
            xScale: (root.width - 2 * Theme.space.sm) / Math.max(1, root.moduleCount)
            yScale: (root.height - 2 * Theme.space.sm) / Math.max(1, root.moduleCount)
        }

        ShapePath {
            strokeWidth: -1
            fillColor: "#000000"

            PathSvg { path: root.path }
        }
    }
}
