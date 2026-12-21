import QtQuick
import Baander.DesktopTheme

/**
 * Frequency response plot for the configured equalizer (graphic or parametric),
 * evaluated with the same RBJ coefficients as the web player and MusicEngine.
 */
Item {
    id: root
    property var model: null
    property real minDb: -24
    property real maxDb: 24

    implicitWidth: 480
    implicitHeight: 200

    onWidthChanged: curve.requestPaint()
    onHeightChanged: curve.requestPaint()
    Connections {
        target: DesktopTheme
        ignoreUnknownSignals: true
        function onMoodChanged() { curve.requestPaint() }
        function onAccentNameChanged() { curve.requestPaint() }
    }
    Connections {
        target: root.model
        ignoreUnknownSignals: true
        function onBandsChanged() { curve.requestPaint() }
        function onFiltersChanged() { curve.requestPaint() }
        function onPreampDbChanged() { curve.requestPaint() }
        function onEqModeChanged() { curve.requestPaint() }
        function onEnabledChanged() { curve.requestPaint() }
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.muted
        border.color: DesktopTheme.color.border
        border.width: 1
    }

    Canvas {
        id: curve
        objectName: "equalizerResponseCurve"
        anchors.fill: parent
        anchors.margins: 1
        onPaint: {
            const ctx = getContext("2d");
            const w = width;
            const h = height;
            ctx.clearRect(0, 0, w, h);
            if (w <= 0 || h <= 0) return;
            const minFrequency = 20;
            const maxFrequency = 20000;
            const logMin = Math.log(minFrequency);
            const logMax = Math.log(maxFrequency);
            const xFor = function(frequency) {
                return (Math.log(frequency) - logMin) / (logMax - logMin) * w;
            };
            const yFor = function(gain) {
                const bounded = Math.max(root.minDb, Math.min(root.maxDb, gain));
                return h / 2 - (bounded / root.maxDb) * h / 2;
            };

            ctx.strokeStyle = Qt.rgba(DesktopTheme.color.mutedForeground.r,
                                      DesktopTheme.color.mutedForeground.g,
                                      DesktopTheme.color.mutedForeground.b, 0.08);
            ctx.lineWidth = 1;
            const markers = [100, 1000, 10000];
            for (let i = 0; i < markers.length; ++i) {
                const x = xFor(markers[i]);
                ctx.beginPath();
                ctx.moveTo(x, 0);
                ctx.lineTo(x, h);
                ctx.stroke();
            }
            ctx.beginPath();
            ctx.moveTo(0, h / 2);
            ctx.lineTo(w, h / 2);
            ctx.stroke();

            if (!root.model) return;
            const samples = 160;
            ctx.strokeStyle = DesktopTheme.color.accentText;
            ctx.lineWidth = 2;
            ctx.beginPath();
            for (let i = 0; i <= samples; ++i) {
                const frequency = Math.exp(logMin + (logMax - logMin) * i / samples);
                const gain = root.model.responseDb(frequency, root.model.sampleRate);
                const x = i / samples * w;
                const y = yFor(gain);
                if (i === 0) ctx.moveTo(x, y);
                else ctx.lineTo(x, y);
            }
            ctx.stroke();

            ctx.strokeStyle = Qt.rgba(DesktopTheme.color.mutedForeground.r,
                                      DesktopTheme.color.mutedForeground.g,
                                      DesktopTheme.color.mutedForeground.b, 0.06);
            ctx.lineWidth = 1;
            const gridLines = [6, 12];
            for (let i = 0; i < gridLines.length; ++i) {
                const yTop = yFor(gridLines[i]);
                const yBottom = yFor(-gridLines[i]);
                ctx.beginPath();
                ctx.moveTo(0, yTop);
                ctx.lineTo(w, yTop);
                ctx.moveTo(0, yBottom);
                ctx.lineTo(w, yBottom);
                ctx.stroke();
            }
        }
    }

    function refresh() { curve.requestPaint(); }
}
