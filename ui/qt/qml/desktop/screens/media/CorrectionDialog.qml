import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The dialog of a correction: what it does, a `form`, and the button that saves. It stays open until its owner closes it,
 * so that a refusal of the server stands beside what was entered. A second step of the owner changes the words and the
 * form; without a control in it, the button that leads back has the focus. `asideText` names a button at the other end of the
 * others, behind them for the Tab key, which does something else with the thing that the form is about.
 */
DesktopPopup {
    id: root
    accessibleName: root.title
    property string title: ""
    property string text: ""
    property string saveText: ""
    property string cancelText: "Cancel"
    property string savingText: "Saving…"
    property string asideText: ""
    property bool ready: false
    property bool saving: false
    property string refusal: ""
    property Component form: null
    /** Nothing darkens what is behind it. */
    property bool leavesPages: false
    /** The form has two columns. */
    property bool wide: false
    /** How high a list in the form may be, so that the buttons stay in sight in a low window. */
    readonly property real listRoom: Math.max(DesktopTheme.scaled(96), (parent ? parent.height : 0) - DesktopTheme.scaled(360))

    readonly property alias formItem: formLoader.item
    readonly property alias saveButton: saveButton
    readonly property alias cancelButton: cancelButton
    readonly property alias asideButton: asideButton
    readonly property alias refusalText: refusalText
    readonly property alias bodyText: bodyText

    signal saveRequested()
    signal cancelRequested()
    signal asideRequested()

    parent: Overlay.overlay
    width: parent ? Math.min(root.wide ? 640 : 480, parent.width - 48) : 480
    height: Math.min(body.implicitHeight + topPadding + bottomPadding, parent ? Math.max(120, parent.height - 48) : Infinity)
    x: parent ? Math.round((parent.width - width) / 2) : 0
    y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
    padding: 20
    modal: true
    dim: !root.leavesPages
    focus: true
    closePolicy: root.saving ? Popup.NoAutoClose : Popup.CloseOnEscape
    background: Rectangle {
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.xl
    }

    function save() { if (root.ready && !root.saving) root.saveRequested(); }

    function firstControl() { return root.firstStopIn(formLoader) || cancelButton; }

    /**
     * For a form that came after the dialog had opened, which has given the focus to its button by then. The form is
     * complete a turn later, and who has moved on until then keeps the focus.
     */
    function focusForm() { Qt.callLater(() => { if (root.opened && cancelButton.activeFocus) root.focusFirst(); }); }

    // The form goes with the dialog, and its place would keep the focus from the next one.
    onAboutToHide: formLoader.focus = false

    contentItem: Flickable {
        id: flick
        contentWidth: width
        contentHeight: body.implicitHeight
        // The focus ring of the buttons lies outside them.
        clip: contentHeight > height
        boundsBehavior: Flickable.StopAtBounds
        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

        // Buttons and text areas keep the key; a text field passes it on.
        Keys.onReturnPressed: event => {
            event.accepted = !event.isAutoRepeat;
            if (event.accepted) root.save();
        }

        FocusReveal {
            view: flick
            margin: DesktopTheme.focus.ringOffset + DesktopTheme.focus.ringWidth
        }

        Column {
            id: body
            width: flick.width
            spacing: 16

            Column {
                width: parent.width
                spacing: 8

                DesktopText {
                    width: parent.width
                    text: root.title
                    heading: true
                    typeRole: DesktopTheme.text.title
                    fit: "wrap"
                }

                DesktopText {
                    id: bodyText
                    width: parent.width
                    visible: text.length > 0
                    text: root.text
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    fit: "wrap"
                }
            }

            Loader {
                id: formLoader
                width: parent.width
                active: root.visible && root.form !== null
                visible: active
                sourceComponent: root.form
            }

            DesktopErrorText {
                id: refusalText
                width: parent.width
                text: root.refusal
            }

            Item {
                id: actions
                readonly property bool inOneRow: !asideButton.visible || asideButton.width + 16 + closing.width <= width
                width: parent.width
                height: closing.height + (actions.inOneRow ? 0 : asideButton.height + 8)

                Row {
                    id: closing
                    anchors.right: parent.right
                    spacing: 8

                    DesktopButton {
                        id: cancelButton
                        text: root.cancelText
                        variant: "ghost"
                        enabled: !root.saving
                        onClicked: root.cancelRequested()
                    }

                    DesktopButton {
                        id: saveButton
                        text: root.saving ? root.savingText : root.saveText
                        variant: "primary"
                        enabled: !root.saving && root.ready
                        onClicked: root.save()
                    }
                }

                DesktopButton {
                    id: asideButton
                    y: actions.inOneRow ? 0 : closing.height + 8
                    visible: root.asideText.length > 0
                    text: root.asideText
                    variant: "ghost"
                    enabled: !root.saving
                    onClicked: root.asideRequested()
                }
            }
        }
    }
}
