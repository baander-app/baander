import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell

/**
 * Desktop entry surface. Reads the optional `desktopAuth` context property: an account that is
 * signed in and has verified its address gets the shell; otherwise the optional `authComponent`
 * loads, or a sign-in placeholder is shown. The auth controller and QML flow are separate modules.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var uiMode: typeof uiModeController !== "undefined" ? uiModeController : null
    property Component authComponent: null
    /** Signed out, the files on this computer take the place of the sign-in. */
    property bool downloadsOpen: false

    readonly property bool authenticated: root.auth !== null && root.auth !== undefined
        && root.auth.authenticated === true
    /** The server refuses an account with an unverified address everything the shell shows. */
    readonly property bool admitted: root.authenticated && root.auth.awaitsVerification !== true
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
    readonly property alias emailDialog: emailDialog
    readonly property alias conflictDialog: conflictDialog

    onAdmittedChanged: if (root.admitted && desktopShell && desktopShell.ready) desktopShell.loadAccount()

    onAuthenticatedChanged: root.downloadsOpen = false
    Component.onCompleted: {
        if (!root.api || !root.auth || root.auth.hasServerUrl !== true) return;
        root.api.probeServer(function(live) {
            if (live) return;
            if (root.authenticated) desktopShell.replace("/downloads");
            else root.downloadsOpen = true;
        });
    }

    function switchToTv() { desktopShell.switchToTv(); }
    function switchToDesktop() { desktopShell.switchToDesktop(); }
    function notify(text, kind) { desktopShell.notify(text, kind); }
    function navigate(path) { desktopShell.navigate(path); }

    Loader {
        id: authLoader
        objectName: "desktopAuthLoader"
        anchors.fill: parent
        active: !root.admitted
        visible: active && !downloadsLoader.active
        sourceComponent: root.authComponent
    }

    Connections {
        target: authLoader.item
        ignoreUnknownSignals: true
        function onDownloadsRequested() { root.downloadsOpen = true; }
    }

    Loader {
        id: downloadsLoader
        objectName: "desktopSignedOutDownloads"
        anchors.fill: parent
        active: root.downloadsOpen && !root.authenticated
        sourceComponent: FocusScope {
            DownloadsPage {
                id: downloadsPage
                objectName: "signedOutDownloadsPage"
                controller: root.controller
                api: root.api
                onSignInRequested: root.downloadsOpen = false
                Component.onCompleted: focusInitial()
            }

            Connections {
                target: downloadsPage.downloads
                ignoreUnknownSignals: true
                function onActionFailed(message) { toasts.notify(message, "error"); }
            }

            DesktopToastOverlay {
                id: toasts
                anchors.fill: parent
            }
        }
    }

    FocusScope {
        id: authPlaceholder
        objectName: "desktopAuthPlaceholder"
        anchors.fill: parent
        visible: !root.admitted && root.authComponent === null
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
                    fontWeight: 700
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
        visible: root.admitted
        enabled: visible
        controller: root.controller
        uiMode: root.uiMode
        auth: root.auth
        api: root.api
        client: root.client
        isAdmin: root.isAdmin
    }

    Connections {
        target: desktopShell.notificationsPanel
        function onOpenRequested(path) { desktopShell.navigate(path); }
    }

    SettingsConflictDialog {
        id: conflictDialog
        objectName: "desktopLayoutConflictDialog"
        conflict: root.admitted ? desktopShell.preferencesSync.conflict : null
    }

    Connections {
        target: authLoader.item
        ignoreUnknownSignals: true
        function onChangeEmailRequested() { emailDialog.openDialog(); }
    }

    SettingsEmailDialog {
        id: emailDialog
        objectName: "desktopGateEmailDialog"
        client: root.client
        auth: root.auth
    }
}
