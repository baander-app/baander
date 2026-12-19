import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Shell

/**
 * Desktop entry surface. Reads the optional `desktopAuth` context property: when it reports
 * `authenticated === true` the shell is shown; otherwise the optional `authComponent` loads,
 * or a sign-in placeholder is shown. The auth controller and QML flow are separate modules.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var uiMode: typeof uiModeController !== "undefined" ? uiModeController : null
    property var playbackOverlay: null
    property Component authComponent: null

    readonly property bool authenticated: root.auth !== null && root.auth !== undefined
        && root.auth.authenticated === true
    readonly property bool isAdmin: {
        const auth = root.auth;
        if (!auth) return false;
        if (auth.isAdmin === true || auth.admin === true) return true;
        const roles = auth.roles !== undefined ? auth.roles
            : (auth.memberRoles !== undefined ? auth.memberRoles : null);
        if (roles && roles.length !== undefined) {
            for (let i = 0; i < roles.length; ++i) {
                if (/admin/i.test(String(roles[i]))) return true;
            }
        }
        if (auth.role !== undefined && /admin/i.test(String(auth.role))) return true;
        return false;
    }
    readonly property alias shell: desktopShell
    readonly property alias authLoader: authLoader
    readonly property alias authPlaceholder: authPlaceholder

    anchors.fill: parent

    function switchToTv() { desktopShell.switchToTv(); }
    function switchToDesktop() { desktopShell.switchToDesktop(); }
    function notify(text, kind) { desktopShell.notify(text, kind); }
    function navigate(path) { desktopShell.navigate(path); }

    Loader {
        id: authLoader
        objectName: "desktopAuthLoader"
        anchors.fill: parent
        active: !root.authenticated
        visible: active
        sourceComponent: root.authComponent
    }

    FocusScope {
        id: authPlaceholder
        objectName: "desktopAuthPlaceholder"
        anchors.fill: parent
        visible: !root.authenticated && root.authComponent === null
        enabled: visible

        Rectangle {
            anchors.fill: parent
            color: DesktopTheme.color.background
        }

        Column {
            anchors.centerIn: parent
            width: Math.min(460, parent.width - 48)
            spacing: 14

            Rectangle {
                anchors.horizontalCenter: parent.horizontalCenter
                width: 56
                height: 56
                radius: 14
                color: DesktopTheme.color.primary
                DesktopText {
                    anchors.centerIn: parent
                    text: "B"
                    typeRole: DesktopTheme.text.title
                    font.weight: 700
                    color: DesktopTheme.color.primaryForeground
                }
            }

            DesktopText {
                objectName: "desktopAuthPlaceholderTitle"
                width: parent.width
                text: "Sign in to Bånder"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.foreground
                horizontalAlignment: Text.AlignHCenter
            }

            DesktopText {
                objectName: "desktopAuthPlaceholderText"
                width: parent.width
                text: "Desktop sign-in is not connected yet. The desktop auth flow supplies this screen through DesktopRoot's authComponent."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                horizontalAlignment: Text.AlignHCenter
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }
    }

    DesktopShell {
        id: desktopShell
        objectName: "desktopShell"
        anchors.fill: parent
        visible: root.authenticated
        enabled: visible
        controller: root.controller
        uiMode: root.uiMode
        playbackOverlay: root.playbackOverlay
        auth: root.auth
        api: root.api
        isAdmin: root.isAdmin
    }
}
