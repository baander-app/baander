import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Desktop settings, account, security, devices, connections, notifications link and sidebar
 * editor. Mirrors the web Settings page using the client core and the auth controller.
 */
FocusScope {
    id: root

    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "settings"
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var localSettings: typeof desktopSettings !== "undefined" ? desktopSettings : null
    readonly property bool isAdmin: root.auth !== null && root.auth.isAdmin === true

    readonly property alias store: settingsController
    readonly property alias scrollArea: scroll
    readonly property alias contentColumn: contentColumn
    readonly property alias audioSection: audioSection
    readonly property alias autoSkipToggle: autoSkipToggle
    readonly property alias autoplayToggle: autoplayToggle
    readonly property alias subtitleDefaults: subtitleDefaults
    readonly property alias forcedSubtitlesToggle: forcedSubtitlesToggle
    readonly property alias partyHistoryToggle: partyHistoryToggle
    readonly property alias appearanceSection: appearanceSection
    readonly property alias accountSection: accountSection
    readonly property alias securitySection: securitySection
    readonly property alias devicesSection: devicesSection
    readonly property alias companionsSection: companionsSection
    readonly property alias appKeysSection: appKeysSection
    readonly property alias connectionsSection: connectionsSection
    readonly property alias sidebarSection: sidebarSection
    readonly property alias aboutSection: aboutSection
    readonly property alias downloadsButton: downloadsButton
    readonly property alias conflictDialog: conflictDialog

    signal equalizerRequested()
    signal adminRequested()

    objectName: "settingsPage"
    anchors.fill: parent
    focus: false

    function navigate(path) {
        if (root.router && typeof root.router.navigate === "function") root.router.navigate(path)
    }

    function focusInitial() {
        root.forceActiveFocus()
    }

    SettingsController {
        id: settingsController
        client: root.client
        controller: root.controller
        editing: subtitleDefaults.dirty || audioSection.editing
    }

    SettingsConflictDialog {
        id: conflictDialog
        objectName: "settingsConflictDialog"
        // A page behind the sign-in screen asks nothing.
        conflict: root.visible ? settingsController.conflict : null
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        id: scroll
        anchors.fill: parent

        Column {
            id: contentColumn
            x: Math.max(24, Math.round((scroll.availableWidth - width) / 2))
            y: 24
            width: Math.min(672, Math.max(0, scroll.availableWidth - 48))
            spacing: 24

            Column {
                width: parent.width
                spacing: 4

                DesktopText {
                    width: parent.width
                    text: "Settings"
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.foreground
                }

                DesktopText {
                    width: parent.width
                    text: "Appearance, playback, account and application settings."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            // Audio
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "Audio"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsAudioSection {
                    id: audioSection
                    objectName: "settingsAudioSection"
                    width: parent.width
                    store: settingsController
                    onEqualizerRequested: {
                        root.equalizerRequested()
                        root.navigate("/equalizer")
                    }
                }
            }

            // Video
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "Video"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsKeyToggle {
                    id: autoSkipToggle
                    objectName: "settingsAutoSkipIntro"
                    width: parent.width
                    store: settingsController
                    settingKey: "video.auto_skip_intro"
                    label: "Automatically skip intros"
                    description: "Skip verified episode intros during playback. Off by default."
                    failureLabel: "intro"
                    defaultValue: false
                }

                SettingsKeyToggle {
                    id: autoplayToggle
                    objectName: "settingsAutoplayNextEpisode"
                    width: parent.width
                    store: settingsController
                    settingKey: "video.autoplay_next_episode"
                    label: "Autoplay next episode"
                    description: "Offer the next episode with a 10-second countdown. On by default."
                    failureLabel: "autoplay"
                    defaultValue: true
                }

                SettingsSubtitleDefaults {
                    id: subtitleDefaults
                    objectName: "settingsSubtitleDefaults"
                    width: parent.width
                    store: settingsController
                }

                SettingsKeyToggle {
                    id: forcedSubtitlesToggle
                    objectName: "settingsForcedSubtitles"
                    width: parent.width
                    store: settingsController
                    settingKey: "video.subtitle_forced_only"
                    label: "Forced subtitles only"
                    description: "Show only a matching forced track. If none exists, leave subtitles off."
                    failureLabel: "forced subtitles"
                    defaultValue: false
                }
            }

            // Party
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "Party"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsKeyToggle {
                    id: partyHistoryToggle
                    objectName: "settingsPartyHistory"
                    width: parent.width
                    store: settingsController
                    settingKey: "party.count_in_history"
                    label: "Count party playback in history"
                    description: "Party items that play to the end are recorded in your history. Items outside your libraries are not recorded."
                    failureLabel: "party history"
                    defaultValue: true
                }
            }

            // Appearance
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "Appearance"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsAppearanceSection {
                    id: appearanceSection
                    objectName: "settingsAppearanceSection"
                    width: parent.width
                    store: settingsController
                }
            }

            // Account
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "Account"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsAccountSection {
                    id: accountSection
                    objectName: "settingsAccountSection"
                    width: parent.width
                    store: settingsController
                    auth: root.auth
                }
            }

            // Security
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "Security"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsSecuritySection {
                    id: securitySection
                    objectName: "settingsSecuritySection"
                    width: parent.width
                    auth: root.auth
                    client: root.client
                }
            }

            // Devices
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "Devices"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsDevicesSection {
                    id: devicesSection
                    objectName: "settingsDevicesSection"
                    width: parent.width
                    store: settingsController
                }

                SettingsCompanions {
                    id: companionsSection
                    objectName: "settingsCompanions"
                    width: parent.width
                    client: root.client
                }
            }

            // Music apps
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "Music apps"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsAppKeys {
                    id: appKeysSection
                    objectName: "settingsAppKeysSection"
                    width: parent.width
                    auth: root.auth
                    client: root.client
                }
            }

            // Connections
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "Connections"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsConnectionsSection {
                    id: connectionsSection
                    objectName: "settingsConnectionsSection"
                    width: parent.width
                    store: settingsController
                }
            }

            // Sidebar customization
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "Sidebar"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsSidebarEditor {
                    id: sidebarSection
                    objectName: "settingsSidebarSection"
                    width: parent.width
                    store: settingsController
                }
            }

            // Desktop app
            Column {
                width: parent.width
                spacing: 10
                visible: root.localSettings !== null

                DesktopText {
                    width: parent.width
                    text: "Desktop app"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsDesktopAppSection {
                    objectName: "settingsDesktopAppSection"
                    width: parent.width
                    settings: root.localSettings
                }
            }

            // Downloads
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "Downloads"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopCard {
                    width: parent.width
                    title: "Offline downloads"

                    Row {
                        width: parent.width
                        spacing: 12

                        DesktopText {
                            width: Math.max(0, parent.width - downloadsButton.width - 12)
                            text: "See your downloads, the space they take and the folder they are saved in."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.cardForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopButton {
                            id: downloadsButton
                            objectName: "settingsDownloadsButton"
                            text: "Open Downloads"
                            size: "sm"
                            variant: "secondary"
                            onClicked: root.navigate("/downloads")
                        }
                    }
                }
            }

            // About
            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: "About"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                SettingsAboutSection {
                    id: aboutSection
                    objectName: "settingsAboutSection"
                    width: parent.width
                    showAdmin: root.isAdmin
                    onAdminRequested: {
                        root.adminRequested()
                        root.navigate("/admin")
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }
}
