import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Theme mood and accent color picker. Choices apply immediately to the generated DesktopTheme
 * palette, then persist to the user preference APIs. A switch lets the theme follow the system on this device.
 */
Column {
    id: root

    property var store: null
    readonly property var appearance: root.store ? root.store.appearance : null
    readonly property bool followsSystem: root.appearance !== null && root.appearance.followsSystem
    property string selectedMood: "dark"
    property string selectedAccent: "violet"
    property string localError: ""
    property bool syncing: false

    readonly property bool busy: root.store ? root.store.themeLoading : false
    readonly property string loadError: root.store ? root.store.themeError : ""

    readonly property alias moodRepeater: moodRepeater
    readonly property alias accentRepeater: accentRepeater
    readonly property alias errorLabel: errorLabel
    readonly property alias retryButton: retryButton

    signal moodSelected(string mood)
    signal accentSelected(string color)

    spacing: 12

    function sync() {
        root.syncing = true
        root.selectedMood = root.store ? root.store.themeMood : DesktopTheme.mood
        root.selectedAccent = root.store ? root.store.accentColor : DesktopTheme.accentName
        root.syncing = false
    }

    function selectMood(mood) {
        root.localError = ""
        root.selectedMood = mood
        if (root.store) {
            root.store.setMood(mood, function(ok, message) {
                if (!ok) root.localError = message
            })
        } else {
            DesktopTheme.applyMood(mood)
        }
        root.moodSelected(mood)
    }

    function selectAccent(color) {
        root.localError = ""
        root.selectedAccent = color
        if (root.store) {
            root.store.setAccent(color, function(ok, message) {
                if (!ok) root.localError = message
            })
        } else {
            DesktopTheme.applyAccent(color)
        }
        root.accentSelected(color)
    }

    function retry() {
        root.localError = ""
        if (root.store) root.store.loadTheme()
    }

    Connections {
        target: root.store
        ignoreUnknownSignals: true
        function onThemeChanged() {
            if (!root.syncing) root.sync()
        }
    }

    Component.onCompleted: root.sync()

    // Theme mood card
    Rectangle {
        width: root.width
        implicitHeight: moodColumn.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: moodColumn
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 10

            DesktopText {
                width: parent.width
                text: "Theme"
                heading: true
                typeRole: DesktopTheme.text.body
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Choose the color palette for the interface"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Flow {
                width: parent.width
                spacing: 8

                ArrowGroup {}

                Repeater {
                    id: moodRepeater
                    model: DesktopTheme.moodOptions

                    delegate: Rectangle {
                        readonly property var option: modelData
                        readonly property bool active: String(option.value)
                            === (root.followsSystem ? root.appearance.mood : root.selectedMood)
                        objectName: "settingsMood-" + String(option.value)
                        width: 116
                        height: DesktopTheme.scaled(80)
                        radius: DesktopTheme.radius.md
                        color: active ? DesktopTheme.color.muted : "transparent"
                        border.width: 1
                        border.color: active ? DesktopTheme.color.ring : DesktopTheme.color.inputBoundary

                        function choose() {
                            root.selectMood(String(option.value))
                        }

                        activeFocusOnTab: true

                        Accessible.role: Accessible.RadioButton
                        Accessible.name: String(option.label)
                        Accessible.checkable: true
                        Accessible.checked: active
                        Accessible.onPressAction: choose()
                        Accessible.onToggleAction: choose()

                        Keys.onPressed: event => {
                            if (!DesktopKeys.presses(event)) return
                            choose()
                            event.accepted = true
                        }

                        DesktopFocusRing { controlRadius: parent.radius }

                        Column {
                            anchors.fill: parent
                            anchors.margins: 8
                            spacing: 4

                            Rectangle {
                                width: parent.width
                                height: 28
                                radius: DesktopTheme.radius.md
                                color: String(option.background)
                                border.color: DesktopTheme.color.border
                                border.width: 1

                                Rectangle {
                                    width: parent.width * 0.5
                                    height: parent.height
                                    radius: DesktopTheme.radius.md
                                    color: String(option.card)
                                }
                            }

                            DesktopText {
                                width: parent.width
                                text: String(option.label)
                                typeRole: DesktopTheme.text.caption
                                fontWeight: 500
                                color: DesktopTheme.color.foreground
                                horizontalAlignment: Text.AlignHCenter
                            }
                        }

                        MouseArea {
                            anchors.fill: parent
                            hoverEnabled: true
                            cursorShape: Qt.PointingHandCursor
                            onClicked: choose()
                        }
                    }
                }
            }
        }
    }

    SettingsDesktopAppSection.Setting {
        name: "settingsFollowSystem"
        visible: root.appearance !== null
        title: "Follow the system"
        description: "Dark while the system is dark, and a light theme while the system is light. Choosing a theme above turns this off. It applies to this device."
        on: root.followsSystem
        save: value => root.appearance.setFollowsSystem(value)
    }

    // Accent color card
    Rectangle {
        width: root.width
        implicitHeight: accentColumn.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: accentColumn
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 10

            DesktopText {
                width: parent.width
                text: "Accent Color"
                heading: true
                typeRole: DesktopTheme.text.body
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Choose the primary accent color"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Flow {
                width: parent.width
                spacing: 8

                ArrowGroup {}

                Repeater {
                    id: accentRepeater
                    model: DesktopTheme.accentOptions

                    delegate: Rectangle {
                        readonly property var option: modelData
                        readonly property bool active: root.selectedAccent === String(option.value)
                        objectName: "settingsAccent-" + String(option.value)
                        width: 32
                        height: 32
                        radius: 16
                        color: String(option.hex)
                        border.width: active ? 2 : 0
                        border.color: DesktopTheme.color.foreground

                        function choose() {
                            root.selectAccent(String(option.value))
                        }

                        activeFocusOnTab: true

                        Accessible.role: Accessible.RadioButton
                        Accessible.name: String(option.label)
                        Accessible.checkable: true
                        Accessible.checked: active
                        Accessible.onPressAction: choose()
                        Accessible.onToggleAction: choose()

                        Keys.onPressed: event => {
                            if (!DesktopKeys.presses(event)) return
                            choose()
                            event.accepted = true
                        }

                        DesktopFocusRing { controlRadius: parent.radius }

                        MouseArea {
                            anchors.fill: parent
                            hoverEnabled: true
                            cursorShape: Qt.PointingHandCursor
                            onClicked: choose()
                        }
                    }
                }
            }

            DesktopText {
                width: parent.width
                text: "Selected accent: " + root.selectedAccent
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }
        }
    }

    RowLayout {
        width: root.width
        visible: root.localError.length > 0 || root.loadError.length > 0 || root.busy
        spacing: 8

        DesktopErrorText {
            id: errorLabel
            objectName: "settingsAppearanceError"
            Layout.fillWidth: true
            Layout.minimumWidth: 0
            text: root.busy ? "Loading appearance…"
                : (root.localError.length > 0 ? root.localError
                    : (root.loadError.length > 0 ? root.loadError : ""))
            typeRole: DesktopTheme.text.caption
            failed: root.localError.length > 0 || root.loadError.length > 0
        }

        DesktopButton {
            id: retryButton
            objectName: "settingsAppearanceRetry"
            Layout.alignment: Qt.AlignTop
            visible: root.loadError.length > 0 && !root.busy
            text: "Retry"
            variant: "ghost"
            size: "sm"
            onClicked: root.retry()
        }
    }
}
