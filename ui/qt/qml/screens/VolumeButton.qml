import QtQuick
import Baander.Theme
import Baander.Components

/** Mutes what plays and turns its volume with the wheel, for a mouse and a keyboard. A remote has its own keys, for which the page calls change(). */
FocusButton {
    id: root
    /** The MusicEngine. */
    property var engine: null

    readonly property real volume: root.engine ? Math.max(0, Math.min(1, Number(root.engine.volume) || 0)) : 0
    readonly property bool muted: root.engine !== null && root.engine.muted === true
    readonly property string valueText: root.muted ? "Sound off" : "Volume " + Math.round(root.volume * 100) + "%"
    /** The volume has just changed, so the page shows its value for a moment. */
    readonly property bool showsValue: rests.running

    function change(by: real) {
        if (!root.engine) return;
        if (root.muted) root.engine.toggleMute();
        root.engine.setVolume(Math.max(0, Math.min(1, root.volume + by)));
        rests.restart();
    }

    iconOnly: true
    width: Theme.row.listHeight
    visible: root.engine !== null
    text: "Mute"
    icon: root.muted || root.volume === 0 ? "mute" : "volume"
    checked: root.muted
    Accessible.description: root.valueText
    onActivated: {
        root.engine.toggleMute();
        rests.restart();
    }

    WheelHandler {
        onWheel: event => root.change(event.angleDelta.y > 0 ? 0.05 : -0.05)
    }

    Timer {
        id: rests
        interval: 1500
    }
}
