import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The kinds of notifications, each with a switch for every channel that can bring it. The client core has the words and the order. */
Column {
    id: root

    property var client: null
    readonly property bool failed: kindsRead.errorMessage.length > 0

    readonly property alias pushNote: pushNote
    readonly property alias kindsRepeater: kindsRepeater
    readonly property alias loadingLabel: loadingLabel
    readonly property alias errorLabel: errorLabel
    readonly property alias retryButton: retryButton

    spacing: 10

    ClientActions { id: actions; client: root.client }

    ClientRead {
        id: kindsRead
        client: root.client
        name: "notifications.kinds"
    }

    DesktopText {
        id: pushNote
        objectName: "settingsMessagesPushNote"
        width: parent.width
        visible: text.length > 0
        text: kindsRead.value ? kindsRead.value.pushNote : ""
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        fit: "wrap"
    }

    DesktopCard {
        width: root.width
        border.width: 1
        border.color: DesktopTheme.color.border
        visible: kindsRepeater.count === 0 && (kindsRead.loading || root.failed)

        Column {
            width: parent.width
            spacing: 8

            DesktopText {
                id: loadingLabel
                objectName: "settingsMessagesLoading"
                width: parent.width
                visible: kindsRead.loading
                text: "Loading the kinds of notifications…"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }

            DesktopErrorText {
                id: errorLabel
                objectName: "settingsMessagesError"
                width: parent.width
                text: kindsRead.errorMessage
                typeRole: DesktopTheme.text.caption
            }

            DesktopButton {
                id: retryButton
                objectName: "settingsMessagesRetry"
                visible: root.failed
                text: "Retry"
                size: "sm"
                variant: "ghost"
                onClicked: kindsRead.retry()
            }
        }
    }

    Repeater {
        id: kindsRepeater
        model: DesktopRowModel { keyField: "kind"; items: kindsRead.rows }

        delegate: DesktopCard {
            id: card
            readonly property var kind: JSON.parse(model.json)
            /** Why the last choice was not taken. */
            property string failure: ""

            objectName: "settingsMessages-" + card.kind.kind
            width: root.width
            border.width: 1
            border.color: DesktopTheme.color.border

            function choose(channel, isOn) {
                card.failure = ""
                actions.call("notifications.setKind", { kind: card.kind.kind, channel: channel, isOn: isOn },
                             answer => card.failure = answer.error)
            }

            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    objectName: "settingsMessagesTitle"
                    width: parent.width
                    text: card.kind.title
                    heading: true
                    typeRole: DesktopTheme.text.body
                    fontWeight: 500
                    color: DesktopTheme.color.cardForeground
                    fit: "wrap"
                }

                DesktopText {
                    width: parent.width
                    text: card.kind.about
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    fit: "wrap"
                }

                Flow {
                    width: parent.width
                    spacing: 20

                    Repeater {
                        model: DesktopRowModel { keyField: "channel"; items: card.kind.channels }

                        delegate: DesktopSwitch {
                            id: toggle
                            readonly property var channel: JSON.parse(model.json)
                            objectName: "settingsMessages-" + card.kind.kind + "-" + toggle.channel.channel
                            text: toggle.channel.label
                            accessibleName: card.kind.title + ", " + toggle.channel.label
                            checked: toggle.channel.isOn
                            onToggled: isOn => {
                                card.choose(toggle.channel.channel, isOn)
                                toggle.checked = Qt.binding(() => toggle.channel.isOn)
                            }
                        }
                    }
                }

                DesktopErrorText {
                    objectName: "settingsMessagesError-" + card.kind.kind
                    width: parent.width
                    text: card.failure
                    typeRole: DesktopTheme.text.caption
                }
            }
        }
    }
}
