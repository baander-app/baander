import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Frequency response plot for the configured equalizer (graphic or parametric), as the filters of the
 * playback make it. In parametric mode every filter has a point: dragging it or pressing an arrow key
 * changes its frequency and gain.
 */
Item {
    id: root
    property var model: null
    property real minDb: -24
    property real maxDb: 24
    readonly property real minFrequency: 20
    readonly property real maxFrequency: 20000
    /** The filter whose point was last dragged or focused; -1 before that. */
    property int selectedIndex: -1
    readonly property var selectedFilter: root.model && root.model.eqMode === "parametric"
        && root.model.filters[root.selectedIndex] ? root.model.filters[root.selectedIndex] : null

    implicitWidth: 480
    implicitHeight: 200

    function xFor(frequency) {
        return Math.log(frequency / root.minFrequency) / Math.log(root.maxFrequency / root.minFrequency) * width;
    }
    function frequencyAt(x) {
        return root.minFrequency * Math.pow(root.maxFrequency / root.minFrequency, x / Math.max(1, width));
    }
    function yFor(gain) {
        return height / 2 - Math.max(root.minDb, Math.min(root.maxDb, gain)) / root.maxDb * height / 2;
    }
    function gainAt(y) { return (height / 2 - y) / Math.max(1, height / 2) * root.maxDb; }
    function gainText(gain) { return (gain >= 0 ? "+" : "") + Number(gain).toFixed(1) + " dB"; }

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
        onPaint: {
            const ctx = getContext("2d");
            const w = width;
            const h = height;
            ctx.clearRect(0, 0, w, h);
            if (w <= 0 || h <= 0) return;
            const line = function(x1, y1, x2, y2, alpha) {
                const muted = DesktopTheme.color.mutedForeground;
                ctx.strokeStyle = Qt.rgba(muted.r, muted.g, muted.b, alpha);
                ctx.beginPath();
                ctx.moveTo(x1, y1);
                ctx.lineTo(x2, y2);
                ctx.stroke();
            };
            ctx.lineWidth = 1;
            for (const frequency of [100, 1000, 10000]) line(root.xFor(frequency), 0, root.xFor(frequency), h, 0.08);
            line(0, h / 2, w, h / 2, 0.08);
            for (const gain of [-12, -6, 6, 12]) line(0, root.yFor(gain), w, root.yFor(gain), 0.06);

            if (!root.model) return;
            const samples = 160;
            const places = [];
            for (let i = 0; i <= samples; ++i) places.push(i / samples * w);
            const gains = root.model.responseDb(places.map(root.frequencyAt));
            ctx.strokeStyle = DesktopTheme.color.accentText;
            ctx.lineWidth = 2;
            ctx.beginPath();
            places.forEach(function(x, i) {
                const y = root.yFor(gains[i] || 0);
                if (i === 0) ctx.moveTo(x, y);
                else ctx.lineTo(x, y);
            });
            ctx.stroke();
        }
    }

    Repeater {
        model: root.model && root.model.eqMode === "parametric" ? root.model.filters.length : 0
        delegate: Item {
            id: point
            required property int index
            readonly property var filter: root.model.filters[point.index]
                || ({ enabled: false, type: "peaking", frequency: 1000, gain: 0, q: 0.7 })
            objectName: "equalizerPoint-" + point.index
            width: 24
            height: 24
            x: root.xFor(point.filter.frequency) - width / 2
            y: root.yFor(point.filter.gain) - height / 2
            z: point.activeFocus ? 1 : 0
            activeFocusOnTab: true
            Accessible.role: Accessible.Slider
            Accessible.name: "Filter " + (point.index + 1) + ": " + Math.round(point.filter.frequency) + " Hz "
                + root.gainText(point.filter.gain)

            onActiveFocusChanged: if (point.activeFocus) root.selectedIndex = point.index
            Keys.onPressed: function(event) {
                const step = event.modifiers & Qt.ShiftModifier ? 1 : 0.5;
                let patch = null;
                if (event.key === Qt.Key_Up) patch = { gain: point.filter.gain + step };
                else if (event.key === Qt.Key_Down) patch = { gain: point.filter.gain - step };
                else if (event.key === Qt.Key_Right) patch = { frequency: point.filter.frequency * 1.05 };
                else if (event.key === Qt.Key_Left) patch = { frequency: point.filter.frequency / 1.05 };
                if (!patch) return;
                event.accepted = true;
                root.model.updateFilter(point.index, patch);
            }

            Rectangle {
                anchors.centerIn: parent
                width: 12
                height: 12
                radius: 6
                opacity: point.filter.enabled ? 1 : 0.45
                color: DesktopTheme.color.accentText
                border.width: 2
                border.color: DesktopTheme.color.background
            }
            Rectangle {
                anchors.centerIn: parent
                width: 20
                height: 20
                radius: 10
                visible: root.selectedIndex === point.index
                color: "transparent"
                border.width: 2
                border.color: DesktopKeys.showsFocus(point) ? DesktopTheme.color.ring : DesktopTheme.color.accentText
            }
            MouseArea {
                anchors.fill: parent
                // The page scrolls with a vertical drag, which here means gain.
                preventStealing: true
                cursorShape: pressed ? Qt.ClosedHandCursor : Qt.OpenHandCursor
                onPressed: point.forceActiveFocus()
                onPositionChanged: function(mouse) {
                    const place = mapToItem(root, mouse.x, mouse.y);
                    root.model.updateFilter(point.index, {
                        frequency: Math.round(root.frequencyAt(place.x)),
                        gain: Math.round(root.gainAt(place.y) * 10) / 10
                    });
                }
            }
        }
    }
}
