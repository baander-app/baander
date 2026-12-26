import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Casting companions of the account: one-use pairing codes, the paired companions and unpairing.
 * The server announces no change of this list, so it is read again when a code is closed.
 */
Rectangle {
    id: root

    property var client: null
    readonly property var companions: list.rows.filter(entry => !root.unpaired.includes(entry.id))
    /** The ids of those that were unpaired since the list was read. */
    property var unpaired: []
    property bool busy: false
    property string actionError: ""
    property string pairingCode: ""
    property var unpairTarget: null

    readonly property alias rows: rows
    readonly property alias createCodeButton: createCodeButton
    readonly property alias codeLabel: codeLabel
    readonly property alias closeCodeButton: closeCodeButton
    readonly property alias errorLabel: errorLabel
    readonly property alias retryButton: retryButton
    readonly property alias emptyLabel: emptyLabel
    readonly property alias unpairDialog: unpairDialog

    implicitHeight: content.implicitHeight + 32
    height: implicitHeight
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border

    function createCode() {
        root.busy = true
        root.actionError = ""
        actions.call("devices.createPairingCode", {}, reply => {
            root.busy = false
            if (!reply.ok) {
                root.actionError = reply.error
                return
            }
            // The button goes, and "Done" takes its place.
            const held = createCodeButton.activeFocus
            root.pairingCode = reply.value.code
            if (held) closeCodeButton.forceActiveFocus()
        })
    }

    function closeCode() {
        DesktopKeys.closeForm(codePart, () => createCodeButton, () => root.pairingCode = "")
        list.refresh()
    }

    function requestUnpair(companion) {
        root.unpairTarget = companion
        unpairDialog.open()
    }

    function unpair(companion) {
        root.busy = true
        root.actionError = ""
        actions.call("devices.unpairCompanion", { id: companion.id }, reply => {
            root.busy = false
            if (reply.ok) root.unpaired = root.unpaired.concat([companion.id])
            else root.actionError = reply.error
        })
    }

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: list
        client: root.client
        name: "devices.companions"
    }

    DesktopDialog {
        id: unpairDialog
        objectName: "settingsUnpairDialog"
        parent: Overlay.overlay
        title: "Unpair companion"
        message: root.unpairTarget
            ? "Unpair \"" + root.unpairTarget.name + "\"? It can no longer cast for your account until you pair it again."
            : ""
        confirmText: "Unpair"
        danger: true
        onAccepted: root.unpair(root.unpairTarget)
    }

    Column {
        id: content
        x: 16
        y: 16
        width: parent.width - 32
        spacing: 8

        DesktopText {
            width: parent.width
            text: "Playback companions"
            heading: true
            typeRole: DesktopTheme.text.body
            fontWeight: 500
            color: DesktopTheme.color.cardForeground
        }

        DesktopText {
            width: parent.width
            text: "A companion on your home network casts to DLNA and Chromecast receivers. Pair it with a one-use code; the companion listens for your server and needs no open router port."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        Column {
            id: codePart
            width: parent.width
            visible: root.pairingCode.length > 0
            Keys.onEscapePressed: root.closeCode()
            spacing: 4

            DesktopText {
                width: parent.width
                text: "Enter this code in the companion within ten minutes:"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Row {
                spacing: 12

                DesktopText {
                    id: codeLabel
                    objectName: "settingsCompanionCode"
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.pairingCode
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.cardForeground
                }

                DesktopButton {
                    id: closeCodeButton
                    objectName: "settingsCompanionCodeClose"
                    text: "Done"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.closeCode()
                }
            }
        }

        DesktopButton {
            id: createCodeButton
            objectName: "settingsCompanionCreateCode"
            visible: root.pairingCode.length === 0
            text: "Create pairing code"
            iconName: "radio"
            size: "sm"
            enabled: !root.busy
            onClicked: root.createCode()
        }

        DesktopText {
            width: parent.width
            visible: list.loading && list.rows.length === 0
            text: "Loading companions…"
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        DesktopErrorText {
            id: errorLabel
            objectName: "settingsCompanionsError"
            width: parent.width
            visible: text.length > 0
            text: root.actionError || list.errorMessage
            typeRole: DesktopTheme.text.caption
        }

        DesktopButton {
            id: retryButton
            objectName: "settingsCompanionsRetry"
            visible: list.errorMessage.length > 0 && !list.loading
            text: "Retry"
            size: "sm"
            variant: "ghost"
            onClicked: list.retry()
        }

        DesktopText {
            id: emptyLabel
            objectName: "settingsCompanionsEmpty"
            width: parent.width
            visible: !list.loading && list.errorMessage.length === 0 && root.companions.length === 0
            text: "No companion is paired."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        ArrowGroup {}

        Repeater {
            id: rows
            model: root.companions

            delegate: Rectangle {
                id: row
                required property var modelData
                width: content.width
                height: rowContent.implicitHeight + 16
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.border

                Row {
                    id: rowContent
                    x: 10
                    y: 8
                    width: parent.width - 20
                    spacing: 8

                    Column {
                        width: Math.max(0, parent.width - unpairButton.width - 8)
                        spacing: 2

                        DesktopText {
                            width: parent.width
                            text: row.modelData.name
                            typeRole: DesktopTheme.text.bodySm
                            fontWeight: 500
                            color: DesktopTheme.color.foreground
                            elide: Text.ElideRight
                        }

                        DesktopText {
                            objectName: "settingsCompanionState-" + row.modelData.id
                            width: parent.width
                            text: row.modelData.last_seen_at ? "Connected recently" : "Not connected yet"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                    }

                    DesktopButton {
                        id: unpairButton
                        objectName: "settingsUnpairCompanion-" + row.modelData.id
                        text: "Unpair"
                        Accessible.name: "Unpair " + row.modelData.name
                        size: "sm"
                        variant: "ghost"
                        enabled: !root.busy
                        onClicked: root.requestUnpair(row.modelData)
                    }
                }
            }
        }
    }
}
