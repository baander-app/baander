import QtQuick
import Baander.Theme

/** Play, or for a title that was begun Resume and Start over with the place where it goes on. One that cannot play says why. */
FocusScope {
    id: root
    /** There is a video. */
    property bool playable: true
    /** Why it cannot play on this server. */
    property string refusal: ""
    /** Where it goes on, as `47:10`, empty for one that was not begun. */
    property string positionText: ""
    /** Which episode it is, on the page of its series. */
    property string label: ""

    readonly property bool resumes: root.positionText.length > 0
    readonly property bool canPlay: root.playable && root.refusal.length === 0
    readonly property alias primaryButton: primaryButton
    readonly property alias startOverButton: startOverButton
    readonly property alias positionLabel: positionLabel
    readonly property alias refusalLabel: refusalLabel

    signal played(bool fromStart)

    implicitHeight: content.height
    height: implicitHeight

    /** False when there is nothing to press. */
    function focusInitial(): bool {
        if (root.canPlay) primaryButton.forceActiveFocus();
        return root.canPlay;
    }

    Column {
        id: content
        width: root.width
        spacing: Theme.space.sm

        Flow {
            width: parent.width
            spacing: 24
            visible: root.canPlay

            FocusButton {
                id: primaryButton
                objectName: "playButton"
                width: Math.min(implicitWidth, root.width)
                text: [root.resumes ? "Resume" : "Play", root.label].filter(part => part.length > 0).join(" ")
                icon: "play"
                variant: "primary"
                onActivated: root.played(false)
            }

            FocusButton {
                id: startOverButton
                objectName: "startOverButton"
                visible: root.resumes
                width: Math.min(implicitWidth, root.width)
                text: "Start over"
                onActivated: root.played(true)
            }
        }

        TypeText {
            id: positionLabel
            objectName: "resumePosition"
            width: parent.width
            visible: root.canPlay && root.resumes
            text: "Resume at " + root.positionText
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
        }

        TypeText {
            id: refusalLabel
            objectName: "playRefusal"
            width: parent.width
            visible: root.refusal.length > 0
            text: root.refusal
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
            wrapMode: Text.Wrap
        }
    }

    Keys.onPressed: function(event) {
        // A narrow page has the second button below the first.
        const isBeside = startOverButton.y === primaryButton.y;
        if (event.key === (isBeside ? Qt.Key_Right : Qt.Key_Down) && primaryButton.activeFocus && startOverButton.visible) startOverButton.forceActiveFocus();
        else if (event.key === (isBeside ? Qt.Key_Left : Qt.Key_Up) && startOverButton.activeFocus) primaryButton.forceActiveFocus();
        else return;
        event.accepted = true;
    }
}
