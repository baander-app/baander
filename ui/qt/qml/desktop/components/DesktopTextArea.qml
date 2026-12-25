import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Typography

/** Multi-line text input with its own scroll view. Properties mirror DesktopTextField. */
FocusScope {
    id: root
    property alias text: area.text
    property alias placeholderText: area.placeholderText
    property string label: ""
    /** Names a field without a label where the placeholder does not. */
    property string accessibleName: ""
    property string errorText: ""
    property alias readOnly: area.readOnly
    property alias wrapMode: area.wrapMode
    readonly property alias area: area
    readonly property alias scrollView: scrollView
    readonly property var inputRules: Typography.inputRules(DesktopTheme.text.body)
    readonly property real inputLineHeight: Typography.inputLineHeight

    signal escapePressed()

    implicitWidth: 260
    implicitHeight: column.implicitHeight
    activeFocusOnTab: true

    function focusInput() { area.forceActiveFocus() }
    function selectAll() { area.selectAll() }

    onErrorTextChanged: if (root.errorText.length > 0) area.Accessible.announce(root.errorText, Accessible.Assertive)
    onActiveFocusChanged: {
        if (root.activeFocus && !area.activeFocus) area.forceActiveFocus();
    }

    Column {
        id: column
        width: parent.width
        spacing: 4

        DesktopText {
            visible: root.label.length > 0
            width: parent.width
            text: root.label
            Accessible.ignored: true
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        ScrollView {
            id: scrollView
            width: parent.width
            height: 96
            clip: true
            ScrollBar.horizontal.policy: ScrollBar.AlwaysOff

            // Qt Quick TextEdit has no lineHeight property. The shared input rule sets
            // zero tracking and exposes line-height 2 for control sizing and tests.
            TextArea {
                id: area
                activeFocusOnTab: false
                color: DesktopTheme.color.foreground
                placeholderTextColor: DesktopTheme.color.mutedForeground
                selectionColor: DesktopTheme.color.primary
                selectedTextColor: DesktopTheme.color.primaryForeground
                font: Typography.inputFont(DesktopTheme.text.body, DesktopTheme.font)
                wrapMode: TextEdit.Wrap
                selectByMouse: true
                Accessible.name: root.accessibleName || root.label || area.placeholderText
                Accessible.description: root.errorText
                leftPadding: 10
                rightPadding: 10
                topPadding: 8
                bottomPadding: 8
                Keys.onEscapePressed: function(event) {
                    root.escapePressed()
                    event.accepted = true
                }
                background: Rectangle {
                    radius: DesktopTheme.radius.md
                    color: "transparent"
                    border.width: 1
                    border.color: root.errorText.length > 0 ? DesktopTheme.color.destructive
                        : (area.activeFocus ? DesktopTheme.color.ring : DesktopTheme.color.inputBoundary)
                }
            }
        }

        DesktopText {
            visible: root.errorText.length > 0
            width: parent.width
            text: root.errorText
            Accessible.ignored: true
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }
}
