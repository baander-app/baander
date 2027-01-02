import QtQuick
import Baander.Desktop.Components

/** A button in the upper bar of a reader: a word where the bar has room for it, and an icon otherwise. */
DesktopIconButton {
    id: root
    /** What a press does, in full. */
    property string action: ""
    /** A part of that for the place of the icon. */
    property string word: ""
    property string icon: ""
    property bool showsWord: false

    iconOnly: !root.showsWord
    iconName: root.showsWord ? "" : root.icon
    text: root.showsWord ? root.word : root.action
    // It would only repeat the word.
    tooltip: root.showsWord && root.word === root.action && root.shortcut.length === 0 ? "" : root.action
    variant: "ghost"
    Accessible.name: root.action
    Accessible.description: root.shortcut
}
