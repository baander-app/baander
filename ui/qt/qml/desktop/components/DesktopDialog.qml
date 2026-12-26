import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * Modal dialog. Properties `title`, `message`, `confirmText`, `cancelText`, `showCancel`,
 * `danger`, `contentComponent`; signals `accepted()` and `rejected()`. Call `accept()` or
 * `reject()` from custom content; Escape rejects, and so does a click outside a dialog without
 * input of its own, which `holdsInput` tells. The first control of the content has the focus. Return in a text field accepts, unless
 * `returnAccepts` is false. `alternativeText` adds a second way to go on, which emits `alternativeChosen()`.
 */
DesktopPopup {
    id: root
    accessibleName: root.title
    property string title: ""
    property string message: ""
    property string confirmText: "OK"
    property string cancelText: "Cancel"
    property string alternativeText: ""
    property bool showCancel: true
    property bool danger: false
    property Component contentComponent: null
    property bool returnAccepts: true
    /** False for content that nobody fills in, such as the error of a refused deletion. */
    property bool holdsInput: root.contentComponent !== null
    property bool decisionMade: false

    readonly property alias confirmButton: confirmButton
    readonly property alias cancelButton: cancelButton
    readonly property alias alternativeButton: alternativeButton
    readonly property alias bodyColumn: bodyColumn

    signal accepted()
    signal rejected()
    signal alternativeChosen()

    modal: true
    focus: true
    padding: 20
    closePolicy: root.holdsInput ? Popup.CloseOnEscape : Popup.CloseOnEscape | Popup.CloseOnPressOutside
    width: parent && parent.width > 0 ? Math.min(480, Math.max(0, parent.width - 48)) : 480
    height: Math.min(bodyColumn.implicitHeight + topPadding + bottomPadding, maxDialogHeight())
    x: parent ? Math.round((parent.width - width) / 2) : 0
    y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
    background: Rectangle {
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.xl
    }

    function accept() { root.decide(root.accepted) }
    function reject() { root.decide(root.rejected) }
    function chooseAlternative() { root.decide(root.alternativeChosen) }

    function decide(decision) {
        if (root.decisionMade) return
        root.decisionMade = true
        root.close()
        decision()
    }

    function firstControl() {
        const inContent = root.firstStopIn(extraLoader)
        // A field that only shows something, such as a new secret, would be read out.
        if (inContent && inContent.readOnly !== true && (!root.danger || typeof inContent.focusInput === "function")) return inContent
        const button = root.danger && root.showCancel ? cancelButton : confirmButton
        return button.visible && button.enabled ? button : root.firstStopIn(root.contentItem)
    }

    function acceptFromField(event) {
        event.accepted = root.returnAccepts && confirmButton.visible && confirmButton.enabled
            && !event.isAutoRepeat && DesktopKeys.holds(extraLoader, bodyFlick.Window.activeFocusItem)
        if (event.accepted) root.accept()
    }

    function maxDialogHeight() {
        const available = root.parent && root.parent.height > 0
            ? root.parent.height - 48 : bodyColumn.implicitHeight + root.topPadding + root.bottomPadding;
        return Math.max(120, available);
    }

    contentItem: Flickable {
        id: bodyFlick
        width: root.width - root.leftPadding - root.rightPadding
        height: Math.max(0, root.height - root.topPadding - root.bottomPadding)
        contentWidth: width
        contentHeight: bodyColumn.implicitHeight
        // The focus ring of the buttons lies outside them.
        clip: contentHeight > height
        boundsBehavior: Flickable.StopAtBounds
        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }
        // Buttons and text areas keep the key; a text field passes it on.
        Keys.onReturnPressed: event => root.acceptFromField(event)
        Keys.onEnterPressed: event => root.acceptFromField(event)

        FocusReveal {
            view: bodyFlick
            margin: DesktopTheme.focus.ringOffset + DesktopTheme.focus.ringWidth
        }

        Column {
            id: bodyColumn
            spacing: 14
            width: bodyFlick.width

            DesktopText {
                width: parent.width
                visible: root.title.length > 0
                text: root.title
                heading: true
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.popoverForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                visible: root.message.length > 0
                text: root.message
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Loader {
                id: extraLoader
                width: parent.width
                active: root.contentComponent !== null
                sourceComponent: root.contentComponent
            }

            Row {
                anchors.right: parent.right
                spacing: 8

                DesktopButton {
                    id: cancelButton
                    objectName: "dialogCancelButton"
                    visible: root.showCancel
                    text: root.cancelText
                    variant: "ghost"
                    onClicked: root.reject()
                }

                DesktopButton {
                    id: alternativeButton
                    objectName: "dialogAlternativeButton"
                    visible: root.alternativeText.length > 0
                    text: root.alternativeText
                    variant: "secondary"
                    onClicked: root.chooseAlternative()
                }

                DesktopButton {
                    id: confirmButton
                    objectName: "dialogConfirmButton"
                    text: root.confirmText
                    variant: root.danger ? "destructive" : "primary"
                    onClicked: root.accept()
                }
            }
        }
    }

    onAboutToShow: decisionMade = false
    onClosed: {
        if (!decisionMade) {
            decisionMade = true
            root.rejected()
        }
    }
}
