import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Users tab: user list with filters and pagination, super-admin user management, guest
 * accounts with one-time setup links, per-user settings and library access.
 */
FocusScope {
    id: root
    property var client: null
    property var auth: null

    readonly property var users: usersRead.rows
    readonly property bool loading: usersRead.loading
    readonly property string errorText: usersRead.denied ? "" : usersRead.errorMessage
    readonly property bool listDenied: usersRead.denied
    readonly property int total: usersRead.total
    readonly property int limit: 50
    readonly property int offset: (usersRead.page - 1) * root.limit
    property string roleFilter: ""
    property string statusFilter: ""
    /** Super admins always may; other admins only while the server's settings allow it. */
    readonly property bool canCreateUsers: root.isSuperAdmin
        || (permissionRead.value !== null && permissionRead.value.createUsers === true)
    property string actionNotice: ""
    property string actionError: ""

    property string createEmail: ""
    property string createName: ""
    property string createPassword: ""
    property string createRole: "ROLE_USER"
    property bool createBusy: false
    property string createError: ""

    property string guestName: ""
    property string guestExpiry: "day"
    property var guestSelectedLibraries: []
    readonly property var guestLibraries: guestLibrariesRead.rows
    readonly property bool guestLibrariesLoading: guestLibrariesRead.loading
    readonly property string guestLibrariesError: guestLibrariesRead.errorMessage
    property bool guestBusy: false
    property string guestError: ""
    property var guestSetupLink: null

    property var editTarget: null
    property string editEmail: ""
    property string editName: ""
    property var editLanguageSetting: null
    property string editLanguageSelection: "__server_default__"
    property bool editSettingsLoading: false
    property string editSettingsError: ""
    property bool editBusy: false
    property string editError: ""

    property var rolesTarget: null
    property bool rolesAdmin: false
    property bool rolesSuperAdmin: false
    property bool rolesBusy: false
    property string rolesError: ""

    property var librariesTarget: null
    /** What was chosen for a library and is not saved yet, by its id. */
    property var libraryChoices: ({})
    readonly property var libraryAccessRows: accessRead.rows.map(row => {
        const chosen = root.libraryChoices[row.libraryId];
        return Object.assign({}, row, { checked: chosen === undefined ? row.granted : chosen });
    })
    readonly property bool librariesLoading: accessRead.loading
    readonly property string librariesError: accessRead.errorMessage
    property bool librariesSaving: false
    property string librariesSaveError: ""

    property var resetPasswordTarget: null
    property string resetPasswordValue: ""
    property string resetPasswordConfirm: ""
    property bool resetPasswordBusy: false
    property string resetPasswordError: ""

    property var resetTotpTarget: null
    property bool resetTotpBusy: false
    property string resetTotpError: ""

    property var deleteTarget: null
    property bool deleteBusy: false
    property string deleteError: ""

    property var extendTarget: null
    property string extendExpiry: "week"
    property bool extendBusy: false
    property string extendError: ""

    property var setupLinkTarget: null
    property bool setupLinkBusy: false
    property string setupLinkError: ""
    property var setupLinkResult: null
    property string copyStatus: ""

    property var toggleTarget: null
    property bool toggleBusy: false
    property string toggleError: ""

    property var settingsTarget: null
    readonly property var userSettings: settingsRead.rows.map(setting => root.savedSettings[setting.key] || setting)
    readonly property bool settingsLoading: settingsRead.loading
    readonly property string settingsError: root.settingsWriteError.length > 0 ? root.settingsWriteError : settingsRead.errorMessage
    property string settingsWriteError: ""
    property string settingsNotice: ""
    property string settingsBusyKey: ""
    /** A setting as the server has it since it was saved here, by its key, until the settings are read again. */
    property var savedSettings: ({})
    /** What was typed for a setting and is not saved yet, by its key. */
    property var settingDrafts: ({})

    readonly property bool isSuperAdmin: root.auth !== null && root.auth.isSuperAdmin === true

    property alias roleFilterCombo: roleFilterCombo
    property alias statusFilterCombo: statusFilterCombo
    property alias createUserButton: createUserButton
    property alias createGuestButton: createGuestButton
    property alias userRepeater: userRepeater
    property alias previousButton: previousButton
    property alias nextButton: nextButton

    property alias createDialog: createDialog
    property alias createGuestDialog: createGuestDialog
    property alias editDialog: editDialog
    property alias rolesDialog: rolesDialog
    property alias librariesDialog: librariesDialog
    property alias resetPasswordDialog: resetPasswordDialog
    property alias resetTotpDialog: resetTotpDialog
    property alias deleteDialog: deleteDialog
    property alias extendDialog: extendDialog
    property alias setupLinkDialog: setupLinkDialog
    property alias toggleDialog: toggleDialog
    property alias settingsDialog: settingsDialog

    function formatDate(iso) {
        return DesktopRelativeTime.date(iso) || "—";
    }

    function formatDateTime(iso) {
        if (!iso) return "—";
        const date = new Date(iso);
        return isNaN(date.getTime()) ? String(iso) : date.toLocaleString();
    }

    function roleVariant(role) {
        if (role === "ROLE_SUPER_ADMIN") return "warning";
        if (role === "ROLE_ADMIN") return "info";
        return "default";
    }

    function guestBadgeText(user) {
        if (!user) return "Guest";
        if (user.guestExpiresAt === null || user.guestExpiresAt === undefined) return "Guest · no expiry";
        return "Guest until " + root.formatDateTime(user.guestExpiresAt);
    }

    readonly property bool busy: root.createBusy || root.guestBusy || root.editBusy || root.rolesBusy || root.resetPasswordBusy
        || root.resetTotpBusy || root.deleteBusy || root.extendBusy || root.setupLinkBusy || root.toggleBusy

    ClientRead {
        id: usersRead
        client: root.client
        name: "admin.users"
        parameters: ({
            limit: root.limit,
            role: root.roleFilter.length > 0 ? root.roleFilter : null,
            disabled: root.statusFilter.length > 0 ? root.statusFilter === "disabled" : null
        })
        held: root.busy
    }
    ClientRead {
        id: permissionRead
        client: root.client
        name: root.isSuperAdmin ? "" : "admin.userPermissions"
    }
    ClientRead {
        id: guestLibrariesRead
        client: root.client
        active: false
        name: "library.libraries"
        held: !createGuestDialog.opened
    }
    ClientRead {
        id: accessRead
        client: root.client
        active: root.librariesTarget !== null
        name: "admin.libraryAccess"
        parameters: ({ userId: root.librariesTarget !== null ? root.librariesTarget.publicId : null })
        held: !librariesDialog.opened || root.librariesSaving || root.libraryAccessRows.some(row => row.checked !== row.granted)
    }
    ClientRead {
        id: settingsRead
        client: root.client
        active: root.settingsTarget !== null
        name: "admin.userSettings"
        parameters: ({ publicId: root.settingsTarget !== null ? root.settingsTarget.publicId : null })
        held: !settingsDialog.opened || root.settingsBusyKey.length > 0
            || root.userSettings.some(setting => root.draftOf(setting) !== String(setting.value))
        onChanged: root.savedSettings = ({})
    }
    DialogActions { id: actions; client: root.client; page: root }
    DesktopRowModel { id: userRows; items: root.users }
    DesktopRowModel { id: settingRows; items: root.settingsLoading ? [] : root.userSettings; keyField: "key" }

    function reloadUsers() { usersRead.retry(); }

    function setRoleFilter(value) {
        if (root.roleFilter === value) return;
        usersRead.page = 1;
        root.roleFilter = value;
    }

    function setStatusFilter(value) {
        if (root.statusFilter === value) return;
        usersRead.page = 1;
        root.statusFilter = value;
    }

    function nextPage() {
        if (usersRead.page < usersRead.pages) usersRead.page += 1;
    }

    function previousPage() {
        if (usersRead.page > 1) usersRead.page -= 1;
    }

    function succeeded(notice) {
        root.actionNotice = notice;
        root.actionError = "";
    }

    function succeededAndRead(notice) {
        root.succeeded(notice);
        usersRead.refresh();
    }

    // Create user
    function openCreate() {
        root.createEmail = "";
        root.createName = "";
        root.createPassword = "";
        root.createRole = "ROLE_USER";
        root.createBusy = false;
        root.createError = "";
        createDialog.open();
    }

    function submitCreate() {
        actions.run(createDialog, "create", "users.create", {
            email: root.createEmail,
            name: root.createName,
            password: root.createPassword,
            roles: [root.isSuperAdmin ? root.createRole : "ROLE_USER"]
        }, () => root.succeededAndRead("User created."));
    }

    // Create guest
    function openCreateGuest() {
        root.guestName = "";
        root.guestExpiry = "day";
        root.guestSelectedLibraries = [];
        root.guestBusy = false;
        root.guestError = "";
        root.guestSetupLink = null;
        root.copyStatus = "";
        createGuestDialog.open();
        // Every guest begins with another read.
        guestLibrariesRead.active = false;
        guestLibrariesRead.active = true;
    }

    function guestLibrarySelected(publicId) {
        return root.guestSelectedLibraries.indexOf(String(publicId)) >= 0;
    }

    function toggleGuestLibrary(publicId, checked) {
        const id = String(publicId);
        const next = [];
        for (let i = 0; i < root.guestSelectedLibraries.length; ++i) {
            if (String(root.guestSelectedLibraries[i]) !== id) next.push(String(root.guestSelectedLibraries[i]));
        }
        if (checked) next.push(id);
        root.guestSelectedLibraries = next;
    }

    function closeGuestDialog() {
        root.guestSetupLink = null;
        createGuestDialog.close();
    }

    function copyText(value) {
        clipboardHelper.text = String(value || "");
        clipboardHelper.selectAll();
        clipboardHelper.copy();
        // The field would keep a link that opens the guest's account.
        clipboardHelper.clear();
        root.copyStatus = "Copied to the clipboard.";
    }

    function submitCreateGuest() {
        actions.run(createGuestDialog, "guest", "users.createGuest", {
            name: root.guestName,
            expiry: root.guestExpiry,
            libraries: root.guestSelectedLibraries
        }, function(created) {
            root.guestSetupLink = created;
            root.copyStatus = "";
            root.succeededAndRead("Guest account created.");
            actions.reopen(createGuestDialog);
        });
    }

    // Edit user / language
    function openEdit(user) {
        if (!user) return;
        root.editTarget = user;
        root.editEmail = user.email !== null && user.email !== undefined ? String(user.email) : "";
        root.editName = String(user.name || "");
        root.editLanguageSetting = null;
        root.editLanguageSelection = "__server_default__";
        root.editSettingsLoading = true;
        root.editSettingsError = "";
        root.editBusy = false;
        root.editError = "";
        editDialog.open();
        actions.call("admin.userSettings", { publicId: user.publicId }, function(answer) {
            if (root.editTarget !== user) return;
            root.editSettingsLoading = false;
            root.editSettingsError = answer.error;
            const language = answer.ok ? answer.value.rows.find(setting => setting.key === "language") : undefined;
            if (language === undefined) return;
            root.editLanguageSetting = language;
            if (language.choice !== null) root.editLanguageSelection = language.choice;
        });
    }

    function submitEdit() {
        if (!root.isSuperAdmin || !root.editTarget) return;
        actions.run(editDialog, "edit", "users.update", {
            user: root.editTarget,
            name: root.editName,
            email: root.editEmail,
            languageSetting: root.editLanguageSetting,
            language: root.editLanguageSelection === "__server_default__" ? null : root.editLanguageSelection
        }, () => root.succeededAndRead("User updated."));
    }

    // Roles
    function openAssignRoles(user) {
        if (!user) return;
        root.rolesTarget = user;
        root.rolesAdmin = user.admin === true;
        root.rolesSuperAdmin = user.superAdmin === true;
        root.rolesBusy = false;
        root.rolesError = "";
        rolesDialog.open();
    }

    function submitRoles() {
        if (!root.rolesTarget) return;
        actions.run(rolesDialog, "roles", "users.setRoles", {
            publicId: root.rolesTarget.publicId,
            admin: root.rolesAdmin,
            superAdmin: root.rolesSuperAdmin
        }, () => root.succeededAndRead("Roles saved."));
    }

    // Library access
    function openLibraries(user) {
        if (!user) return;
        root.libraryChoices = ({});
        // Another target begins another read, also for the same user.
        root.librariesTarget = null;
        root.librariesTarget = user;
        root.librariesSaving = false;
        root.librariesSaveError = "";
        librariesDialog.open();
    }

    function toggleLibraryAccess(libraryId, checked) {
        root.libraryChoices = Object.assign({}, root.libraryChoices, { [libraryId]: checked === true });
    }

    function submitLibraries() {
        if (root.librariesSaving || !root.librariesTarget) return;
        const changes = root.libraryAccessRows.filter(row => row.checked !== row.granted);
        if (changes.length === 0) return;
        const target = root.librariesTarget;
        root.librariesSaving = true;
        root.librariesSaveError = "";
        actions.call("users.setLibraries", {
            userId: target.publicId,
            libraries: changes.map(row => ({ libraryId: row.libraryId, name: row.name, granted: row.checked }))
        }, function(answer) {
            if (root.librariesTarget !== target) return;
            root.librariesSaving = false;
            if (answer.ok) {
                root.libraryChoices = ({});
                root.succeeded("Library access saved.");
            } else {
                root.librariesSaveError = answer.error;
                actions.reopen(librariesDialog);
            }
        });
    }

    // Reset password
    function openResetPassword(user) {
        if (!user) return;
        root.resetPasswordTarget = user;
        root.resetPasswordValue = "";
        root.resetPasswordConfirm = "";
        root.resetPasswordBusy = false;
        root.resetPasswordError = "";
        resetPasswordDialog.open();
    }

    function submitResetPassword() {
        if (!root.resetPasswordTarget) return;
        actions.run(resetPasswordDialog, "resetPassword", "users.resetPassword", {
            publicId: root.resetPasswordTarget.publicId,
            password: root.resetPasswordValue,
            confirmation: root.resetPasswordConfirm
        }, answer => root.succeeded(answer && answer.message ? answer.message : "Password reset"));
    }

    // Reset TOTP
    function openResetTotp(user) {
        if (!user) return;
        root.resetTotpTarget = user;
        root.resetTotpBusy = false;
        root.resetTotpError = "";
        resetTotpDialog.open();
    }

    function submitResetTotp() {
        if (!root.resetTotpTarget) return;
        actions.run(resetTotpDialog, "resetTotp", "users.resetTotp", { publicId: root.resetTotpTarget.publicId },
                    () => root.succeededAndRead("TOTP is off."));
    }

    // Verify email
    function verifyUserEmail(user) {
        if (!user) return;
        root.actionError = "";
        actions.call("users.verifyEmail", { publicId: user.publicId }, function(answer) {
            if (answer.ok) root.succeededAndRead("Email marked verified.");
            else root.actionError = answer.error;
        });
    }

    // Delete user
    function openDelete(user) {
        if (!user) return;
        root.deleteTarget = user;
        root.deleteBusy = false;
        root.deleteError = "";
        deleteDialog.open();
    }

    function submitDelete() {
        if (!root.deleteTarget) return;
        actions.run(deleteDialog, "delete", "users.delete", { publicId: root.deleteTarget.publicId },
                    () => root.succeededAndRead("User deleted."));
    }

    // Extend guest
    function openExtend(user) {
        if (!user) return;
        root.extendTarget = user;
        root.extendExpiry = "week";
        root.extendBusy = false;
        root.extendError = "";
        extendDialog.open();
    }

    function submitExtend() {
        if (!root.extendTarget) return;
        actions.run(extendDialog, "extend", "users.extendGuest", { publicId: root.extendTarget.publicId, expiry: root.extendExpiry },
                    () => root.succeededAndRead("Guest account extended."));
    }

    // New setup link
    function openSetupLink(user) {
        if (!user) return;
        root.setupLinkTarget = user;
        root.setupLinkBusy = false;
        root.setupLinkError = "";
        root.setupLinkResult = null;
        root.copyStatus = "";
        setupLinkDialog.open();
    }

    function submitSetupLink() {
        if (!root.setupLinkTarget) return;
        actions.run(setupLinkDialog, "setupLink", "users.renewSetupLink", { publicId: root.setupLinkTarget.publicId }, function(renewed) {
            root.setupLinkResult = renewed;
            root.copyStatus = "";
            actions.reopen(setupLinkDialog);
        });
    }

    // Enable/disable
    function openToggle(user) {
        if (!user) return;
        root.toggleTarget = user;
        root.toggleBusy = false;
        root.toggleError = "";
        toggleDialog.open();
    }

    function submitToggle() {
        if (!root.toggleTarget) return;
        const disabling = root.toggleTarget.disabled !== true;
        actions.run(toggleDialog, "toggle", disabling ? "users.disable" : "users.enable", { publicId: root.toggleTarget.publicId },
                    () => root.succeededAndRead(disabling ? "User disabled." : "User enabled."));
    }

    // Party hosting permission
    function toggleHosting(user) {
        if (!user) return;
        root.actionError = "";
        actions.call("users.toggleHosting", { publicId: user.publicId }, function(answer) {
            if (!answer.ok) root.actionError = answer.error;
            else root.succeeded(String(user.name || "This user") + (answer.value.mayHost ? " may host parties now." : " may no longer host parties."));
        });
    }

    // Per-user settings
    function openSettings(user) {
        if (!user) return;
        root.settingsWriteError = "";
        root.settingsNotice = "";
        root.settingsBusyKey = "";
        root.settingDrafts = ({});
        root.savedSettings = ({});
        root.settingsTarget = null;
        root.settingsTarget = user;
        settingsDialog.open();
    }

    function draftOf(setting) {
        const draft = root.settingDrafts[setting.key];
        return draft === undefined ? String(setting.value) : draft;
    }

    function writeSetting(setting, name, parameters, notice) {
        if (!setting || !root.settingsTarget || root.settingsBusyKey.length > 0) return;
        const target = root.settingsTarget;
        root.settingsBusyKey = setting.key;
        root.settingsWriteError = "";
        root.settingsNotice = "";
        actions.call(name, Object.assign({ publicId: target.publicId }, parameters), function(answer) {
            if (root.settingsTarget !== target) return;
            if (answer.ok) {
                root.savedSettings = Object.assign({}, root.savedSettings, { [setting.key]: answer.value });
                root.settingDrafts = Object.assign({}, root.settingDrafts, { [setting.key]: undefined });
                root.settingsNotice = String(setting.label || setting.key) + notice;
            } else {
                root.settingsWriteError = answer.error;
            }
            root.settingsBusyKey = "";
        });
    }

    function setSettingValue(setting, value) {
        root.writeSetting(setting, "users.setSetting", Object.assign({}, setting, { value: value }), " saved.");
    }

    function resetSetting(setting) {
        root.writeSetting(setting, "users.resetSetting", { key: setting.key }, " reset.");
    }

    /** Typing the saved value again leaves no draft behind. */
    function setDraftText(key, value) {
        const saved = root.userSettings.find(setting => setting.key === key);
        const kept = saved !== undefined && String(saved.value) === value ? undefined : value;
        root.settingDrafts = Object.assign({}, root.settingDrafts, { [key]: kept });
    }

    function submitDraftSetting(setting) {
        if (setting) root.setSettingValue(setting, root.draftOf(setting));
    }

    TextEdit {
        id: clipboardHelper
        visible: false
        width: 1
        height: 1
        text: ""
    }

    Item {
        anchors.fill: parent

        Column {
            id: headerColumn
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            spacing: 8

            Row {
                anchors.right: parent.right
                spacing: 8
                visible: root.canCreateUsers

                DesktopButton {
                    id: createGuestButton
                    objectName: "createGuestButton"
                    visible: root.isSuperAdmin
                    text: "Create Guest"
                    size: "sm"
                    variant: "outline"
                    onClicked: root.openCreateGuest()
                }

                DesktopButton {
                    id: createUserButton
                    objectName: "createUserButton"
                    text: "Create User"
                    iconName: "plus"
                    size: "sm"
                    variant: "primary"
                    onClicked: root.openCreate()
                }
            }

            Flow {
                width: parent.width
                spacing: 8

                DesktopComboBox {
                    id: roleFilterCombo
                    objectName: "userRoleFilter"
                    accessibleName: "Role"
                    width: Math.min(170, parent.width)
                    options: [
                        { label: "All Roles", value: "" },
                        { label: "User", value: "ROLE_USER" },
                        { label: "Admin", value: "ROLE_ADMIN" },
                        { label: "Super Admin", value: "ROLE_SUPER_ADMIN" }
                    ]
                    value: root.roleFilter
                    onOptionSelected: function(optionValue) { root.setRoleFilter(optionValue) }
                }

                DesktopComboBox {
                    id: statusFilterCombo
                    objectName: "userStatusFilter"
                    accessibleName: "Status"
                    width: Math.min(170, parent.width)
                    options: [
                        { label: "All Status", value: "" },
                        { label: "Active", value: "active" },
                        { label: "Disabled", value: "disabled" }
                    ]
                    value: root.statusFilter
                    onOptionSelected: function(optionValue) { root.setStatusFilter(optionValue) }
                }

                DesktopText {
                    text: root.total > 0 ? root.total + (root.total === 1 ? " user" : " users") : ""
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
            }

            DesktopText {
                width: parent.width
                visible: root.actionNotice.length > 0
                text: root.actionNotice
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.success
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                visible: root.actionError.length > 0
                text: root.actionError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        Item {
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            anchors.topMargin: headerColumn.height + 10
            anchors.bottom: paginationRow.top
            anchors.bottomMargin: 8

            DesktopEmptyState {
                anchors.fill: parent
                visible: root.listDenied
                title: "Admins cannot view the user list on this server."
                description: "A super admin can allow it in Settings."
                iconName: "shield"
            }

            DesktopSkeleton {
                visible: root.loading && !root.listDenied
                width: parent.width
                height: 84
            }

            DesktopErrorState {
                anchors.fill: parent
                visible: !root.loading && !root.listDenied && root.errorText.length > 0
                title: "Unable to load users"
                message: root.errorText
                retryText: "Retry"
                onRetryRequested: root.reloadUsers()
            }

            DesktopEmptyState {
                anchors.fill: parent
                visible: !root.loading && !root.listDenied && root.errorText.length === 0 && root.users.length === 0
                title: "No users found."
                description: ""
                iconName: "users"
            }

            DesktopScrollArea {
                anchors.fill: parent
                visible: !root.loading && !root.listDenied && root.errorText.length === 0 && root.users.length > 0

                Column {
                    width: parent.width
                    spacing: 8
                    topPadding: 4
                    bottomPadding: 12

                    Repeater {
                        id: userRepeater
                        model: userRows
                        delegate: Rectangle {
                            readonly property var user: JSON.parse(model.json)
                            readonly property bool isGuest: user.guest === true
                            width: parent.width
                            height: userColumn.implicitHeight + 24
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: userColumn
                                x: 12
                                y: 12
                                width: parent.width - 24
                                spacing: 8

                                Column {
                                    width: parent.width
                                    spacing: 4

                                    DesktopText {
                                        width: parent.width
                                        text: user.email === null || user.email === undefined
                                            ? "No email" : String(user.email)
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: String(user.name || "") + " · Created " + root.formatDate(user.createdAt)
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }

                                    Flow {
                                        id: userBadges
                                        width: parent.width
                                        spacing: 4
                                        Repeater {
                                            model: user.roles ? user.roles : []
                                            delegate: DesktopBadge {
                                                text: user.roleLabels[index]
                                                variant: root.roleVariant(modelData)
                                            }
                                        }
                                        DesktopBadge {
                                            visible: isGuest
                                            text: root.guestBadgeText(user)
                                            variant: "outline"
                                        }
                                        DesktopBadge {
                                            text: user.disabled ? "Disabled" : "Active"
                                            variant: user.disabled ? "danger" : "success"
                                        }
                                    }
                                }

                                Flow {
                                    width: parent.width
                                    spacing: 6

                                    DesktopButton {
                                        objectName: "userEditButton-" + String(user.publicId)
                                        text: root.isSuperAdmin ? "Edit" : "View"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openEdit(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userRolesButton-" + String(user.publicId)
                                        text: "Roles"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openAssignRoles(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userLibrariesButton-" + String(user.publicId)
                                        text: "Library access"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openLibraries(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userResetPasswordButton-" + String(user.publicId)
                                        text: "Reset password"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openResetPassword(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userResetTotpButton-" + String(user.publicId)
                                        text: "Reset TOTP"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openResetTotp(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userVerifyEmailButton-" + String(user.publicId)
                                        text: "Verify email"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.verifyUserEmail(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userSettingsButton-" + String(user.publicId)
                                        text: "Settings"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openSettings(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin && isGuest
                                        objectName: "userExtendButton-" + String(user.publicId)
                                        text: "Extend"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openExtend(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin && isGuest
                                        objectName: "userSetupLinkButton-" + String(user.publicId)
                                        text: "New setup link"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openSetupLink(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin && !isGuest
                                        objectName: "userHostingButton-" + String(user.publicId)
                                        text: "Toggle party hosting"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.toggleHosting(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userToggleButton-" + String(user.publicId)
                                        text: user.disabled ? "Enable" : "Disable"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openToggle(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userDeleteButton-" + String(user.publicId)
                                        text: "Delete"
                                        Accessible.name: text + ": " + String(user.email || user.name || "")
                                        size: "sm"
                                        variant: "destructive"
                                        onClicked: root.openDelete(user)
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        RowLayout {
            id: paginationRow
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.bottom: parent.bottom
            height: DesktopTheme.scaled(34)
            spacing: 8

            DesktopText {
                Layout.alignment: Qt.AlignVCenter
                text: root.total > 0 && root.users.length > 0
                    ? (root.offset + 1) + "–" + (root.offset + root.users.length) + " of " + root.total : ""
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }

            Item { Layout.fillWidth: true; height: 1 }

            DesktopButton {
                id: previousButton
                objectName: "usersPreviousButton"
                Layout.alignment: Qt.AlignVCenter
                text: "Previous"
                size: "sm"
                variant: "outline"
                enabled: !root.loading && root.offset > 0
                onClicked: root.previousPage()
            }

            DesktopButton {
                id: nextButton
                objectName: "usersNextButton"
                Layout.alignment: Qt.AlignVCenter
                text: "Next"
                size: "sm"
                variant: "outline"
                enabled: !root.loading && root.total > 0 && root.offset + root.limit < root.total
                onClicked: root.nextPage()
            }
        }
    }

    // Create user dialog
    DesktopDialog {
        id: createDialog
        objectName: "createUserDialog"
        title: "Create User"
        message: "Add a new user account."
        confirmText: root.createBusy ? "Creating..." : "Create"
        danger: false

        Binding {
            target: createDialog.confirmButton
            property: "enabled"
            value: !root.createBusy
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.createError.length > 0
                    text: root.createError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopTextField {
                    objectName: "createUserEmailField"
                    width: parent.width
                    label: "Email"
                    text: root.createEmail
                    onTextChanged: if (text !== root.createEmail) root.createEmail = text
                }

                DesktopTextField {
                    objectName: "createUserNameField"
                    width: parent.width
                    label: "Name"
                    text: root.createName
                    onTextChanged: if (text !== root.createName) root.createName = text
                }

                DesktopTextField {
                    objectName: "createUserPasswordField"
                    width: parent.width
                    label: "Password"
                    echoMode: TextInput.Password
                    text: root.createPassword
                    onTextChanged: if (text !== root.createPassword) root.createPassword = text
                }

                DesktopComboBox {
                    visible: root.isSuperAdmin
                    objectName: "createUserRoleCombo"
                    width: parent.width
                    label: "Role"
                    options: [
                        { label: "User", value: "ROLE_USER" },
                        { label: "Admin", value: "ROLE_ADMIN" },
                        { label: "Super Admin", value: "ROLE_SUPER_ADMIN" }
                    ]
                    value: root.createRole
                    onOptionSelected: function(optionValue) { root.createRole = optionValue }
                }
            }
        }

        onAccepted: root.submitCreate()
    }

    // Create guest dialog
    DesktopDialog {
        id: createGuestDialog
        objectName: "createGuestDialog"
        title: root.guestSetupLink !== null ? "Guest account created" : "Create Guest"
        message: root.guestSetupLink !== null ? "Send this one-time setup link to the guest." : "Create a temporary guest account."
        confirmText: root.guestSetupLink !== null ? "Done" : (root.guestBusy ? "Creating..." : "Create guest")
        showCancel: root.guestSetupLink === null
        danger: false

        Binding {
            target: createGuestDialog.confirmButton
            property: "enabled"
            value: root.guestSetupLink !== null || !root.guestBusy
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.guestError.length > 0
                    text: root.guestError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Column {
                    width: parent.width
                    spacing: 8
                    visible: root.guestSetupLink !== null

                    DesktopText {
                        width: parent.width
                        text: root.guestSetupLink && root.guestSetupLink.user
                            ? String(root.guestSetupLink.user.name || "") : ""
                        typeRole: DesktopTheme.text.body
                        color: DesktopTheme.color.foreground
                    }

                    DesktopTextField {
                        objectName: "guestSetupUrlField"
                        accessibleName: "Setup link"
                        width: parent.width
                        readOnly: true
                        text: root.guestSetupLink ? String(root.guestSetupLink.setupUrl || "") : ""
                    }

                    Row {
                        spacing: 8
                        DesktopButton {
                            text: "Copy link"
                            size: "sm"
                            variant: "outline"
                            onClicked: root.copyText(root.guestSetupLink ? root.guestSetupLink.setupUrl : "")
                        }
                        DesktopText {
                            text: root.copyStatus
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }
                    }

                    DesktopText {
                        width: parent.width
                        text: "This link works once and expires " + root.formatDateTime(
                            root.guestSetupLink ? root.guestSetupLink.setupLinkExpiresAt : null) + "."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }

                Column {
                    width: parent.width
                    spacing: 8
                    visible: root.guestSetupLink === null

                    DesktopTextField {
                        objectName: "createGuestNameField"
                        width: parent.width
                        label: "Name"
                        text: root.guestName
                        onTextChanged: if (text !== root.guestName) root.guestName = text
                    }

                    DesktopComboBox {
                        objectName: "createGuestExpiryCombo"
                        width: parent.width
                        label: "Expiry"
                        options: [
                            { label: "One day", value: "day" },
                            { label: "One week", value: "week" },
                            { label: "One month", value: "month" },
                            { label: "Never", value: "never" }
                        ]
                        value: root.guestExpiry
                        onOptionSelected: function(optionValue) { root.guestExpiry = optionValue }
                    }

                    DesktopText {
                        text: "Libraries"
                        typeRole: DesktopTheme.text.label
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.guestLibrariesLoading
                        text: "Loading libraries..."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    RowLayout {
                        width: parent.width
                        spacing: 8
                        visible: !root.guestLibrariesLoading && root.guestLibrariesError.length > 0
                        DesktopText {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 0
                            text: root.guestLibrariesError
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                        DesktopButton {
                            objectName: "guestLibrariesRetry"
                            Layout.alignment: Qt.AlignTop
                            text: "Retry"
                            size: "sm"
                            variant: "ghost"
                            onClicked: guestLibrariesRead.retry()
                        }
                    }

                    DesktopText {
                        width: parent.width
                        visible: !root.guestLibrariesLoading && root.guestLibrariesError.length === 0
                            && root.guestLibraries.length === 0
                        text: "No libraries configured."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    Repeater {
                        model: root.guestLibrariesLoading ? [] : root.guestLibraries
                        delegate: DesktopCheckBox {
                            readonly property var libraryEntry: modelData
                            width: parent.width
                            text: String(libraryEntry.name || "")
                            checked: root.guestLibrarySelected(libraryEntry.publicId)
                            onToggled: function(checked) { root.toggleGuestLibrary(libraryEntry.publicId, checked) }
                        }
                    }
                }
            }
        }

        onAccepted: {
            if (root.guestSetupLink !== null) root.closeGuestDialog();
            else root.submitCreateGuest();
        }
        onRejected: root.guestSetupLink = null
    }

    // Edit / view user dialog
    DesktopDialog {
        id: editDialog
        objectName: "editUserDialog"
        title: root.isSuperAdmin ? "Edit User" : "User Details"
        message: root.editTarget ? (root.isSuperAdmin ? "Update name, email and language for "
            + root.editTarget.label
            : "Name, email and language of " + root.editTarget.label
            + ". Only super admins can change them.") : ""
        confirmText: root.isSuperAdmin ? (root.editBusy ? "Saving..." : "Save") : "Close"
        cancelText: root.isSuperAdmin ? "Cancel" : "Close"
        showCancel: root.isSuperAdmin
        danger: false

        Binding {
            target: editDialog.confirmButton
            property: "enabled"
            value: !root.editBusy
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.editError.length > 0
                    text: root.editError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopTextField {
                    objectName: "editUserEmailField"
                    width: parent.width
                    label: "Email"
                    readOnly: !root.isSuperAdmin
                    text: root.editEmail
                    onTextChanged: if (text !== root.editEmail) root.editEmail = text
                }

                DesktopTextField {
                    objectName: "editUserNameField"
                    width: parent.width
                    label: "Name"
                    readOnly: !root.isSuperAdmin
                    text: root.editName
                    onTextChanged: if (text !== root.editName) root.editName = text
                }

                DesktopText {
                    width: parent.width
                    visible: root.editSettingsLoading
                    text: "Loading language…"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopText {
                    width: parent.width
                    visible: !root.editSettingsLoading && root.editSettingsError.length > 0
                    text: "Unable to load the language. " + root.editSettingsError
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopComboBox {
                    visible: !root.editSettingsLoading && root.editSettingsError.length === 0
                        && root.editLanguageSetting !== null
                    objectName: "editUserLanguageCombo"
                    width: parent.width
                    label: "Language"
                    enabled: root.isSuperAdmin
                    options: {
                        const items = [{ label: "Server default", value: "__server_default__" }];
                        const setting = root.editLanguageSetting;
                        if (setting && setting.options) {
                            for (let i = 0; i < setting.options.length; ++i) {
                                items.push({
                                    label: String(setting.options[i].label || setting.options[i].value),
                                    value: String(setting.options[i].value)
                                });
                            }
                        }
                        return items;
                    }
                    value: root.editLanguageSelection
                    onOptionSelected: function(optionValue) { root.editLanguageSelection = optionValue }
                }
            }
        }

        onAccepted: if (root.isSuperAdmin) root.submitEdit()
    }

    // Roles dialog
    DesktopDialog {
        id: rolesDialog
        objectName: "assignRolesDialog"
        title: "Assign Roles"
        message: root.rolesTarget ? "Set roles for "
            + root.rolesTarget.label + "." : ""
        confirmText: root.rolesBusy ? "Saving..." : "Save Roles"
        danger: false

        Binding {
            target: rolesDialog.confirmButton
            property: "enabled"
            value: !root.rolesBusy
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.rolesError.length > 0
                    text: root.rolesError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopCheckBox {
                    objectName: "roleUserCheck"
                    width: parent.width
                    text: "USER (always assigned)"
                    checked: true
                    enabled: false
                }

                DesktopCheckBox {
                    objectName: "roleAdminCheck"
                    width: parent.width
                    text: "ADMIN"
                    checked: root.rolesAdmin
                    onToggled: function(checked) { root.rolesAdmin = checked }
                }

                DesktopCheckBox {
                    objectName: "roleSuperAdminCheck"
                    width: parent.width
                    text: "SUPER ADMIN — Grants full system access"
                    checked: root.rolesSuperAdmin
                    onToggled: function(checked) { root.rolesSuperAdmin = checked }
                }
            }
        }

        onAccepted: root.submitRoles()
    }

    // Library access dialog
    DesktopDialog {
        id: librariesDialog
        objectName: "userLibraryAccessDialog"
        title: "Library access"
        message: root.librariesTarget ? "Choose the libraries "
            + root.librariesTarget.label + " can see." : ""
        confirmText: root.librariesSaving ? "Saving..." : "Save"
        danger: false

        Binding {
            target: librariesDialog.confirmButton
            property: "enabled"
            value: !root.librariesSaving && !root.librariesLoading
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.librariesLoading
                    text: "Loading libraries…"
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                RowLayout {
                    width: parent.width
                    spacing: 8
                    visible: !root.librariesLoading && root.librariesError.length > 0
                    DesktopText {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        text: root.librariesError
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                    DesktopButton {
                        Layout.alignment: Qt.AlignTop
                        text: "Retry"
                        size: "sm"
                        variant: "ghost"
                        onClicked: accessRead.retry()
                    }
                }

                DesktopText {
                    width: parent.width
                    visible: !root.librariesLoading && root.librariesError.length === 0 && root.libraryAccessRows.length === 0
                    text: "There are no libraries yet."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopText {
                    width: parent.width
                    visible: root.librariesSaveError.length > 0
                    text: root.librariesSaveError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Repeater {
                    model: root.librariesLoading ? [] : root.libraryAccessRows
                    delegate: DesktopCheckBox {
                        readonly property var accessRow: modelData
                        width: parent.width
                        text: String(accessRow.name || "")
                        checked: accessRow.checked === true
                        enabled: !root.librariesSaving
                        onToggled: function(checked) { root.toggleLibraryAccess(accessRow.libraryId, checked) }
                    }
                }
            }
        }

        onAccepted: root.submitLibraries()
    }

    // Reset password dialog
    DesktopDialog {
        id: resetPasswordDialog
        objectName: "resetPasswordDialog"
        title: "Reset Password"
        message: root.resetPasswordTarget ? "Set a new password for "
            + root.resetPasswordTarget.label + "." : ""
        confirmText: root.resetPasswordBusy ? "Resetting..." : "Reset Password"
        danger: true

        Binding {
            target: resetPasswordDialog.confirmButton
            property: "enabled"
            value: !root.resetPasswordBusy
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.resetPasswordError.length > 0
                    text: root.resetPasswordError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopTextField {
                    objectName: "resetPasswordNewField"
                    width: parent.width
                    label: "New Password"
                    echoMode: TextInput.Password
                    text: root.resetPasswordValue
                    onTextChanged: if (text !== root.resetPasswordValue) root.resetPasswordValue = text
                }

                DesktopTextField {
                    objectName: "resetPasswordConfirmField"
                    width: parent.width
                    label: "Confirm Password"
                    echoMode: TextInput.Password
                    text: root.resetPasswordConfirm
                    onTextChanged: if (text !== root.resetPasswordConfirm) root.resetPasswordConfirm = text
                }
            }
        }

        onAccepted: root.submitResetPassword()
    }

    // Reset TOTP dialog
    DesktopDialog {
        id: resetTotpDialog
        objectName: "resetTotpDialog"
        title: "Reset TOTP"
        message: "Turn off TOTP for " + String(root.resetTotpTarget ? root.resetTotpTarget.label : "")
            + "? Their authenticator secret is removed and every session is signed out."
        confirmText: root.resetTotpBusy ? "Resetting..." : "Reset TOTP"
        danger: true

        Binding {
            target: resetTotpDialog.confirmButton
            property: "enabled"
            value: !root.resetTotpBusy
        }

        contentComponent: Component {
            DesktopText {
                width: parent ? parent.width : 420
                visible: root.resetTotpError.length > 0
                text: root.resetTotpError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        onAccepted: root.submitResetTotp()
    }

    // Delete user dialog
    DesktopDialog {
        id: deleteDialog
        objectName: "deleteUserDialog"
        title: "Delete User"
        message: "Permanently delete " + String(root.deleteTarget ? root.deleteTarget.label : "")
            + "? This cannot be undone."
        confirmText: root.deleteBusy ? "Deleting..." : "Delete"
        danger: true

        Binding {
            target: deleteDialog.confirmButton
            property: "enabled"
            value: !root.deleteBusy
        }

        contentComponent: Component {
            DesktopText {
                width: parent ? parent.width : 420
                visible: root.deleteError.length > 0
                text: root.deleteError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        onAccepted: root.submitDelete()
    }

    // Extend guest dialog
    DesktopDialog {
        id: extendDialog
        objectName: "extendGuestDialog"
        title: "Extend guest account"
        message: root.extendTarget ? "Choose how long " + String(root.extendTarget.name || "") + " stays active." : ""
        confirmText: root.extendBusy ? "Extending..." : "Extend guest"
        danger: false

        Binding {
            target: extendDialog.confirmButton
            property: "enabled"
            value: !root.extendBusy
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.extendError.length > 0
                    text: root.extendError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopComboBox {
                    objectName: "extendGuestExpiryCombo"
                    width: parent.width
                    label: "Extend by"
                    options: [
                        { label: "One day", value: "day" },
                        { label: "One week", value: "week" },
                        { label: "One month", value: "month" },
                        { label: "Never (remove expiry)", value: "never" }
                    ]
                    value: root.extendExpiry
                    onOptionSelected: function(optionValue) { root.extendExpiry = optionValue }
                }
            }
        }

        onAccepted: root.submitExtend()
    }

    // New setup link dialog
    DesktopDialog {
        id: setupLinkDialog
        objectName: "newSetupLinkDialog"
        title: root.setupLinkResult !== null ? "New setup link" : "New setup link for "
            + String(root.setupLinkTarget ? root.setupLinkTarget.name : "")
        message: root.setupLinkResult !== null ? "Send this one-time setup link to the guest."
            : "Issue a new setup link? The earlier link stops working, the guest's passkeys, password and TOTP are removed, and every session ends."
        confirmText: root.setupLinkResult !== null ? "Done" : (root.setupLinkBusy ? "Issuing..." : "Issue new link")
        danger: root.setupLinkResult === null

        Binding {
            target: setupLinkDialog.confirmButton
            property: "enabled"
            value: root.setupLinkResult !== null || !root.setupLinkBusy
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.setupLinkError.length > 0
                    text: root.setupLinkError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Column {
                    width: parent.width
                    spacing: 8
                    visible: root.setupLinkResult !== null

                    DesktopTextField {
                        objectName: "newSetupLinkUrlField"
                        accessibleName: "Setup link"
                        width: parent.width
                        readOnly: true
                        text: root.setupLinkResult ? String(root.setupLinkResult.setupUrl || "") : ""
                    }

                    Row {
                        spacing: 8
                        DesktopButton {
                            text: "Copy link"
                            size: "sm"
                            variant: "outline"
                            onClicked: root.copyText(root.setupLinkResult ? root.setupLinkResult.setupUrl : "")
                        }
                        DesktopText {
                            text: root.copyStatus
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }
                    }

                    DesktopText {
                        width: parent.width
                        text: "This link works once and expires " + root.formatDateTime(
                            root.setupLinkResult ? root.setupLinkResult.setupLinkExpiresAt : null) + "."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }
            }
        }

        onAccepted: {
            if (root.setupLinkResult !== null) {
                root.setupLinkResult = null;
                setupLinkDialog.close();
            } else {
                root.submitSetupLink();
            }
        }
        onRejected: root.setupLinkResult = null
    }

    // Enable / disable dialog
    DesktopDialog {
        id: toggleDialog
        objectName: "toggleUserDialog"
        title: root.toggleTarget && root.toggleTarget.disabled === true ? "Enable User" : "Disable User"
        message: root.toggleTarget
            ? (root.toggleTarget.disabled === true ? "Enable " : "Disable ")
                + root.toggleTarget.label + "?"
            : ""
        confirmText: root.toggleBusy ? "Saving..." : (root.toggleTarget && root.toggleTarget.disabled === true ? "Enable" : "Disable")
        danger: true

        Binding {
            target: toggleDialog.confirmButton
            property: "enabled"
            value: !root.toggleBusy
        }

        contentComponent: Component {
            DesktopText {
                width: parent ? parent.width : 420
                visible: root.toggleError.length > 0
                text: root.toggleError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        onAccepted: root.submitToggle()
    }

    // Per-user settings dialog
    DesktopDialog {
        id: settingsDialog
        objectName: "userSettingsDialog"
        title: "User settings"
        message: root.settingsTarget ? "Settings for "
            + root.settingsTarget.label : ""
        confirmText: "Close"
        showCancel: false
        danger: false

        contentComponent: Component {
            DesktopScrollArea {
                width: parent ? parent.width : 420
                height: 420

                Column {
                    width: parent.width
                    spacing: 8

                    DesktopText {
                        width: parent.width
                        visible: root.settingsLoading
                        text: "Loading settings…"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    RowLayout {
                        width: parent.width
                        spacing: 8
                        visible: !root.settingsLoading && root.settingsError.length > 0
                        DesktopText {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 0
                            text: root.settingsError
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                        DesktopButton {
                            Layout.alignment: Qt.AlignTop
                            text: "Retry"
                            size: "sm"
                            variant: "ghost"
                            onClicked: {
                                root.settingsWriteError = "";
                                settingsRead.retry();
                            }
                        }
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.settingsNotice.length > 0
                        text: root.settingsNotice
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.success
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        visible: !root.settingsLoading && root.settingsError.length === 0 && root.userSettings.length === 0
                        text: "This user has no settings."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    Repeater {
                        model: settingRows
                        delegate: Rectangle {
                            readonly property var setting: JSON.parse(model.json)
                            width: parent.width
                            height: settingColumn.implicitHeight + 18
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: settingColumn
                                x: 10
                                y: 9
                                width: parent.width - 20
                                spacing: 6

                                DesktopText {
                                    width: parent.width
                                    text: String(setting.label || setting.key) + " (" + String(setting.key) + ")"
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                }

                                DesktopText {
                                    width: parent.width
                                    text: "Type: " + String(setting.type) + " · Effective: " + String(setting.value)
                                        + " · Source: " + String(setting.source)
                                        + (setting.userEditable === true ? " · User editable" : " · Not user editable")
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }

                                DesktopSwitch {
                                    visible: setting.type === "boolean"
                                    objectName: "userSettingSwitch-" + String(setting.key)
                                    accessibleName: String(setting.label || setting.key)
                                    text: setting.value === true ? "On" : "Off"
                                    checked: setting.value === true
                                    enabled: root.settingsBusyKey.length === 0
                                    onToggled: function(checked) { root.setSettingValue(setting, checked) }
                                }

                                DesktopComboBox {
                                    visible: setting.type === "enum"
                                    objectName: "userSettingEnum-" + String(setting.key)
                                    accessibleName: String(setting.label || setting.key)
                                    width: parent.width
                                    options: {
                                        const items = [];
                                        const options = setting.options ? setting.options : [];
                                        for (let i = 0; i < options.length; ++i) {
                                            items.push({ label: String(options[i].label), value: String(options[i].value) });
                                        }
                                        return items;
                                    }
                                    value: String(setting.value)
                                    enabled: root.settingsBusyKey.length === 0
                                    onOptionSelected: function(optionValue) { root.setSettingValue(setting, optionValue) }
                                }

                                Row {
                                    visible: setting.type === "integer" || setting.type === "string"
                                    spacing: 6

                                    DesktopTextField {
                                        objectName: "userSettingTextField-" + String(setting.key)
                                        accessibleName: String(setting.label || setting.key)
                                        width: 270
                                        text: root.draftOf(setting)
                                        enabled: root.settingsBusyKey.length === 0
                                        onTextChanged: if (text !== root.draftOf(setting)) root.setDraftText(setting.key, text)
                                    }

                                    DesktopButton {
                                        objectName: "userSettingSetButton-" + String(setting.key)
                                        text: "Set"
                                        Accessible.name: text + ": " + String(setting.label || setting.key)
                                        size: "sm"
                                        variant: "primary"
                                        enabled: root.settingsBusyKey.length === 0
                                        onClicked: root.submitDraftSetting(setting)
                                    }
                                }

                                DesktopButton {
                                    objectName: "userSettingResetButton-" + String(setting.key)
                                    text: "Reset"
                                    Accessible.name: text + ": " + String(setting.label || setting.key)
                                    size: "sm"
                                    variant: "outline"
                                    enabled: root.settingsBusyKey.length === 0
                                    onClicked: root.resetSetting(setting)
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}
