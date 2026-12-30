import QtQuick
import QtQuick.Dialogs
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The form that chooses a cover: the picture, which is the present cover at first, and a button for another one. */
Column {
    id: root
    /** The address of the present cover, or empty. */
    property string coverSource: ""
    property string iconName: ""
    /** The chosen file, or empty. */
    property url picture: ""
    readonly property alias preview: preview
    readonly property alias chooseButton: chooseButton
    readonly property alias fileDialog: fileDialog

    signal chosen(url file)

    spacing: 16

    DesktopArtwork {
        id: preview
        anchors.horizontalCenter: parent.horizontalCenter
        width: 224
        height: 224
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.muted
        source: root.picture.toString() || root.coverSource
        whole: true
        iconName: root.iconName
        iconSize: 64
    }

    DesktopButton {
        id: chooseButton
        objectName: "coverChoose"
        anchors.horizontalCenter: parent.horizontalCenter
        text: root.picture.toString().length > 0 ? "Choose another picture" : "Choose picture"
        variant: "outline"
        onClicked: fileDialog.open()
    }

    CorrectionHint {
        width: parent.width
        horizontalAlignment: Text.AlignHCenter
        text: "A JPEG, PNG or WebP picture of at most 10 MB."
    }

    FileDialog {
        id: fileDialog
        title: "Choose cover"
        nameFilters: ["Images (*.jpg *.jpeg *.png *.webp)"]
        onAccepted: root.chosen(selectedFile)
    }
}
