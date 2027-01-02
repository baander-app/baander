import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Typography

/** Multi-line text input with its own scroll view. Properties mirror DesktopTextField. Tab leaves it. */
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

    /** Ctrl+Enter, where Enter alone begins a new line. */
    signal submitted()

    implicitWidth: 260
    implicitHeight: column.implicitHeight
    activeFocusOnTab: true

    function focusInput() { area.forceActiveFocus() }
    function selectAll() { area.selectAll() }

    /** Moves the focus on as Tab does, which the text itself would take as a character. */
    function leave(forward) {
        const next = root.nextItemInFocusChain(forward)
        if (next) reveal.focusByTab(next, forward ? Qt.TabFocusReason : Qt.BacktabFocusReason)
    }

    FocusReveal { id: reveal }

    onActiveFocusChanged: {
        if (root.activeFocus && !area.activeFocus) area.forceActiveFocus();
    }

    DesktopAnnouncement {
        item: area
        text: root.errorText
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
                onTextChanged: Typography.noteInput(area.text)
                onPreeditTextChanged: Typography.noteInput(area.preeditText)
                wrapMode: TextEdit.Wrap
                selectByMouse: true
                Accessible.name: root.accessibleName || root.label || area.placeholderText
                Accessible.description: root.errorText
                leftPadding: 10
                rightPadding: 10
                topPadding: 8
                bottomPadding: 8
                Keys.onTabPressed: root.leave(true)
                Keys.onBacktabPressed: root.leave(false)

                Keys.onPressed: event => {
                    const submits = (event.key === Qt.Key_Return || event.key === Qt.Key_Enter) && (event.modifiers & ~Qt.KeypadModifier) === Qt.ControlModifier;
                    if (!submits) return textMenu.openByKey(event);
                    event.accepted = true;
                    if (!event.isAutoRepeat) root.submitted();
                }
                ContextMenu.menu: null
                ContextMenu.onRequested: position => textMenu.openAt(position)
                DesktopTextMenu {
                    id: textMenu
                    editor: area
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
