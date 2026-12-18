import QtQuick
import Baander.Theme

Item {
    id: root
    property var matrix: []
    property color backgroundColor: "#ffffff"
    property color moduleColor: "#000000"
    property alias canvas: canvas

    readonly property int size: moduleCount
    readonly property int moduleCount: matrix ? matrix.length : 0
    readonly property bool hasMatrix: moduleCount > 0

    onMatrixChanged: canvas.requestPaint()

    Canvas {
        id: canvas
        anchors.fill: parent
        visible: root.hasMatrix

        onPaint: {
            const ctx = getContext("2d");
            ctx.clearRect(0, 0, width, height);
            ctx.fillStyle = root.backgroundColor;
            ctx.fillRect(0, 0, width, height);
            if (!root.matrix || root.moduleCount === 0) return;
            const count = root.matrix.length;
            const cell = Math.min(width, height) / count;
            const offsetX = (width - cell * count) / 2;
            const offsetY = (height - cell * count) / 2;
            ctx.fillStyle = root.moduleColor;
            for (let y = 0; y < count; ++y) {
                const row = root.matrix[y];
                if (!row) continue;
                for (let x = 0; x < row.length; ++x) {
                    if (!row[x]) continue;
                    ctx.fillRect(offsetX + x * cell, offsetY + y * cell, Math.ceil(cell), Math.ceil(cell));
                }
            }
        }
    }
}
