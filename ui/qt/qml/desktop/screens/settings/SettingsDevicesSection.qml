import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Account devices with rename/forget, and signed-in TVs and apps with revoke.
 */
Column {
    id: root

    property var store: null
    readonly property var client: root.store ? root.store.client : null

    readonly property alias devices: deviceList.rows
    readonly property alias signedInDevices: signedInList.rows
    readonly property alias loadingDevices: deviceList.loading
    readonly property alias loadingSignedIn: signedInList.loading
    readonly property alias devicesError: deviceList.errorMessage
    readonly property alias signedInError: signedInList.errorMessage
    property bool deleting: false
    property string actionError: ""

    property var renameTarget: null
    property var forgetTarget: null
    property var revokeTarget: null
    property string renameError: ""
    /** The device as it was renamed elsewhere under a typed name, until the user chooses between the two. */
    property var renameNewer: null
    property bool renameGone: false

    readonly property alias devicesRepeater: devicesRepeater
    readonly property alias signedInRepeater: signedInRepeater
    readonly property alias devicesErrorLabel: devicesErrorLabel
    readonly property alias signedInErrorLabel: signedInErrorLabel
    readonly property alias devicesRetryButton: devicesRetryButton
    readonly property alias signedInRetryButton: signedInRetryButton
    readonly property alias emptyDevicesLabel: emptyDevicesLabel
    readonly property alias emptySignedInLabel: emptySignedInLabel
    readonly property alias renameDialog: renameDialog
    readonly property alias renameField: renameField
    readonly property alias renameSaveButton: renameSaveButton
    readonly property alias renameCancelButton: renameCancelButton
    readonly property alias renameConflict: renameConflict
    readonly property alias renameUseServerButton: renameUseServerButton
    readonly property alias renameKeepButton: renameKeepButton
    readonly property alias renameGoneNote: renameGoneNote
    readonly property alias read: deviceList
    readonly property alias signedInRead: signedInList
    readonly property alias forgetDialog: forgetDialog
    readonly property alias forgetConfirmButton: forgetConfirmButton
    readonly property alias forgetCancelButton: forgetCancelButton
    readonly property alias revokeDialog: revokeDialog
    readonly property alias revokeConfirmButton: revokeConfirmButton
    readonly property alias revokeCancelButton: revokeCancelButton

    spacing: 12

    function adoptName(device) {
        root.renameTarget = device
        root.renameNewer = null
        renameField.text = device.name ? String(device.name) : ""
    }

    function keepName() {
        root.renameTarget = root.renameNewer
        root.renameNewer = null
    }

    /** An untouched name follows a rename made elsewhere; a typed one stays until the user chooses. */
    function followRename() {
        if (!renameDialog.visible || root.deleting) return
        const current = root.devices.find(device => device.publicId === root.renameTarget.publicId)
        root.renameGone = current === undefined
        if (root.renameGone || current.name === root.renameTarget.name) {
            root.renameNewer = null
        } else if (renameField.text === String(root.renameTarget.name || "") || renameField.text === current.name) {
            root.adoptName(current)
        } else {
            root.renameNewer = current
        }
    }

    function requestRename(device) {
        if (!device) return
        root.adoptName(device)
        root.renameError = ""
        root.renameGone = false
        renameDialog.open()
        Qt.callLater(function() { renameField.focusInput() })
    }

    function requestForget(device) {
        if (!device) return
        root.forgetTarget = device
        forgetDialog.open()
    }

    function requestRevoke(device) {
        if (!device) return
        root.revokeTarget = device
        revokeDialog.open()
    }

    /** Changes a device or a sign-in, and reads its list again once the server has. */
    function change(name, parameters, list, done) {
        root.deleting = true
        actions.call(name, parameters, reply => {
            root.deleting = false
            if (reply.ok) list.refresh()
            done(reply)
        })
    }

    function submitRename() {
        if (!renameSaveButton.enabled) return
        root.renameError = ""
        const renamed = { publicId: root.renameTarget.publicId, name: renameField.text }
        root.change("devices.rename", renamed, deviceList, reply => {
            root.renameError = reply.error
            if (reply.ok) renameDialog.close()
        })
    }

    function confirmForget() {
        if (!root.forgetTarget || root.deleting) return
        root.change("devices.forget", { publicId: root.forgetTarget.publicId }, deviceList, reply => {
            root.actionError = reply.error
            if (reply.ok) forgetDialog.close()
        })
    }

    function confirmRevoke() {
        if (!root.revokeTarget || root.deleting) return
        root.change("devices.signOut", { chainId: root.revokeTarget.chainId }, signedInList, reply => {
            root.actionError = reply.error
            if (reply.ok) revokeDialog.close()
        })
    }

    SettingsDates { id: dates }

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: deviceList
        client: root.client
        name: "devices.registered"
        held: root.deleting
        onRowsChanged: root.followRename()
    }

    ClientRead {
        id: signedInList
        client: root.client
        name: "devices.signedIn"
        held: root.deleting
    }

    // Registered devices card
    Rectangle {
        width: root.width
        implicitHeight: devicesColumn.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: devicesColumn
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 8

            DesktopText {
                width: parent.width
                text: "Devices"
                typeRole: DesktopTheme.text.body
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Manage devices linked to your account"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                visible: root.loadingDevices
                text: "Loading devices…"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopText {
                id: devicesErrorLabel
                objectName: "settingsDevicesError"
                width: parent.width
                visible: root.devicesError.length > 0
                text: root.devicesError
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopButton {
                id: devicesRetryButton
                objectName: "settingsDevicesRetry"
                visible: root.devicesError.length > 0 && !root.loadingDevices
                text: "Retry"
                size: "sm"
                variant: "ghost"
                onClicked: deviceList.retry()
            }

            DesktopText {
                id: emptyDevicesLabel
                objectName: "settingsEmptyDevices"
                width: parent.width
                visible: !root.loadingDevices && root.devicesError.length === 0 && root.devices.length === 0
                text: "No devices registered"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            Column {
                width: parent.width
                spacing: 6

                ArrowGroup {}

                Repeater {
                    id: devicesRepeater
                    model: root.devices
                    delegate: Rectangle {
                        readonly property var device: modelData
                        readonly property string lastUsed: dates.relative(device.lastUsedAt)
                        objectName: "settingsDeviceRow-" + String(device.publicId || "")
                        width: root.width - 32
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
                                width: Math.max(0, parent.width - renameButton.width - forgetButton.width - 16)
                                spacing: 2

                                DesktopText {
                                    width: parent.width
                                    text: device.name ? String(device.name) : "Unknown Device"
                                    typeRole: DesktopTheme.text.bodySm
                                    fontWeight: 500
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopText {
                                    width: parent.width
                                    visible: lastUsed.length > 0
                                    text: "Last used " + lastUsed
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }

                            DesktopButton {
                                id: renameButton
                                objectName: "settingsRenameDevice-" + String(device.publicId || "")
                                text: "Rename"
                                Accessible.name: "Rename " + String(device.name || "unknown device")
                                size: "sm"
                                variant: "ghost"
                                onClicked: root.requestRename(device)
                            }

                            DesktopButton {
                                id: forgetButton
                                objectName: "settingsForgetDevice-" + String(device.publicId || "")
                                text: "Forget"
                                Accessible.name: "Forget " + String(device.name || "unknown device")
                                size: "sm"
                                variant: "ghost"
                                enabled: !root.deleting
                                onClicked: root.requestForget(device)
                            }
                        }
                    }
                }
            }
        }
    }

    // Signed-in devices card
    Rectangle {
        width: root.width
        implicitHeight: signedInColumn.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: signedInColumn
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 8

            DesktopText {
                width: parent.width
                text: "Signed-in TVs and apps"
                typeRole: DesktopTheme.text.body
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "TVs and apps signed in to your account"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                visible: root.loadingSignedIn
                text: "Loading signed-in devices…"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopText {
                id: signedInErrorLabel
                objectName: "settingsSignedInDevicesError"
                width: parent.width
                visible: root.signedInError.length > 0
                text: root.signedInError
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopButton {
                id: signedInRetryButton
                objectName: "settingsSignedInDevicesRetry"
                visible: root.signedInError.length > 0 && !root.loadingSignedIn
                text: "Retry"
                size: "sm"
                variant: "ghost"
                onClicked: signedInList.retry()
            }

            DesktopText {
                id: emptySignedInLabel
                objectName: "settingsEmptySignedIn"
                width: parent.width
                visible: !root.loadingSignedIn && root.signedInError.length === 0 && root.signedInDevices.length === 0
                text: "No TVs or apps are signed in"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            Column {
                width: parent.width
                spacing: 6

                ArrowGroup {}

                Repeater {
                    id: signedInRepeater
                    model: root.signedInDevices
                    delegate: Rectangle {
                        readonly property var device: modelData
                        readonly property string lastUsed: dates.relative(device.lastUsedAt)
                        readonly property string meta: {
                            const client = device.clientName ? String(device.clientName) : ""
                            const deviceName = device.deviceName ? String(device.deviceName) : "Unknown Device"
                            let text = client.length > 0 && client !== deviceName ? client + " · " : ""
                            text += device.lastUsedAt ? "Last used " + lastUsed : "Not used yet"
                            return text
                        }
                        objectName: "settingsSignedInDeviceRow-" + String(device.chainId || "")
                        width: root.width - 32
                        height: signedContent.implicitHeight + 16
                        radius: DesktopTheme.radius.md
                        color: DesktopTheme.color.secondary
                        border.width: 1
                        border.color: DesktopTheme.color.border

                        Row {
                            id: signedContent
                            x: 10
                            y: 8
                            width: parent.width - 20
                            spacing: 8

                            Column {
                                width: Math.max(0, parent.width - revokeButton.width - 8)
                                spacing: 2

                                DesktopText {
                                    width: parent.width
                                    text: device.deviceName ? String(device.deviceName) : "Unknown Device"
                                    typeRole: DesktopTheme.text.bodySm
                                    fontWeight: 500
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopText {
                                    width: parent.width
                                    text: meta
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }

                            DesktopButton {
                                id: revokeButton
                                objectName: "settingsRevokeDevice-" + String(device.chainId || "")
                                text: "Revoke"
                                Accessible.name: "Revoke the sign-in of " + String(device.deviceName || "unknown device")
                                size: "sm"
                                variant: "ghost"
                                enabled: !root.deleting
                                onClicked: root.requestRevoke(device)
                            }
                        }
                    }
                }
            }
        }
    }

    DesktopText {
        width: root.width
        visible: root.actionError.length > 0
        text: root.actionError
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.destructive
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }

    // Rename dialog
    DesktopPopup {
        id: renameDialog
        accessibleName: "Rename device"
        objectName: "settingsRenameDialog"
        parent: Overlay.overlay
        modal: true
        focus: true
        padding: 20
        width: Math.min(440, parent && parent.width > 0 ? parent.width - 48 : 440)
        height: Math.min(parent && parent.height > 0 ? Math.max(160, parent.height - 48) : 9999,
                       renameColumn.implicitHeight + 40)
        x: parent ? Math.round((parent.width - width) / 2) : 0
        y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.xl
        }

        contentItem: DesktopScrollArea {
            id: renameScroll

            Column {
                id: renameColumn
                width: renameScroll.availableWidth
                spacing: 12

                DesktopText {
                    width: parent.width
                    text: "Rename device"
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.popoverForeground
                }

                DesktopText {
                    width: parent.width
                    text: "Give this device a recognizable name."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopTextField {
                    id: renameField
                    objectName: "settingsRenameField"
                    width: parent.width
                    label: "Device name"
                    maximumLength: 255
                    onAccepted: root.submitRename()
                }

                Column {
                    id: renameConflict
                    objectName: "settingsRenameConflict"
                    width: parent.width
                    visible: root.renameNewer !== null
                    spacing: 8

                    DesktopText {
                        width: parent.width
                        text: "This device changed elsewhere."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.popoverForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    Row {
                        spacing: 8

                        DesktopButton {
                            id: renameUseServerButton
                            objectName: "settingsRenameUseServer"
                            text: "Use server name"
                            size: "sm"
                            onClicked: root.adoptName(root.renameNewer)
                        }

                        DesktopButton {
                            id: renameKeepButton
                            objectName: "settingsRenameKeep"
                            text: "Keep my name"
                            size: "sm"
                            onClicked: root.keepName()
                        }
                    }
                }

                DesktopText {
                    id: renameGoneNote
                    objectName: "settingsRenameGone"
                    width: parent.width
                    visible: root.renameGone
                    text: "This device is no longer available. Your name is retained for recovery."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    width: parent.width
                    visible: root.renameError.length > 0
                    text: root.renameError
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Row {
                    anchors.right: parent.right
                    spacing: 8

                    DesktopButton {
                        id: renameCancelButton
                        objectName: "settingsRenameCancel"
                        text: "Cancel"
                        variant: "outline"
                        onClicked: renameDialog.close()
                    }

                    DesktopButton {
                        id: renameSaveButton
                        objectName: "settingsRenameSave"
                        text: "Rename"
                        variant: "primary"
                        enabled: !root.deleting && root.renameNewer === null && !root.renameGone
                        onClicked: root.submitRename()
                    }
                }

            }
        }
    }

    // Forget confirmation
    DesktopPopup {
        id: forgetDialog
        accessibleName: "Forget device"
        objectName: "settingsForgetDialog"
        parent: Overlay.overlay
        modal: true
        focus: true
        padding: 20
        width: Math.min(440, parent && parent.width > 0 ? parent.width - 48 : 440)
        height: Math.min(parent && parent.height > 0 ? Math.max(160, parent.height - 48) : 9999,
                       forgetColumn.implicitHeight + 40)
        x: parent ? Math.round((parent.width - width) / 2) : 0
        y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.xl
        }

        contentItem: DesktopScrollArea {
            id: forgetScroll

            Column {
                id: forgetColumn
                width: forgetScroll.availableWidth
                spacing: 12

                DesktopText {
                    width: parent.width
                    text: "Forget device"
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.popoverForeground
                }

                DesktopText {
                    width: parent.width
                    text: "Remove \"" + (root.forgetTarget && root.forgetTarget.name ? String(root.forgetTarget.name) : "Unknown Device")
                        + "\" from your account? Session history from this device will be preserved."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Row {
                    anchors.right: parent.right
                    spacing: 8

                    DesktopButton {
                        id: forgetCancelButton
                        objectName: "settingsForgetCancel"
                        text: "Cancel"
                        variant: "outline"
                        onClicked: forgetDialog.close()
                    }

                    DesktopButton {
                        id: forgetConfirmButton
                        objectName: "settingsForgetConfirm"
                        text: "Forget"
                        variant: "destructive"
                        enabled: !root.deleting && root.forgetTarget !== null
                        onClicked: root.confirmForget()
                    }
                }

            }
        }
    }

    // Revoke confirmation
    DesktopPopup {
        id: revokeDialog
        accessibleName: "Revoke sign-in"
        objectName: "settingsRevokeDialog"
        parent: Overlay.overlay
        modal: true
        focus: true
        padding: 20
        width: Math.min(440, parent && parent.width > 0 ? parent.width - 48 : 440)
        height: Math.min(parent && parent.height > 0 ? Math.max(160, parent.height - 48) : 9999,
                       revokeColumn.implicitHeight + 40)
        x: parent ? Math.round((parent.width - width) / 2) : 0
        y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.xl
        }

        contentItem: DesktopScrollArea {
            id: revokeScroll

            Column {
                id: revokeColumn
                width: revokeScroll.availableWidth
                spacing: 12

                DesktopText {
                    width: parent.width
                    text: "Revoke sign-in"
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.popoverForeground
                }

                DesktopText {
                    width: parent.width
                    text: "Sign out \"" + (root.revokeTarget && root.revokeTarget.deviceName ? String(root.revokeTarget.deviceName) : "Unknown Device")
                        + "\"? It will have to sign in again to use your account."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Row {
                    anchors.right: parent.right
                    spacing: 8

                    DesktopButton {
                        id: revokeCancelButton
                        objectName: "settingsRevokeCancel"
                        text: "Cancel"
                        variant: "outline"
                        onClicked: revokeDialog.close()
                    }

                    DesktopButton {
                        id: revokeConfirmButton
                        objectName: "settingsRevokeConfirm"
                        text: "Revoke"
                        variant: "destructive"
                        enabled: !root.deleting && root.revokeTarget !== null
                        onClicked: root.confirmRevoke()
                    }
                }

            }
        }
    }
}
