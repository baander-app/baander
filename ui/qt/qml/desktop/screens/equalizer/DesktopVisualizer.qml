import QtQuick
import Baander.DesktopTheme

/**
 * QML visualizer surface for the desktop equalizer and fullscreen lyrics overlay. The Qt
 * music engine does not expose audio samples or FFT bins, so live analysis modes render an
 * explicit limitation instead of invented audio data; response-based modes plot the
 * configured equalizer curve, and the particle mode is driven by playback state only.
 */
Item {
    id: root
    property var model: null
    property var controller: null
    property var playback: null
    property string mode: ""
    property bool animated: true
    property bool active: true
    property bool compact: false
    property real elapsed: 0
    readonly property alias animationTimer: animationTimer

    readonly property string activeMode: {
        if (root.mode.length > 0) return root.mode;
        if (root.model) return root.model.visualizerMode;
        return "spectrum";
    }
    readonly property bool liveAudioAnalysisAvailable: false
    readonly property string limitationText: {
        switch (root.activeMode) {
        case "spectrum":
            return "Live spectrum unavailable: the Qt music engine exposes no FFT. Showing the configured EQ response.";
        case "meters":
            return "Live RMS and peak meters unavailable: the Qt music engine exposes no audio levels. Only the playback volume is shown.";
        case "phase":
            return "Stereo phase analysis unavailable: the Qt music engine exposes no captured samples.";
        case "enhanced-spectrum":
            return "Enhanced live spectrum unavailable: the Qt music engine exposes no FFT. Bars follow the configured EQ response.";
        case "circular":
            return "Circular live spectrum unavailable: the Qt music engine exposes no FFT. Bars follow the configured EQ response.";
        case "spectrogram":
            return "Live spectrogram unavailable: the Qt music engine exposes no FFT history.";
        case "particles":
            return "Particles follow playback state and position only; no live audio analysis is available.";
        default:
            return "";
        }
    }
    readonly property string modeSummary: {
        if (!root.model) return "No equalizer response loaded";
        const count = root.activeFiltersCount();
        if (root.activeMode === "meters") return "Volume " + Math.round(root.volume * 100) + "% · live levels unavailable";
        if (root.activeMode === "spectrogram") return "FFT history unavailable";
        if (root.activeMode === "particles") return root.playing ? "Playback active · ambient particles" : "Playback paused · ambient particles";
        if (root.activeMode === "phase") return "Stereo samples unavailable";
        return "Configured response · " + count + " active " + (root.model.eqMode === "parametric" ? "filters" : "bands");
    }
    readonly property var activePlayback: root.playback !== null ? root.playback : internalPlayback
    readonly property bool playing: root.activePlayback ? root.activePlayback.playing : false
    readonly property real volume: root.activePlayback ? root.activePlayback.volume : 0

    EqualizerPlayback {
        id: internalPlayback
        controller: root.controller
    }

    function activeFiltersCount() {
        if (!root.model) return 0;
        if (root.model.eqMode === "parametric") {
            let count = 0;
            const filters = root.model.filters || [];
            for (let i = 0; i < filters.length; ++i) if (filters[i].enabled) count += 1;
            return count;
        }
        return 10;
    }

    function setMode(mode) {
        if (root.model) root.model.setVisualizerMode(mode);
        else root.mode = String(mode || "");
        canvas.requestPaint();
    }

    function responseGain(frequency) {
        return root.model ? root.model.responseDb(frequency, root.model.sampleRate) : 0;
    }

    onActiveModeChanged: canvas.requestPaint()
    onActiveChanged: canvas.requestPaint()
    onWidthChanged: canvas.requestPaint()
    onHeightChanged: canvas.requestPaint()
    onElapsedChanged: if (root.activeMode === "particles") canvas.requestPaint()
    onModeChanged: canvas.requestPaint()
    onPlayingChanged: canvas.requestPaint()

    Connections {
        target: root.model
        ignoreUnknownSignals: true
        function onBandsChanged() { canvas.requestPaint() }
        function onFiltersChanged() { canvas.requestPaint() }
        function onPreampDbChanged() { canvas.requestPaint() }
        function onEqModeChanged() { canvas.requestPaint() }
        function onEnabledChanged() { canvas.requestPaint() }
        function onVisualizerModeChanged() { canvas.requestPaint() }
    }
    Connections {
        target: DesktopTheme
        ignoreUnknownSignals: true
        function onMoodChanged() { canvas.requestPaint() }
        function onAccentNameChanged() { canvas.requestPaint() }
    }
    Connections {
        target: root.activePlayback
        ignoreUnknownSignals: true
        function onPlayingChanged() { canvas.requestPaint() }
        function onVolumeChanged() { canvas.requestPaint() }
        function onPositionChanged() { if (root.activeMode === "particles") canvas.requestPaint() }
    }

    Timer {
        id: animationTimer
        interval: 50
        repeat: true
        running: root.animated && root.active && root.playing && root.visible
            && root.activeMode === "particles"
        onTriggered: root.elapsed += interval / 1000
    }

    Canvas {
        id: canvas
        objectName: "desktopVisualizerCanvas"
        anchors.fill: parent
        onPaint: {
            const ctx = getContext("2d");
            const w = width;
            const h = height;
            ctx.clearRect(0, 0, w, h);
            if (w <= 0 || h <= 0) return;

            const accent = DesktopTheme.color.accentText;
            const muted = DesktopTheme.color.mutedForeground;
            const foreground = DesktopTheme.color.foreground;
            const primary = DesktopTheme.color.primary;
            const withAlpha = function(color, alpha) {
                return Qt.rgba(color.r, color.g, color.b, alpha);
            };
            const renderMode = root.activeMode;
            const sampleCount = 64;

            const sampleResponse = function(count) {
                const values = [];
                if (!root.model) {
                    for (let i = 0; i < count; ++i) values.push(0.5);
                    return values;
                }
                for (let i = 0; i < count; ++i) {
                    const fraction = i / Math.max(1, count - 1);
                    const frequency = 20 * Math.pow(1000, fraction);
                    const gain = root.responseGain(frequency);
                    values.push(Math.max(0, Math.min(1, (gain + 24) / 48)));
                }
                return values;
            };

            if (renderMode === "meters") {
                const pad = 16;
                const trackHeight = 14;
                const gap = 14;
                const top = h / 2 - trackHeight - gap / 2;
                ctx.fillStyle = withAlpha(foreground, 0.08);
                ctx.fillRect(pad, top, w - pad * 2, trackHeight);
                ctx.fillRect(pad, top + trackHeight + gap, w - pad * 2, trackHeight);
                const volume = Math.max(0, Math.min(1, root.volume));
                ctx.fillStyle = accent;
                ctx.fillRect(pad, top + trackHeight + gap, (w - pad * 2) * volume, trackHeight);
                ctx.fillStyle = muted;
                ctx.font = "11px sans-serif";
                ctx.textAlign = "left";
                ctx.fillText("L — unavailable", pad, top - 6);
                ctx.fillText("R — unavailable", pad, top + trackHeight + gap + trackHeight + 16);
                ctx.fillText("Output volume " + Math.round(volume * 100) + "%", pad, top - 24);
                return;
            }

            if (renderMode === "phase") {
                const cx = w / 2;
                const cy = h / 2;
                ctx.strokeStyle = withAlpha(foreground, 0.16);
                ctx.lineWidth = 1;
                ctx.beginPath();
                ctx.moveTo(cx, 12);
                ctx.lineTo(cx, h - 12);
                ctx.moveTo(12, cy);
                ctx.lineTo(w - 12, cy);
                ctx.stroke();
                ctx.strokeStyle = withAlpha(foreground, 0.08);
                ctx.beginPath();
                ctx.moveTo(cx - Math.min(w, h) * 0.3, cy - Math.min(w, h) * 0.3);
                ctx.lineTo(cx + Math.min(w, h) * 0.3, cy + Math.min(w, h) * 0.3);
                ctx.moveTo(cx - Math.min(w, h) * 0.3, cy + Math.min(w, h) * 0.3);
                ctx.lineTo(cx + Math.min(w, h) * 0.3, cy - Math.min(w, h) * 0.3);
                ctx.stroke();
                ctx.fillStyle = muted;
                ctx.font = "12px sans-serif";
                ctx.textAlign = "center";
                ctx.fillText("Phase unavailable", cx, cy - 8);
                ctx.fillText("No captured stereo samples", cx, cy + 12);
                return;
            }

            if (renderMode === "spectrogram") {
                ctx.strokeStyle = withAlpha(foreground, 0.05);
                ctx.lineWidth = 1;
                for (let line = 1; line < 6; ++line) {
                    const y = h * line / 6;
                    ctx.beginPath();
                    ctx.moveTo(0, y);
                    ctx.lineTo(w, y);
                    ctx.stroke();
                }
                ctx.fillStyle = muted;
                ctx.font = "12px sans-serif";
                ctx.textAlign = "center";
                ctx.fillText("Spectrogram unavailable", w / 2, h / 2 - 8);
                ctx.fillText("No FFT history from the Qt music engine", w / 2, h / 2 + 12);
                return;
            }

            if (renderMode === "particles") {
                const count = root.compact ? 18 : 42;
                ctx.fillStyle = accent;
                for (let i = 0; i < count; ++i) {
                    const seed = i * 12.9898;
                    const baseX = (Math.sin(seed) * 0.5 + 0.5);
                    const baseY = (Math.cos(seed * 1.37) * 0.5 + 0.5);
                    const speed = 0.012 + (i % 5) * 0.006;
                    const x = ((baseX + root.elapsed * speed * (i % 2 === 0 ? 1 : -0.6)) % 1 + 1) % 1;
                    const y = ((baseY + root.elapsed * speed * 0.5) % 1 + 1) % 1;
                    const size = 1.5 + (i % 4) * 0.8;
                    ctx.globalAlpha = 0.25 + (i % 5) * 0.1;
                    ctx.beginPath();
                    ctx.arc(x * w, y * h, size, 0, Math.PI * 2);
                    ctx.fill();
                }
                ctx.globalAlpha = 1;
                ctx.fillStyle = muted;
                ctx.font = "11px sans-serif";
                ctx.textAlign = "left";
                ctx.fillText(root.playing ? "Ambient particles · playback active · no audio FFT" : "Ambient particles · paused · no audio FFT", 12, h - 12);
                return;
            }

            if (renderMode === "circular") {
                const cx = w / 2;
                const cy = h / 2;
                const values = sampleResponse(sampleCount);
                const radius = Math.min(w, h) * 0.2;
                const maxLength = Math.min(w, h) * 0.28;
                ctx.strokeStyle = accent;
                ctx.lineWidth = Math.max(1.5, 2 * Math.PI * radius / sampleCount * 0.6);
                ctx.lineCap = "round";
                for (let i = 0; i < values.length; ++i) {
                    const length = values[i] * maxLength;
                    if (length < 0.2) continue;
                    const angle = i / values.length * 2 * Math.PI - Math.PI / 2;
                    ctx.beginPath();
                    ctx.moveTo(cx + Math.cos(angle) * radius, cy + Math.sin(angle) * radius);
                    ctx.lineTo(cx + Math.cos(angle) * (radius + length), cy + Math.sin(angle) * (radius + length));
                    ctx.stroke();
                }
                return;
            }

            if (renderMode === "enhanced-spectrum") {
                const values = sampleResponse(sampleCount);
                const gap = 2;
                const barWidth = Math.max(1, (w - gap * (values.length - 1)) / values.length);
                ctx.fillStyle = accent;
                for (let i = 0; i < values.length; ++i) {
                    const barHeight = Math.max(1, values[i] * h * 0.86);
                    ctx.fillRect(i * (barWidth + gap), h - barHeight, barWidth, barHeight);
                }
                ctx.fillStyle = muted;
                ctx.font = "11px sans-serif";
                ctx.textAlign = "left";
                ctx.fillText("EQ response bars · live FFT unavailable", 12, 18);
                return;
            }

            // spectrum: bars plus the configured response curve.
            const values = sampleResponse(sampleCount);
            const gap = 2;
            const barWidth = Math.max(1, (w - gap * (values.length - 1)) / values.length);
            ctx.fillStyle = withAlpha(primary, 0.45);
            for (let i = 0; i < values.length; ++i) {
                const barHeight = Math.max(1, values[i] * h * 0.86);
                ctx.fillRect(i * (barWidth + gap), h - barHeight, barWidth, barHeight);
            }
            ctx.strokeStyle = accent;
            ctx.lineWidth = 2;
            ctx.beginPath();
            for (let i = 0; i < values.length; ++i) {
                const x = i * (barWidth + gap) + barWidth / 2;
                const y = h - values[i] * h * 0.86;
                if (i === 0) ctx.moveTo(x, y);
                else ctx.lineTo(x, y);
            }
            ctx.stroke();
            ctx.fillStyle = foreground;
            ctx.font = "11px sans-serif";
            ctx.textAlign = "left";
            ctx.fillText("EQ response · live FFT unavailable", 12, 18);
        }
    }
}
