import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The visualizer of the equalizer page and the fullscreen lyrics overlay. It shows what
 * `MusicEngine.audioAnalysis` measures in the decoded signal, and asks for that analysis only while
 * it is on screen. Without a measurement the bar modes show the configured equalizer response.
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
    readonly property var activePlayback: root.playback !== null ? root.playback : internalPlayback
    readonly property bool playing: root.activePlayback ? root.activePlayback.playing : false
    readonly property real volume: root.activePlayback ? root.activePlayback.volume : 0

    readonly property var musicEngine: root.controller && root.controller.musicEngine ? root.controller.musicEngine : null
    readonly property var analysis: root.musicEngine && root.musicEngine.audioAnalysis ? root.musicEngine.audioAnalysis : null
    readonly property bool liveAudioAnalysisAvailable: root.analysis !== null && root.analysis.available === true
    readonly property bool live: root.liveAudioAnalysisAvailable && root.playing
    readonly property bool onScreen: root.active && root.visible
        && root.Window.visibility !== Window.Hidden && root.Window.visibility !== Window.Minimized
    /** The analysis this item is registered with. */
    property QtObject watched: null

    readonly property real floorDb: -72
    /** How far a bar falls between two frames of 40 ms: 35 dB a second. */
    readonly property real fall: 1.4 / 72
    readonly property var frequencies: {
        const result = [];
        for (let band = 0; band < 31; ++band) result.push(1000 * Math.pow(2, (band - 17) / 3));
        return result;
    }
    readonly property var responseLevels: {
        const gains = root.model ? root.model.responseDb(root.frequencies) : [];
        return root.frequencies.map(function(frequency, band) { return root.responseFraction(gains[band] || 0); });
    }
    property var measuredLevels: []
    property var heldPeaks: []
    /** The loudest band of the last frame. */
    property real peakFrequency: 0
    property real peakDb: -120
    /** What the bars show, 0–1 for each of `frequencies`. */
    readonly property var levels: root.live ? root.measuredLevels : root.responseLevels
    readonly property real energy: root.live ? root.highest(root.measuredLevels, root.measuredLevels.length) : 0
    readonly property real bass: root.live ? root.highest(root.measuredLevels, 9) : 0

    /** A frame of the analysis is ready to draw. */
    signal measured()

    readonly property string limitationText: {
        const bars = ["spectrum", "enhanced-spectrum", "circular"].indexOf(root.activeMode) >= 0;
        if (!root.analysis) return "No audio engine is connected.";
        if (!root.liveAudioAnalysisAvailable) {
            return "Bit-perfect playback runs no audio filter, so nothing is measured."
                + (bars ? " The bars show the configured EQ response." : "");
        }
        if (!root.playing) return "Play music to see its signal." + (bars ? " The bars show the configured EQ response." : "");
        switch (root.activeMode) {
        case "meters":
            return "RMS level of each channel and momentary loudness (EBU R128), measured before the equalizer.";
        case "phase":
            return "The stereo image, measured before the equalizer: upright for equal channels, flat for opposite ones.";
        case "enhanced-spectrum":
            return "Peak level in thirds of an octave with peak hold, measured before the equalizer.";
        case "circular":
            return "Peak level in thirds of an octave, from 20 Hz at the top to 20 kHz at the bottom on both sides.";
        case "spectrogram":
            return "The spectrum over time, from 20 Hz at the bottom to 20 kHz at the top. Brighter is louder.";
        case "particles":
            return "Particles follow the level and the bass of the music.";
        default:
            return "Peak level in thirds of an octave, measured before the equalizer. The line is the configured EQ response.";
        }
    }
    readonly property string modeSummary: {
        if (root.live) {
            if (root.activeMode === "meters") return "Loudness " + root.levelText(root.analysis.momentaryLufs, "LUFS");
            if (root.activeMode === "phase") return "Correlation " + root.signedText(root.analysis.correlation, 2);
            return root.peakDb > -120
                ? "Peak " + root.frequencyText(root.peakFrequency) + " at " + root.levelText(root.peakDb, "dBFS") : "Silence";
        }
        if (root.activeMode === "meters") return "Volume " + Math.round(root.volume * 100) + "%";
        if (!root.model) return "No equalizer response loaded";
        return "Configured response · " + root.activeFiltersCount() + " active "
            + (root.model.eqMode === "parametric" ? "filters" : "bands");
    }

    EqualizerPlayback {
        id: internalPlayback
        controller: root.controller
    }

    function activeFiltersCount() {
        if (!root.model) return 0;
        if (root.model.eqMode !== "parametric") return 10;
        return (root.model.filters || []).filter(function(filter) { return filter.enabled; }).length;
    }

    function setMode(mode) {
        if (root.model) root.model.setVisualizerMode(mode);
        else root.mode = String(mode || "");
    }

    function responseFraction(gain) { return Math.max(0, Math.min(1, (gain + 24) / 48)); }
    function levelFraction(db, floor) { return Math.max(0, Math.min(1, 1 - db / floor)); }
    function power(db) { return db <= -120 ? 0 : Math.pow(10, db / 10); }
    function translucent(color, alpha) { return Qt.rgba(color.r, color.g, color.b, alpha); }
    function signedText(value, digits) { return (value >= 0 ? "+" : "") + value.toFixed(digits); }
    function levelText(db, unit) { return (db <= -120 ? "–" : db.toFixed(1)) + " " + unit; }
    function frequencyText(hz) {
        return hz < 1000 ? Math.round(hz) + " Hz" : Number((hz / 1000).toFixed(1)) + " kHz";
    }
    function highest(values, count) {
        let result = 0;
        for (let i = 0; i < count; ++i) result = Math.max(result, values[i] || 0);
        return result;
    }

    function follow() {
        const wanted = root.onScreen ? root.analysis : null;
        if (wanted === root.watched) return;
        if (root.watched) root.watched.unwatch(root);
        root.watched = wanted;
        if (wanted) wanted.watch(root);
    }

    function takeFrame() {
        if (!root.live) return;
        const bands = root.analysis.bands;
        const levels = [];
        const peaks = [];
        let loudest = 0;
        for (let i = 0; i < bands.length; ++i) {
            const level = root.levelFraction(bands[i], root.floorDb);
            levels.push(Math.max(level, (root.measuredLevels[i] || 0) - root.fall));
            peaks.push(Math.max(level, (root.heldPeaks[i] || 0) - root.fall / 4));
            if (bands[i] > bands[loudest]) loudest = i;
        }
        root.measuredLevels = levels;
        root.heldPeaks = peaks;
        root.peakFrequency = root.frequencies[loudest];
        root.peakDb = bands[loudest];
        root.measured();
    }

    onOnScreenChanged: root.follow()
    onAnalysisChanged: root.follow()
    onLiveChanged: {
        root.measuredLevels = [];
        root.heldPeaks = [];
        root.peakDb = -120;
    }
    Component.onCompleted: root.follow()

    Connections {
        target: root.watched
        ignoreUnknownSignals: true
        function onUpdated() { root.takeFrame() }
    }

    Timer {
        id: animationTimer
        interval: 50
        repeat: true
        running: root.animated && root.active && root.playing && root.visible
            && root.activeMode === "particles"
        onTriggered: root.elapsed += interval / 1000 * (1 + 3 * root.energy)
    }

    Loader {
        anchors.fill: parent
        sourceComponent: {
            switch (root.activeMode) {
            case "meters": return metersView;
            case "phase": return phaseView;
            case "circular": return circularView;
            case "spectrogram": return spectrogramView;
            case "particles": return particlesView;
            default: return barsView;
            }
        }
    }

    Component {
        id: barsView
        Item {
            id: bars
            readonly property bool enhanced: root.activeMode === "enhanced-spectrum"
            readonly property real slot: width / root.frequencies.length
            readonly property real reach: height * 0.86

            Repeater {
                model: root.frequencies.length
                delegate: Rectangle {
                    required property int index
                    objectName: "visualizerBar-" + index
                    x: index * bars.slot + bars.slot * 0.1
                    y: bars.height - height
                    width: Math.max(1, bars.slot * 0.8)
                    height: Math.max(1, (root.levels[index] || 0) * bars.reach)
                    radius: Math.min(2, width / 2)
                    color: bars.enhanced ? DesktopTheme.color.accentText : root.translucent(DesktopTheme.color.primary, 0.45)
                }
            }
            Repeater {
                model: bars.enhanced && root.live ? root.frequencies.length : 0
                delegate: Rectangle {
                    required property int index
                    x: index * bars.slot + bars.slot * 0.1
                    y: bars.height - (root.heldPeaks[index] || 0) * bars.reach - 4
                    width: Math.max(1, bars.slot * 0.8)
                    height: 2
                    color: DesktopTheme.color.foreground
                }
            }
            Canvas {
                id: responseLine
                anchors.fill: parent
                visible: !bars.enhanced
                readonly property var levels: root.responseLevels
                readonly property color line: DesktopTheme.color.accentText
                onLevelsChanged: requestPaint()
                onLineChanged: requestPaint()
                onWidthChanged: requestPaint()
                onHeightChanged: requestPaint()
                onPaint: {
                    const ctx = getContext("2d");
                    ctx.clearRect(0, 0, width, height);
                    ctx.strokeStyle = line;
                    ctx.lineWidth = 2;
                    ctx.beginPath();
                    for (let i = 0; i < levels.length; ++i) {
                        const x = (i + 0.5) * bars.slot;
                        const y = height - levels[i] * bars.reach;
                        if (i === 0) ctx.moveTo(x, y);
                        else ctx.lineTo(x, y);
                    }
                    ctx.stroke();
                }
            }
            Repeater {
                model: root.compact ? [] : [100, 1000, 10000]
                delegate: DesktopText {
                    required property real modelData
                    x: (Math.log2(modelData / 1000) * 3 + 17.5) * bars.slot - width / 2
                    y: 6
                    text: root.frequencyText(modelData)
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
            }
        }
    }

    component LevelMeter: Item {
        id: meter
        property string label: ""
        property real db: -120
        width: parent ? parent.width : 0
        height: 18
        DesktopText {
            id: meterLabel
            width: 16
            anchors.verticalCenter: parent.verticalCenter
            text: meter.label
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }
        Rectangle {
            id: meterTrack
            anchors.left: meterLabel.right
            anchors.right: meterValue.left
            anchors.margins: 8
            anchors.verticalCenter: parent.verticalCenter
            height: 12
            radius: 2
            color: root.translucent(DesktopTheme.color.foreground, 0.08)
            Rectangle {
                objectName: "visualizerMeterFill-" + meter.label
                width: root.levelFraction(meter.db, -60) * parent.width
                height: parent.height
                radius: parent.radius
                color: DesktopTheme.color.accentText
            }
        }
        DesktopText {
            id: meterValue
            anchors.right: parent.right
            anchors.verticalCenter: parent.verticalCenter
            width: 88
            text: root.levelText(meter.db, "dBFS")
            typeRole: DesktopTheme.text.caption
            mono: true
            horizontalAlignment: Text.AlignRight
        }
    }

    Component {
        id: metersView
        Item {
            Column {
                anchors.centerIn: parent
                width: Math.max(0, Math.min(720, parent.width - 32))
                spacing: 12
                LevelMeter { label: "L"; db: root.live ? root.analysis.leftDb : -120 }
                LevelMeter { label: "R"; db: root.live ? root.analysis.rightDb : -120 }
                Flow {
                    width: parent.width
                    spacing: 18
                    Repeater {
                        model: {
                            const facts = [
                                "Momentary " + root.levelText(root.live ? root.analysis.momentaryLufs : -120, "LUFS"),
                                "Peak " + (root.live && root.peakDb > -120 ? root.frequencyText(root.peakFrequency) : "–")
                            ];
                            const engine = root.musicEngine;
                            if (engine && typeof engine.trackLoudnessLufs === "number") {
                                facts.push("Track " + root.levelText(engine.trackLoudnessLufs, "LUFS"));
                            }
                            if (root.activePlayback) {
                                facts.push("Normalization " + root.signedText(root.activePlayback.normalizationGainDb, 1) + " dB");
                            }
                            facts.push("Volume " + Math.round(root.volume * 100) + "%");
                            return facts;
                        }
                        delegate: DesktopText {
                            required property string modelData
                            text: modelData
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }
                    }
                }
            }
        }
    }

    Component {
        id: phaseView
        Item {
            id: phase
            readonly property real size: Math.max(0, Math.min(width, height - 28) * 0.92)
            readonly property real mid: root.live ? root.power(root.analysis.midDb) : 0
            readonly property real side: root.live ? root.power(root.analysis.sideDb) : 0
            /** Mean of side times mid with the left channel on the left, a quarter of the level difference. */
            readonly property real shared: root.live
                ? (root.power(root.analysis.rightDb) - root.power(root.analysis.leftDb)) / 4 : 0
            readonly property real spread: Math.hypot((mid - side) / 2, shared)
            readonly property real major: (mid + side) / 2 + spread
            readonly property real minor: Math.max(0, (mid + side) / 2 - spread)
            readonly property real reach: major > 0 ? root.levelFraction(10 * Math.log10(major), -60) : 0

            Item {
                width: phase.size
                height: phase.size
                anchors.horizontalCenter: parent.horizontalCenter
                y: 6
                Repeater {
                    model: 4
                    delegate: Rectangle {
                        required property int index
                        anchors.centerIn: parent
                        width: 1
                        height: parent.height
                        rotation: index * 45
                        antialiasing: true
                        color: root.translucent(DesktopTheme.color.foreground, index % 2 === 0 ? 0.16 : 0.08)
                    }
                }
                // The covariance ellipse of side (across) and mid (up).
                Rectangle {
                    id: image
                    objectName: "visualizerStereoImage"
                    anchors.fill: parent
                    radius: width / 2
                    antialiasing: true
                    color: root.translucent(DesktopTheme.color.accentText, 0.55)
                    transform: [
                        Scale {
                            origin.x: image.width / 2
                            origin.y: image.height / 2
                            xScale: phase.major > 0 ? Math.max(0.012, phase.reach * Math.sqrt(phase.minor / phase.major)) : 0
                            yScale: phase.reach
                        },
                        Rotation {
                            origin.x: image.width / 2
                            origin.y: image.height / 2
                            angle: Math.atan2(2 * phase.shared, phase.mid - phase.side) * 90 / Math.PI
                        }
                    ]
                }
                DesktopText {
                    visible: !root.compact
                    text: "L"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
                DesktopText {
                    visible: !root.compact
                    anchors.right: parent.right
                    text: "R"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
            }
            Rectangle {
                id: correlationTrack
                anchors.horizontalCenter: parent.horizontalCenter
                y: phase.height - 14
                width: Math.max(0, Math.min(280, phase.width - 80))
                height: 4
                radius: 2
                color: root.translucent(DesktopTheme.color.foreground, 0.12)
                Rectangle {
                    visible: root.live && phase.major > 0
                    x: (root.analysis ? root.analysis.correlation + 1 : 1) / 2 * parent.width - width / 2
                    anchors.verticalCenter: parent.verticalCenter
                    width: 10
                    height: 10
                    radius: 5
                    color: DesktopTheme.color.accentText
                }
                DesktopText {
                    visible: !root.compact
                    anchors.right: parent.left
                    anchors.rightMargin: 8
                    anchors.verticalCenter: parent.verticalCenter
                    text: "-1"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
                DesktopText {
                    visible: !root.compact
                    anchors.left: parent.right
                    anchors.leftMargin: 8
                    anchors.verticalCenter: parent.verticalCenter
                    text: "+1"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
            }
        }
    }

    Component {
        id: circularView
        Item {
            id: circle
            readonly property real inner: Math.min(width, height) * 0.2
            readonly property real reach: Math.min(width, height) * 0.28
            readonly property int spokes: root.frequencies.length * 2
            Repeater {
                model: circle.spokes
                delegate: Item {
                    id: spoke
                    required property int index
                    // Low to high frequencies down the right side, and back up the left.
                    readonly property int band: Math.min(index, circle.spokes - 1 - index)
                    x: circle.width / 2
                    y: circle.height / 2
                    rotation: (index + 0.5) * 360 / circle.spokes
                    transformOrigin: Item.TopLeft
                    Rectangle {
                        width: Math.max(1.5, 2 * Math.PI * circle.inner / circle.spokes * 0.6)
                        height: (root.levels[spoke.band] || 0) * circle.reach
                        x: -width / 2
                        y: -circle.inner - height
                        radius: width / 2
                        antialiasing: true
                        color: DesktopTheme.color.accentText
                    }
                }
            }
        }
    }

    component SpectrogramTile: Canvas {
        property var columns: []
        property real columnWidth: 3
        readonly property color ink: DesktopTheme.color.accentText
        function put(x, levels) {
            columns.push({ x: x, levels: levels });
            if (x === 0) requestPaint();
            else markDirty(Qt.rect(x, 0, columnWidth, height));
        }
        onPaint: {
            const ctx = getContext("2d");
            for (const column of columns) {
                if (column.x === 0) ctx.clearRect(0, 0, width, height);
                const rowHeight = height / column.levels.length;
                ctx.fillStyle = ink;
                for (let row = 0; row < column.levels.length; ++row) {
                    ctx.globalAlpha = column.levels[row];
                    ctx.fillRect(column.x, height - (row + 1) * rowHeight, columnWidth, rowHeight);
                }
            }
            columns = [];
        }
    }

    Component {
        id: spectrogramView
        // Two tiles pass across the view: one fills at the right edge while the other leaves on the left.
        Item {
            id: spectrogram
            clip: true
            readonly property real tileWidth: Math.max(3, Math.floor(width / 3) * 3)
            property int written: 0
            property bool even: true
            onTileWidthChanged: written = 0

            Connections {
                target: root
                function onMeasured() {
                    if (spectrogram.written >= spectrogram.tileWidth) {
                        spectrogram.written = 0;
                        spectrogram.even = !spectrogram.even;
                    }
                    (spectrogram.even ? evenTile : oddTile).put(spectrogram.written, root.measuredLevels);
                    spectrogram.written += 3;
                }
            }
            SpectrogramTile {
                id: evenTile
                width: spectrogram.tileWidth
                height: spectrogram.height
                x: spectrogram.width - spectrogram.written - (spectrogram.even ? 0 : width)
            }
            SpectrogramTile {
                id: oddTile
                width: spectrogram.tileWidth
                height: spectrogram.height
                x: spectrogram.width - spectrogram.written - (spectrogram.even ? width : 0)
            }
        }
    }

    Component {
        id: particlesView
        Canvas {
            id: particles
            readonly property color ink: DesktopTheme.color.accentText
            readonly property real time: root.elapsed
            onTimeChanged: requestPaint()
            onInkChanged: requestPaint()
            onWidthChanged: requestPaint()
            onHeightChanged: requestPaint()
            onPaint: {
                const ctx = getContext("2d");
                ctx.clearRect(0, 0, width, height);
                ctx.fillStyle = ink;
                const count = root.compact ? 18 : 42;
                for (let i = 0; i < count; ++i) {
                    const seed = i * 12.9898;
                    const speed = 0.012 + (i % 5) * 0.006;
                    const x = ((Math.sin(seed) * 0.5 + 0.5 + time * speed * (i % 2 === 0 ? 1 : -0.6)) % 1 + 1) % 1;
                    const y = ((Math.cos(seed * 1.37) * 0.5 + 0.5 + time * speed * 0.5) % 1 + 1) % 1;
                    ctx.globalAlpha = Math.min(1, 0.25 + (i % 5) * 0.1 + root.energy * 0.3);
                    ctx.beginPath();
                    ctx.arc(x * width, y * height, (1.5 + (i % 4) * 0.8) * (1 + 2 * root.bass), 0, Math.PI * 2);
                    ctx.fill();
                }
                ctx.globalAlpha = 1;
            }
        }
    }
}
