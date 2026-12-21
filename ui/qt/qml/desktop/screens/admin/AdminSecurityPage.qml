import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import "security"

/**
 * Admin security surface with Users, Login Blocks and OAuth Clients tabs. Route access
 * requires an administrator role; super-admin-only actions are gated per server rules.
 */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "admin.security"
    property string title: "Security"
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string currentTab: "users"

    readonly property var tabModel: [
        { key: "users", label: "Users", icon: "users" },
        { key: "login-blocks", label: "Login Blocks", icon: "shield" },
        { key: "oauth-clients", label: "OAuth Clients", icon: "admin" }
    ]

    readonly property bool isAdmin: {
        if (!root.auth) return false;
        if (root.auth.isAdmin === true || root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            const role = String(roles[i]);
            if (role === "ROLE_ADMIN" || role === "ROLE_SUPER_ADMIN") return true;
        }
        if (typeof root.auth.hasRole === "function") {
            return root.auth.hasRole("ROLE_ADMIN") === true || root.auth.hasRole("ROLE_SUPER_ADMIN") === true;
        }
        return false;
    }

    property alias tabs: tabsBar
    property alias contentLoader: contentLoader
    property alias accessDeniedState: accessDeniedState
    property alias unavailableState: unavailableState

    function validTab(key) {
        return key === "users" || key === "login-blocks" || key === "oauth-clients";
    }

    function syncTabFromRoute() {
        if (!root.router || !root.router.query) return;
        const tab = root.router.query.tab !== undefined ? String(root.router.query.tab) : "";
        if (root.validTab(tab) && tab !== root.currentTab) root.currentTab = tab;
    }

    function selectTab(key) {
        const tab = String(key);
        if (!root.validTab(tab)) return;
        root.currentTab = tab;
        if (root.router && typeof root.router.replace === "function") {
            root.router.replace("/admin/security?tab=" + tab);
        }
    }

    function focusInitial() {
        if (root.contentLoader.item && typeof root.contentLoader.item.focusInitial === "function") {
            root.contentLoader.item.focusInitial();
        } else {
            root.forceActiveFocus();
        }
    }

    anchors.fill: parent
    focus: true

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() { root.syncTabFromRoute(); }
    }

    Component.onCompleted: root.syncTabFromRoute()

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background

        Column {
            anchors.fill: parent

            Item {
                width: parent.width
                height: 58

                DesktopText {
                    x: 24
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.title
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.foreground
                }
            }

            Item {
                width: parent.width
                height: 44

                DesktopTabs {
                    id: tabsBar
                    objectName: "adminSecurityTabs"
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.leftMargin: 24
                    anchors.rightMargin: 24
                    anchors.verticalCenter: parent.verticalCenter
                    model: root.tabModel
                    currentKey: root.currentTab
                    onTabSelected: function(key) { root.selectTab(key) }
                }

                Rectangle {
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.bottom: parent.bottom
                    height: 1
                    color: DesktopTheme.color.border
                }
            }

            Item {
                width: parent.width
                height: parent.height - 102

                DesktopEmptyState {
                    id: accessDeniedState
                    objectName: "adminSecurityAccessDenied"
                    anchors.fill: parent
                    visible: !root.isAdmin
                    title: "Administrator access required"
                    description: "This page is only available to administrator accounts."
                    iconName: "admin"
                }

                DesktopErrorState {
                    id: unavailableState
                    objectName: "adminSecurityUnavailableState"
                    anchors.fill: parent
                    visible: root.isAdmin && root.api === null
                    title: "Administrator API is not available"
                    message: "The desktop session is not connected to a server."
                    retryText: ""
                }

                Loader {
                    id: contentLoader
                    objectName: "adminSecurityContentLoader"
                    anchors.fill: parent
                    anchors.leftMargin: 24
                    anchors.rightMargin: 24
                    anchors.topMargin: 12
                    anchors.bottomMargin: 12
                    visible: root.isAdmin && root.api !== null
                    active: root.isAdmin && root.api !== null
                    sourceComponent: {
                        if (root.currentTab === "login-blocks") return loginBlocksComponent;
                        if (root.currentTab === "oauth-clients") return oauthClientsComponent;
                        return usersComponent;
                    }
                }
            }
        }
    }

    Component {
        id: usersComponent
        UsersTab {
            api: root.api
            auth: root.auth
        }
    }

    Component {
        id: loginBlocksComponent
        LoginBlocksTab {
            api: root.api
            auth: root.auth
        }
    }

    Component {
        id: oauthClientsComponent
        OAuthClientsTab {
            api: root.api
            auth: root.auth
        }
    }
}
