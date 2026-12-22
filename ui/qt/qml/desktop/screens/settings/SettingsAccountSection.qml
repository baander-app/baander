import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Account settings: display name, email change and verification/resend, password change,
 * email language, logout, and the desktop passkey limitation note.
 */
Column {
    id: root

    property var store: null
    readonly property var api: root.store ? root.store.api : null
    readonly property var auth: root.store ? root.store.auth : null
    property bool syncingName: false
    property bool savingName: false
    /** The name the profile last gave the field; any other text in it is an unsaved edit. */
    property string shownName: ""
    readonly property bool nameEdited: nameField.text !== root.shownName
    property bool resending: false
    property bool savingLanguage: false
    property string profileError: ""
    property string profileNotice: ""
    property string emailNotice: ""
    property string resendMessage: ""
    property string resendError: ""
    property string languageError: ""
    property bool syncingLanguage: false

    readonly property bool hasPassword: root.auth ? root.auth.hasPassword !== false : true
    readonly property bool totpEnabled: root.auth ? root.auth.totpEnabled === true : false
    readonly property bool guest: root.auth ? root.auth.guest === true : false
    readonly property string pendingEmail: root.auth && root.auth.pendingEmail ? String(root.auth.pendingEmail) : ""
    readonly property string emailVerifiedAt: root.auth && root.auth.emailVerifiedAt ? String(root.auth.emailVerifiedAt) : ""
    readonly property bool emailUnverified: root.pendingEmail.length === 0 && root.emailVerifiedAt.length === 0
    readonly property var languageEntry: {
        if (!root.store) return null
        root.store.settingsRevision
        return root.store.entryFor("language")
    }
    readonly property bool languageLoading: root.store ? root.store.settingsLoading : false
    readonly property string languageLoadError: root.store ? root.store.settingsError : ""
    readonly property bool languageAvailable: root.languageEntry !== null
    readonly property var languageOptions: root.buildLanguageOptions()
    readonly property string languageValue: {
        const entry = root.languageEntry
        if (!entry || entry.choice === null || entry.choice === undefined) return "__server_default__"
        return String(entry.choice)
    }
    readonly property bool languageHasChoice: root.languageEntry !== null
        && root.languageEntry.choice !== null && root.languageEntry.choice !== undefined

    readonly property alias profileNameField: nameField
    readonly property alias saveProfileButton: saveNameButton
    readonly property alias saveNameButton: saveNameButton
    readonly property alias emailValue: emailValueLabel
    readonly property alias pendingEmailLabel: pendingEmailLabel
    readonly property alias verificationLabel: verificationLabel
    readonly property alias changeEmailButton: changeEmailButton
    readonly property alias changePasswordButton: changePasswordButton
    readonly property alias resendButton: resendButton
    readonly property alias emailDialog: emailDialog
    readonly property alias passwordDialog: passwordDialog
    readonly property alias languageCombo: languageCombo
    readonly property alias languageErrorLabel: languageErrorLabel
    readonly property alias languageRetryButton: languageRetryButton
    readonly property alias logoutButton: logoutButton
    readonly property alias liveReload: liveReload
    readonly property alias noticeLabel: noticeLabel
    readonly property alias errorLabel: errorLabel

    signal signedOut()

    spacing: 12

    function buildLanguageOptions() {
        const entry = root.languageEntry
        if (!entry) return []
        const definition = entry.definition || {}
        const options = definition.options || []
        const resetValue = entry.resetValue
        let resetLabel = String(resetValue === null || resetValue === undefined ? "" : resetValue)
        for (let i = 0; i < options.length; ++i) {
            if (String(options[i].value) === String(resetValue)) {
                resetLabel = String(options[i].label)
                break
            }
        }
        const list = [{ label: "Server default (" + resetLabel + ")", value: "__server_default__" }]
        for (let i = 0; i < options.length; ++i) {
            list.push({ label: String(options[i].label), value: String(options[i].value) })
        }
        return list
    }

    function syncProfile() {
        const name = root.auth && root.auth.name ? String(root.auth.name) : ""
        if (!root.nameEdited) {
            root.syncingName = true
            nameField.text = name
            root.syncingName = false
        }
        root.shownName = name
    }

    function syncLanguage() {
        root.syncingLanguage = true
        languageCombo.value = root.languageValue
        root.syncingLanguage = false
    }

    function saveProfile() {
        if (root.savingName) return
        const name = String(nameField.text).trim()
        if (name.length === 0) {
            root.profileError = "Enter your name."
            root.profileNotice = ""
            return
        }
        if (!root.api || typeof root.api.put !== "function") {
            root.profileError = "The desktop API bridge is not connected."
            return
        }
        root.savingName = true
        root.profileError = ""
        root.profileNotice = ""
        root.api.put("/api/auth/me", { name: name }, function(response) {
            root.savingName = false
            if (!response || !response.ok) {
                root.profileError = response && response.error ? String(response.error) : "Failed to update your name."
                return
            }
            root.profileNotice = "Profile updated."
            if (String(nameField.text).trim() === name) root.shownName = nameField.text
            if (root.auth && typeof root.auth.refreshProfile === "function") root.auth.refreshProfile()
        })
    }

    function resendVerification() {
        if (root.resending) return
        if (!root.api || typeof root.api.post !== "function") {
            root.resendError = "The desktop API bridge is not connected."
            return
        }
        root.resending = true
        root.resendError = ""
        root.resendMessage = ""
        root.api.post("/api/auth/me/email/verification", {}, function(response) {
            root.resending = false
            if (!response || !response.ok) {
                root.resendError = response && response.error ? String(response.error) : "Unable to resend the verification email."
                return
            }
            root.resendMessage = response.data && response.data.data && response.data.data.message
                ? String(response.data.data.message)
                : "A new verification link was sent."
        })
    }

    function chooseLanguage(value) {
        if (root.savingLanguage || !root.store) return
        root.savingLanguage = true
        root.languageError = ""
        const finish = function(ok, message) {
            root.savingLanguage = false
            if (!ok) {
                root.languageError = message
                root.syncLanguage()
                return
            }
            root.syncLanguage()
        }
        if (value === "__server_default__") root.store.resetSetting("language", finish)
        else root.store.saveSetting("language", value, finish)
    }

    function retryLanguage() {
        root.languageError = ""
        if (root.store) root.store.loadSettings()
    }

    function signOut() {
        if (root.auth && typeof root.auth.logout === "function") {
            root.auth.logout()
            root.signedOut()
        } else {
            root.profileError = "Sign-out is not available."
        }
    }

    Connections {
        target: root.auth
        ignoreUnknownSignals: true
        function onProfileChanged() { root.syncProfile() }
        function onEmailChangedChanged() { root.syncProfile() }
    }

    Connections {
        target: root.store
        ignoreUnknownSignals: true
        function onSettingsChanged() { root.syncLanguage() }
    }

    DesktopLiveReload {
        id: liveReload
        families: ["account"]
        held: root.nameEdited || root.savingName
        reload: done => root.auth.refreshProfileSilently(done)
    }

    Component.onCompleted: {
        root.syncProfile()
        root.syncLanguage()
    }

    // Profile card
    Rectangle {
        width: root.width
        implicitHeight: profileColumn.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: profileColumn
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 10

            DesktopText {
                width: parent.width
                text: "Profile"
                typeRole: DesktopTheme.text.body
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Manage your display name, email, password, and session"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopTextField {
                id: nameField
                objectName: "settingsProfileName"
                width: Math.min(320, parent.width)
                label: "Display name"
                placeholderText: "Your name"
                maximumLength: 120
                onAccepted: root.saveProfile()
            }

            Connections {
                target: nameField.input
                function onTextChanged() {
                    if (!root.syncingName) { root.profileError = ""; root.profileNotice = "" }
                }
            }

            Row {
                spacing: 8

                DesktopButton {
                    id: saveNameButton
                    objectName: "settingsSaveProfileName"
                    text: root.savingName ? "Saving…" : "Save name"
                    size: "sm"
                    variant: "secondary"
                    enabled: !root.savingName
                    onClicked: root.saveProfile()
                }
            }

            Rectangle {
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            // Email row
            Row {
                width: parent.width
                spacing: 12

                Column {
                    width: Math.max(0, parent.width - changeEmailButton.width - 12)
                    spacing: 2

                    DesktopText {
                        text: "Email"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopText {
                        id: emailValueLabel
                        objectName: "settingsAccountEmail"
                        width: parent.width
                        text: root.auth && root.auth.email ? String(root.auth.email) : "No email address"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }
                }

                DesktopButton {
                    id: changeEmailButton
                    objectName: "settingsChangeEmailButton"
                    text: "Change"
                    size: "sm"
                    variant: "outline"
                    onClicked: emailDialog.openDialog()
                }
            }

            DesktopText {
                id: pendingEmailLabel
                objectName: "settingsPendingEmailNotice"
                width: parent.width
                visible: root.pendingEmail.length > 0
                text: "Pending email change to " + root.pendingEmail + ". Check that address for the confirmation link."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                id: verificationLabel
                objectName: "settingsEmailVerificationNotice"
                width: parent.width
                visible: root.emailUnverified
                text: "Your email address is not verified yet."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.warning
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Row {
                visible: root.pendingEmail.length > 0 || root.emailUnverified
                spacing: 8

                DesktopButton {
                    id: resendButton
                    objectName: "settingsResendVerification"
                    text: root.resending ? "Sending…" : "Resend verification email"
                    size: "sm"
                    variant: "ghost"
                    enabled: !root.resending
                    onClicked: root.resendVerification()
                }
            }

            DesktopText {
                width: parent.width
                visible: root.resendMessage.length > 0 || root.resendError.length > 0
                text: root.resendError.length > 0 ? root.resendError : root.resendMessage
                typeRole: DesktopTheme.text.caption
                color: root.resendError.length > 0 ? DesktopTheme.color.destructive : DesktopTheme.color.success
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Rectangle {
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            // Password row
            Row {
                width: parent.width
                spacing: 12

                Column {
                    width: Math.max(0, parent.width - changePasswordButton.width - 12)
                    spacing: 2

                    DesktopText {
                        text: "Password"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopText {
                        text: root.hasPassword ? "••••••••" : "No password set"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }
                }

                DesktopButton {
                    id: changePasswordButton
                    objectName: "settingsChangePasswordButton"
                    text: "Change"
                    size: "sm"
                    variant: "outline"
                    onClicked: passwordDialog.openDialog()
                }
            }

            DesktopText {
                width: parent.width
                visible: !root.hasPassword
                text: "Passkey sign-in, registration and passkey step-up are not available in the desktop client. Use the web app in a browser."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Rectangle {
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            // Language row
            DesktopText {
                width: parent.width
                text: "Language"
                typeRole: DesktopTheme.text.body
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: root.languageEntry && root.languageEntry.definition
                    ? String(root.languageEntry.definition.description || "")
                    : "The language of the emails and messages Baander sends you."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopComboBox {
                id: languageCombo
                objectName: "settingsLanguageCombo"
                width: Math.min(320, parent.width)
                options: root.languageOptions
                value: root.languageValue
                enabled: !root.savingLanguage && !root.languageLoading && root.languageAvailable
                onOptionSelected: function(value) {
                    if (!root.syncingLanguage) root.chooseLanguage(value)
                }
            }

            RowLayout {
                width: parent.width
                visible: root.languageError.length > 0 || root.languageLoadError.length > 0 || root.languageLoading
                spacing: 8

                DesktopText {
                    id: languageErrorLabel
                    objectName: "settingsLanguageError"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    text: root.languageLoading ? "Loading language setting…"
                        : (root.languageError.length > 0 ? root.languageError
                            : (root.languageLoadError.length > 0 ? "Unable to load your language."
                                : (!root.languageAvailable && root.store && root.store.settingsLoaded
                                    ? "Unable to load your language." : "")))
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopButton {
                    id: languageRetryButton
                    objectName: "settingsLanguageRetry"
                    Layout.alignment: Qt.AlignTop
                    visible: !root.languageLoading && (root.languageLoadError.length > 0
                        || (!root.languageAvailable && root.store && root.store.settingsLoaded))
                    text: "Retry"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.retryLanguage()
                }
            }

            Rectangle {
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            // Session row
            Row {
                width: parent.width
                spacing: 12

                Column {
                    width: Math.max(0, parent.width - logoutButton.width - 12)
                    spacing: 2

                    DesktopText {
                        text: "Session"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopText {
                        text: "Sign out of your account"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }
                }

                DesktopButton {
                    id: logoutButton
                    objectName: "settingsLogoutButton"
                    text: "Sign out"
                    size: "sm"
                    variant: "destructive"
                    onClicked: root.signOut()
                }
            }

            DesktopText {
                id: noticeLabel
                objectName: "settingsAccountNotice"
                width: parent.width
                visible: root.profileNotice.length > 0 || root.emailNotice.length > 0
                text: root.profileNotice.length > 0 ? root.profileNotice : root.emailNotice
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.success
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                id: errorLabel
                objectName: "settingsAccountError"
                width: parent.width
                visible: root.profileError.length > 0
                text: root.profileError
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }
    }

    SettingsEmailDialog {
        id: emailDialog
        api: root.api
        auth: root.auth
        onSaved: function(message) {
            root.emailNotice = message
            root.profileNotice = ""
        }
    }

    SettingsPasswordDialog {
        id: passwordDialog
        api: root.api
        auth: root.auth
        onSaved: function(message) {
            root.profileNotice = message
            root.emailNotice = ""
        }
    }
}
