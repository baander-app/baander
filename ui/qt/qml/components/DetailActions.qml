import QtQuick
import Baander.Theme

/** The buttons of a page about one item: the way back, a second action and the first one, which has the focus when the page opens. */
Row {
    id: root
    property string primaryActionText: "Play"
    property bool showSecondaryAction: true
    property string secondaryActionText: "Shuffle"
    property bool showBack: true
    /** Keeps the three buttons in one line where a page is narrow. */
    property bool narrow: false

    readonly property int buttonPadding: root.narrow ? Theme.space.sm : Theme.space.md
    readonly property alias backButton: backButton
    readonly property alias primaryButton: primaryButton
    readonly property alias secondaryButton: secondaryButton

    signal backRequested()
    signal primaryActionTriggered()
    signal secondaryActionTriggered()

    spacing: Theme.space.md

    function focusInitial() {
        if (primaryButton.visible) primaryButton.forceActiveFocus();
        else if (backButton.visible) backButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

    FocusButton {
        id: backButton
        visible: root.showBack
        text: "Back"
        horizontalPadding: root.buttonPadding
        variant: "ghost"
        onActivated: root.backRequested()
    }

    FocusButton {
        id: secondaryButton
        visible: root.showSecondaryAction
        text: root.secondaryActionText
        horizontalPadding: root.buttonPadding
        variant: "secondary"
        onActivated: root.secondaryActionTriggered()
    }

    FocusButton {
        id: primaryButton
        text: root.primaryActionText
        horizontalPadding: root.buttonPadding
        variant: "primary"
        onActivated: root.primaryActionTriggered()
    }
}
