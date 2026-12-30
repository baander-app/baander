import QtQuick
import Baander.Theme
import Baander.Components

/** What belongs to the member who listens, and below it what belongs to the TV. */
FocusScope {
    id: root
    objectName: "settingsScreen"

    property string memberName: ""
    property bool hasPin: false
    property string serverBaseUrl: ""
    property bool refreshRateMatching: true
    /** `small`, `normal` or `large`. */
    property string size: "normal"
    /** Why the last thing that somebody asked for has not happened. */
    property string problem: ""

    readonly property var rows: [pinRow, signOutRow, serverRow, sizeRow, refreshRateRow, desktopRow, detailsRow]

    readonly property alias headingText: headingLabel
    readonly property alias problemText: problemLabel
    readonly property alias pinRow: pinRow
    readonly property alias signOutRow: signOutRow
    readonly property alias serverRow: serverRow
    readonly property alias sizeRow: sizeRow
    readonly property alias refreshRateRow: refreshRateRow
    readonly property alias desktopRow: desktopRow
    readonly property alias detailsRow: detailsRow

    signal pinRequested()
    signal signOutRequested()
    signal serverRequested()
    signal sizeChangeRequested()
    signal refreshRateMatchingToggled(bool enabled)
    signal switchToDesktopRequested()
    signal detailsRequested()

    /** The scope gives the focus to the row that had it last. */
    function focusInitial() {
        (root.rows.some(row => row.focus) ? root : pinRow).forceActiveFocus();
    }

    Column {
        x: Theme.space.md
        width: Math.min(1400, root.width - Theme.space.md)

        TypeText {
            id: headingLabel
            objectName: "settingsHeading"
            height: Theme.row.listHeight
            text: "Settings"
            typeRole: Theme.text.titleLg
            Accessible.role: Accessible.Heading
            Accessible.name: text
        }

        TypeText {
            id: problemLabel
            objectName: "settingsProblem"
            width: parent.width
            bottomPadding: Theme.space.sm
            visible: text.length > 0
            text: root.problem
            typeRole: Theme.text.body
            color: Theme.color.destructive
            wrapMode: Text.Wrap
            maximumLineCount: 4
            Accessible.role: Accessible.AlertMessage
            Accessible.name: text
        }

        Column {
            // The text of a row stands below the title, and its ring around it.
            x: -Theme.space.sm
            width: parent.width + Theme.space.sm

            SettingRow {
                id: pinRow
                objectName: "settingsPin"
                width: parent.width
                title: "Your PIN"
                value: root.hasPin ? "On" : "Off"
                onActivated: root.pinRequested()
            }

            SettingRow {
                id: signOutRow
                objectName: "settingsSignOut"
                width: parent.width
                title: "Sign " + root.memberName + " out of this TV"
                onActivated: root.signOutRequested()
            }

            SettingRow {
                id: serverRow
                objectName: "settingsServer"
                width: parent.width
                title: "Server"
                value: root.serverBaseUrl
                onActivated: root.serverRequested()
            }

            SettingRow {
                id: sizeRow
                objectName: "settingsSize"
                width: parent.width
                title: "Size of text and pictures"
                subtitle: "A smaller size shows more on a page."
                value: ({ small: "Small", large: "Large" })[root.size] ?? "Normal"
                onActivated: root.sizeChangeRequested()
            }

            SettingRow {
                id: refreshRateRow
                objectName: "settingsRefreshRate"
                width: parent.width
                title: "Refresh rate matching"
                subtitle: "The screen follows the frame rate of the film."
                value: root.refreshRateMatching ? "On" : "Off"
                checkable: true
                checked: root.refreshRateMatching
                onActivated: root.refreshRateMatchingToggled(!root.refreshRateMatching)
            }

            SettingRow {
                id: desktopRow
                objectName: "settingsSwitchToDesktop"
                width: parent.width
                title: "Switch to desktop mode"
                onActivated: root.switchToDesktopRequested()
            }

            SettingRow {
                id: detailsRow
                objectName: "settingsDetails"
                width: parent.width
                title: "Technical details"
                onActivated: root.detailsRequested()
            }
        }
    }

    Keys.onPressed: function(event) {
        const next = Arrows.next(Arrows.focused(root.rows), root.rows, event.key, true);
        if (!next) return;
        next.forceActiveFocus();
        event.accepted = true;
    }
}
