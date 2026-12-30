import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Speed, chapters and the sleep timer of a book or an episode, each a button with a panel above it. `collapsed` puts them
 * into one menu, for a bar without room for three. The buttons open something, so they are no switches to a screen
 * reader; their tooltips say what is chosen.
 */
Row {
    id: root
    /** The bar's DesktopPlaybackState, and what the client core says of `spoken`. */
    required property var playback
    required property var spoken
    property bool collapsed: false

    readonly property var chapters: root.spoken.chapters || []
    readonly property var sleep: root.spoken.sleep || null
    readonly property real rate: root.spoken.rate || 1
    readonly property alias panel: panel
    readonly property alias menu: menu

    readonly property string speedText: "Speed: " + Number(root.rate.toFixed(2)) + "×"
    readonly property string sleepText: {
        if (root.sleep === null) return "Sleep timer"
        if (root.sleep.minutes === null) return "Sleep timer: end of chapter"
        return "Sleep timer: " + root.sleep.minutesLeft + (root.sleep.minutesLeft === 1 ? " minute left" : " minutes left")
    }

    signal rateChosen(real rate)
    signal chapterChosen(int index)
    /** Minutes, 0 for none, and -1 for the end of the chapter. */
    signal sleepChosen(int minutes)
    signal musicRequested()

    spacing: 4

    component ToolButton: DesktopIconButton {
        id: button
        property string tool: ""
        objectName: "spokenTool-" + tool
        size: "icon"
        variant: "ghost"
        Accessible.expandable: true
        Accessible.expanded: panel.opened && panel.tool === button.tool
        onClicked: panel.toggle(button.tool, button)
    }

    ToolButton {
        tool: "speed"
        visible: !root.collapsed
        iconName: "speed"
        tooltip: root.speedText
        accessibleName: "Speed"
        twoState: false
        checked: root.rate !== 1
    }

    ToolButton {
        tool: "chapters"
        visible: !root.collapsed && root.chapters.length > 0
        iconName: "chapters"
        tooltip: "Chapters"
    }

    ToolButton {
        tool: "sleep"
        visible: !root.collapsed
        iconName: "sleep"
        tooltip: root.sleepText
        accessibleName: "Sleep timer"
        twoState: false
        checked: root.sleep !== null
    }

    DesktopIconButton {
        id: moreButton
        objectName: "spokenMore"
        visible: root.collapsed
        iconName: "more"
        tooltip: "More"
        size: "icon"
        variant: "ghost"
        twoState: false
        checked: root.rate !== 1 || root.sleep !== null
        Accessible.expandable: true
        Accessible.expanded: menu.opened
        onClicked: menu.opened ? menu.close() : menu.showAt(0, -menu.heightFor(menu.model) - 8)

        DesktopMenu {
            id: menu
            objectName: "spokenMenu"
            accessibleName: "More"
            model: [
                { id: "speed", label: root.speedText, icon: "speed" },
                ...(root.chapters.length > 0 ? [{ id: "chapters", label: "Chapters", icon: "chapters" }] : []),
                { id: "sleep", label: root.sleepText, icon: "sleep" },
                ...(root.spoken.canReturnToMusic === true
                    ? [{ separator: true }, { id: "music", label: "Back to music", icon: "list-music" }] : [])
            ]
            onTriggered: id => {
                if (id === "music") root.musicRequested()
                else Qt.callLater(() => panel.toggle(id, moreButton))
            }
        }
    }

    DesktopPopup {
        id: panel
        objectName: "spokenPanel"
        property string tool: ""
        property Item opener: null
        readonly property var titles: ({ speed: "Speed", chapters: "Chapters", sleep: "Sleep timer" })

        function toggle(tool, opener) {
            if (panel.opened && panel.tool === tool) return panel.close()
            panel.tool = tool
            panel.opener = opener
            // The content is there before the panel opens, which takes its height and its place from it.
            content.active = true
            const window = opener.Window.window
            const middle = opener.mapToItem(null, opener.width / 2, 0).x
            const left = Math.max(8, Math.min((window ? window.width : middle + panel.width) - panel.width - 8, middle - panel.width / 2))
            panel.x = root.mapFromItem(null, left, 0).x
            if (panel.opened) Qt.callLater(panel.focusFirst)
            else panel.open()
        }

        accessibleName: panel.titles[panel.tool] || ""
        width: DesktopTheme.scaled(panel.tool === "sleep" ? 240 : 340)
        y: -panel.height - 12
        padding: 12
        focus: true
        closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutsideParent
        onClosed: {
            content.active = false
            if (panel.opener) panel.opener.forceActiveFocus()
        }
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.xl
        }

        contentItem: Column {
            spacing: 8

            DesktopText {
                leftPadding: 8
                text: panel.titles[panel.tool] || ""
                Accessible.ignored: true
                typeRole: DesktopTheme.text.label
            }

            Loader {
                id: content
                width: parent.width
                active: false
                sourceComponent: panel.tool === "speed" ? speedPanel : panel.tool === "chapters" ? chaptersPanel : sleepPanel
            }
        }

        function firstControl() {
            const list = content.item && content.item.current ? content.item.current() : null
            return list || panel.firstStopIn(content)
        }
    }

    Component {
        id: speedPanel

        DesktopSpeedControl {
            width: parent ? parent.width : 0
            value: root.rate
            slowest: root.spoken.slowest || 0.5
            fastest: root.spoken.fastest || 3
            onChosen: rate => root.rateChosen(rate)
        }
    }

    Component {
        id: chaptersPanel

        ListView {
            id: list
            objectName: "spokenChapters"
            readonly property int playing: root.playback.chapterIndex

            function current() { return list.itemAtIndex(list.playing) }

            width: parent ? parent.width : 0
            height: Math.min(list.contentHeight, DesktopTheme.scaled(384), list.Window.height * 0.55)
            clip: true
            model: root.chapters
            boundsBehavior: Flickable.StopAtBounds
            highlightFollowsCurrentItem: false
            ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }
            // The list has its height only once its first rows are there.
            Component.onCompleted: Qt.callLater(() => list.positionViewAtIndex(list.playing, ListView.Center))
            Accessible.role: Accessible.List
            Accessible.name: "Chapters"

            delegate: DesktopListRow {
                required property int index
                required property var modelData
                objectName: "spokenChapter-" + index
                width: ListView.view.width
                title: modelData.name
                trailingText: root.playback.formatTime(modelData.start)
                selected: index === list.playing
                onClicked: {
                    root.chapterChosen(index)
                    panel.close()
                }
            }

            ArrowGroup {}
        }
    }

    Component {
        id: sleepPanel

        Column {
            id: choices
            readonly property int chosen: root.sleep === null ? 0 : root.sleep.minutes === null ? -1 : root.sleep.minutes

            function current() { return Array.from(choices.children).find(row => row.selected === true) || null }

            width: parent ? parent.width : 0
            Accessible.role: Accessible.List
            Accessible.name: "Sleep timer"

            Repeater {
                model: [0, ...(root.spoken.sleepMinutes || []), ...(root.chapters.length > 0 ? [-1] : [])]

                DesktopListRow {
                    required property int modelData
                    objectName: "spokenSleep-" + modelData
                    width: choices.width
                    title: modelData === 0 ? "Off" : modelData < 0 ? "End of chapter" : modelData + " minutes"
                    selected: modelData === choices.chosen
                    onClicked: {
                        root.sleepChosen(modelData)
                        panel.close()
                    }
                }
            }

            ArrowGroup {}
        }
    }
}
