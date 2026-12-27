import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * The playback destination button and its menu. `session` is the controller's `playbackSession`:
 * the menu lists where the account can play, takes playback back, and settles playback whose end
 * another device has not confirmed. The menu opens above the button, or below it without room.
 * With `offersEqualizer` its last entry leads to the equalizer.
 */
DesktopIconButton {
    id: root
    property var session: null
    property bool offersEqualizer: false

    readonly property bool connected: root.session !== null && root.session.connected === true
    readonly property bool uncertain: root.session !== null && root.session.transferState === "uncertain"
    readonly property bool moving: root.session !== null && root.session.transferState.length > 0 && !root.uncertain
    readonly property bool unconfirmed: root.session !== null && root.session.unconfirmed === true
    readonly property bool overridable: root.session !== null && root.session.overridable === true
    readonly property string refusal: root.session !== null ? root.session.message : ""
    /** A destination can be chosen: nothing is on its way and no other device's state is open. */
    readonly property bool choosable: root.connected && !root.session.busy && !root.uncertain && !root.unconfirmed
    readonly property var destinations: root.session !== null ? root.session.destinations : []
    readonly property string overrideConsequence:
        "Play here anyway ends its hold; if it is still playing, it continues until it reconnects."

    property alias menu: menu
    property alias entries: entries

    // The menu closes once the server has let the other device go; a refusal is shown in it.
    property bool overriding: false

    signal equalizerRequested()

    iconName: root.moving ? "" : (root.uncertain || root.unconfirmed || root.refusal.length > 0 ? "warning" : "monitor")
    accessibleName: "Playback destination"
    tooltip: {
        if (root.unconfirmed) return "Previous playback is unconfirmed.";
        if (root.uncertain) return "Playback at the destination is uncertain.";
        if (root.moving) return "Transferring playback…";
        if (root.refusal.length > 0) return root.refusal;
        return root.session !== null && root.session.remote ? "Playing on " + root.session.activeName
                                                            : "Choose playback destination";
    }
    onClicked: menu.opened ? menu.close() : menu.show()

    function destinationLabel(destination) {
        return (destination.local ? "This computer" : destination.name)
            + (destination.active ? " — Active" : "")
            + (destination.compatible ? "" : " — Media not supported");
    }

    Connections {
        target: root.session
        ignoreUnknownSignals: true
        function onChanged() {
            if (!root.overriding || root.session.busy) return;
            root.overriding = false;
            if (root.refusal.length === 0) menu.close();
        }
    }

    DesktopSpinner {
        objectName: "playbackDestinationTransferring"
        anchors.centerIn: parent
        width: 14
        height: 14
        trackColor: DesktopTheme.color.mutedForeground
        visible: root.moving
    }

    component Status: DesktopErrorText {
        x: 10
        width: entries.width - 20
        topPadding: 4
        bottomPadding: 4
        typeRole: DesktopTheme.text.caption
        failed: false
    }

    component Entry: DesktopButton {
        width: entries.width
        variant: "ghost"
        size: "sm"
        alignment: Text.AlignLeft
    }

    DesktopPopup {
        id: menu
        accessibleName: "Playback destination"
        accessibleRole: Accessible.PopupMenu
        objectName: "playbackDestinationMenu"
        width: 300
        padding: 4
        focus: true
        x: root.width - width
        closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutsideParent
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.sm
        }

        function show() {
            const above = root.mapToItem(null, 0, 0).y;
            menu.y = Qt.binding(() => above > menu.height + 8 ? -menu.height - 4 : root.height + 4);
            menu.open();
        }

        onOpened: Qt.callLater(() => menuFocus.forceActiveFocus())

        contentItem: FocusScope {
            id: menuFocus
            focus: true
            implicitHeight: entries.implicitHeight

            function move(step) {
                const choices = entries.children.filter(item => item.visible && item.enabled && typeof item.activate === "function");
                const current = choices.findIndex(item => item.activeFocus);
                const next = current < 0 ? (step > 0 ? 0 : choices.length - 1) : current + step;
                if (next >= 0 && next < choices.length) choices[next].forceActiveFocus(Qt.TabFocusReason);
            }

            Keys.onPressed: event => {
                if (event.key === Qt.Key_Down) menuFocus.move(1);
                else if (event.key === Qt.Key_Up) menuFocus.move(-1);
                // The page behind the menu has keys of its own, such as Space in the video player.
                event.accepted = event.key !== Qt.Key_Escape && event.key !== Qt.Key_Tab && event.key !== Qt.Key_Backtab;
            }

            Column {
                id: entries
                width: parent.width
                spacing: 2

                DesktopText {
                    x: 10
                    topPadding: 4
                    bottomPadding: 4
                    text: "Playback destination"
                    typeRole: DesktopTheme.text.label
                }

                Repeater {
                    model: root.destinations
                    Entry {
                        required property var modelData
                        objectName: "playbackDestination-" + modelData.name
                        text: root.destinationLabel(modelData)
                        enabled: root.choosable && !modelData.active && modelData.compatible
                        onClicked: {
                            root.session.transferTo(modelData.incarnationId);
                            menu.close();
                        }
                    }
                }

                Entry {
                    visible: root.destinations.length === 0
                    text: "This computer — Connecting…"
                    enabled: false
                }

                Entry {
                    objectName: "playbackDestinationReturn"
                    visible: root.session !== null && root.session.remote && !root.unconfirmed
                    text: "Return playback to this computer"
                    enabled: root.choosable
                    onClicked: {
                        root.session.playHere();
                        menu.close();
                    }
                }

                Status {
                    visible: root.session !== null && root.session.remote && !root.unconfirmed
                    text: "Sound processing and volume depend on the destination. This computer's equalizer does not apply there."
                }

                Entry {
                    objectName: "playbackDestinationResume"
                    visible: root.session !== null && root.session.resumable
                    text: "Continue the last playback here"
                    enabled: root.choosable
                    onClicked: {
                        root.session.playHere();
                        menu.close();
                    }
                }

                Status {
                    objectName: "playbackDestinationHold"
                    visible: root.uncertain || root.unconfirmed
                    text: {
                        if (root.uncertain) {
                            return "The destination has not confirmed it stopped. Playback here remains paused until it is safe to resume."
                                + (root.overridable ? " It is unavailable. " + root.overrideConsequence : "");
                        }
                        const name = root.session !== null ? root.session.activeName : "";
                        return (name.length > 0 ? name : "The previous destination")
                            + " is unavailable and has not confirmed that it stopped."
                            + (root.overridable ? " " + root.overrideConsequence : "");
                    }
                }

                Entry {
                    objectName: "playbackDestinationCheck"
                    visible: root.uncertain
                    text: "Check destination stopped"
                    enabled: root.connected && !root.session.busy
                    onClicked: root.session.checkDestination()
                }

                Entry {
                    objectName: "playbackDestinationOverride"
                    visible: root.overridable
                    text: "Play here anyway"
                    enabled: root.connected && !root.session.busy
                    onClicked: {
                        root.overriding = true;
                        root.session.playHereAnyway();
                    }
                }

                Status {
                    visible: root.session !== null && !root.connected
                    text: "Connection lost. Remote playback may still be active."
                }

                Status {
                    objectName: "playbackDestinationRecovery"
                    visible: text.length > 0
                    text: root.session !== null ? root.session.recoveryMessage : ""
                }

                Entry {
                    objectName: "playbackDestinationRetry"
                    visible: root.session !== null && root.session.recoveryRetryable
                    text: "Retry local recovery"
                    onClicked: root.session.retryRecovery()
                }

                Status {
                    objectName: "playbackDestinationMessage"
                    failed: true
                    text: root.refusal
                }

                Item {
                    objectName: "playbackDestinationSeparator"
                    visible: root.offersEqualizer
                    width: entries.width
                    height: 9

                    Rectangle {
                        anchors.verticalCenter: parent.verticalCenter
                        x: 6
                        width: parent.width - 12
                        height: 1
                        color: DesktopTheme.color.border
                    }
                }

                Entry {
                    objectName: "playbackDestinationEqualizer"
                    visible: root.offersEqualizer
                    text: "Equalizer"
                    onClicked: {
                        menu.close();
                        root.equalizerRequested();
                    }
                }
            }
        }
    }
}
