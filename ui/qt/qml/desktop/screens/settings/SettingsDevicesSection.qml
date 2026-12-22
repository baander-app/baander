import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Account devices (`/api/devices`) with rename/forget and signed-in TVs and apps
 * (`/api/user/signed-in-devices`) with revoke.
 */
Column {
    id: root

    property var store: null
    readonly property var api: root.store ? root.store.api : null

    property alias devices: deviceList.items
    property alias signedInDevices: signedInList.items
    readonly property alias loadingDevices: deviceList.loading
    readonly property alias loadingSignedIn: signedInList.loading
    readonly property alias devicesError: deviceList.errorMessage
    readonly property alias signedInError: signedInList.errorMessage
    property bool ready: false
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
    readonly property alias liveReload: deviceList
    readonly property alias signedInReload: signedInList
    readonly property alias forgetDialog: forgetDialog
    readonly property alias forgetConfirmButton: forgetConfirmButton
    readonly property alias forgetCancelButton: forgetCancelButton
    readonly property alias revokeDialog: revokeDialog
    readonly property alias revokeConfirmButton: revokeConfirmButton
    readonly property alias revokeCancelButton: revokeCancelButton

    spacing: 12

    function errorText(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error)
        if (response && response.status > 0) return fallback + " (HTTP " + response.status + ")."
        return fallback
    }

    function httpDelete(path, done) {
        if (!root.api || (typeof root.api.remove !== "function" && typeof root.api.del !== "function")) {
            done({ ok: false, error: "The desktop API bridge is not connected." })
            return
        }
        if (typeof root.api.remove === "function") root.api.remove(path, {}, done)
        else root.api.del(path, {}, done)
    }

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

    function renameDevice(publicId, name, done) {
        if (!root.api || typeof root.api.put !== "function") {
            if (done) done(false, "The desktop API bridge is not connected.")
            return
        }
        const trimmed = String(name).trim()
        if (trimmed.length === 0) {
            if (done) done(false, "Enter a recognizable device name.")
            return
        }
        root.deleting = true
        root.api.put("/api/devices/" + encodeURIComponent(publicId), { name: trimmed }, function(response) {
            root.deleting = false
            if (!response || !response.ok) {
                const message = root.errorText(response, "Unable to rename this device.")
                if (done) done(false, message)
                return
            }
            deviceList.load()
            if (done) done(true, "")
        })
    }

    function forgetDevice(publicId, done) {
        if (!publicId) return
        root.deleting = true
        root.httpDelete("/api/devices/" + encodeURIComponent(publicId), function(response) {
            root.deleting = false
            if (!response || !response.ok) {
                const message = root.errorText(response, "Unable to forget this device.")
                root.actionError = message
                if (done) done(false, message)
                return
            }
            root.actionError = ""
            deviceList.load()
            if (done) done(true, "")
        })
    }

    function revokeSignedInDevice(chainId, done) {
        if (!chainId) return
        root.deleting = true
        root.httpDelete("/api/user/signed-in-devices/" + encodeURIComponent(chainId), function(response) {
            root.deleting = false
            if (!response || !response.ok) {
                const message = root.errorText(response, "Unable to revoke this sign-in.")
                root.actionError = message
                if (done) done(false, message)
                return
            }
            root.actionError = ""
            signedInList.load()
            if (done) done(true, "")
        })
    }

    function submitRename() {
        if (!renameSaveButton.enabled) return
        const name = String(renameField.text).trim()
        if (name.length === 0) {
            root.renameError = "Enter a recognizable device name."
            return
        }
        root.renameError = ""
        root.renameDevice(root.renameTarget.publicId, name, function(ok, message) {
            if (!ok) {
                root.renameError = message
                return
            }
            renameDialog.close()
        })
    }

    function confirmForget() {
        if (!root.forgetTarget || root.deleting) return
        root.forgetDevice(root.forgetTarget.publicId, function(ok, message) {
            if (ok) forgetDialog.close()
        })
    }

    function confirmRevoke() {
        if (!root.revokeTarget || root.deleting) return
        root.revokeSignedInDevice(root.revokeTarget.chainId, function(ok, message) {
            if (ok) revokeDialog.close()
        })
    }

    SettingsDates { id: dates }

    SettingsList {
        id: deviceList
        api: root.api
        path: "/api/devices"
        failure: "Unable to load your devices."
        families: ["devices"]
        held: root.deleting
        onItemsChanged: root.followRename()
    }

    SettingsList {
        id: signedInList
        api: root.api
        path: "/api/user/signed-in-devices"
        failure: "Unable to load signed-in devices."
        families: ["devices"]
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
                onClicked: deviceList.load()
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
                                size: "sm"
                                variant: "ghost"
                                onClicked: root.requestRename(device)
                            }

                            DesktopButton {
                                id: forgetButton
                                objectName: "settingsForgetDevice-" + String(device.publicId || "")
                                text: "Forget"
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
                onClicked: signedInList.load()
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
    Popup {
        id: renameDialog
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
    Popup {
        id: forgetDialog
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
    Popup {
        id: revokeDialog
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
