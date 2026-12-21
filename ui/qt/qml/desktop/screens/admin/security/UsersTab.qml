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
    property var api: null
    property var auth: null

    property var users: []
    property bool loading: false
    property string errorText: ""
    property bool listDenied: false
    property int total: 0
    property int limit: 50
    property int offset: 0
    property string roleFilter: ""
    property string statusFilter: ""
    property bool canCreateUsers: false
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
    property var guestLibraries: []
    property bool guestLibrariesLoading: false
    property string guestLibrariesError: ""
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
    property var libraryAccessRows: []
    property bool librariesLoading: false
    property string librariesError: ""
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
    property var userSettings: []
    property bool settingsLoading: false
    property string settingsError: ""
    property string settingsNotice: ""
    property string settingsBusyKey: ""
    property var settingDrafts: ({})

    readonly property bool isSuperAdmin: {
        if (!root.auth) return false;
        if (root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            if (String(roles[i]) === "ROLE_SUPER_ADMIN") return true;
        }
        return false;
    }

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

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function formatDate(iso) {
        if (!iso) return "—";
        const date = new Date(iso);
        return isNaN(date.getTime()) ? String(iso) : date.toLocaleDateString();
    }

    function formatDateTime(iso) {
        if (!iso) return "—";
        const date = new Date(iso);
        return isNaN(date.getTime()) ? String(iso) : date.toLocaleString();
    }

    function roleLabel(role) {
        return String(role || "").replace("ROLE_", "");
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

    function reloadUsers() {
        if (!root.api) {
            root.errorText = "Administrator API is not available.";
            root.loading = false;
            return;
        }
        root.loading = true;
        root.errorText = "";
        root.listDenied = false;
        const query = { limit: root.limit, offset: root.offset };
        if (root.roleFilter.length > 0) query.role = root.roleFilter;
        if (root.statusFilter === "active") query.disabled = false;
        if (root.statusFilter === "disabled") query.disabled = true;
        root.api.getWithQuery("/api/admin/users", query, function(response) {
            root.loading = false;
            if (!response || !response.ok) {
                if (response && response.status === 403) {
                    root.listDenied = true;
                    root.users = [];
                    root.total = 0;
                    return;
                }
                root.users = [];
                root.total = 0;
                root.errorText = root.apiError(response, "Unable to load users.");
                return;
            }
            const body = response.data ? response.data : {};
            root.users = Array.isArray(body.data) ? body.data : [];
            const meta = body.meta ? body.meta : {};
            root.total = Number(meta.total || 0);
            root.limit = Number(meta.limit || root.limit || 50);
            root.offset = Number(meta.offset || root.offset || 0);
            if (root.offset > 0 && root.total > 0 && root.offset >= root.total) {
                root.offset = Math.max(0, Math.floor((root.total - 1) / root.limit) * root.limit);
                root.reloadUsers();
            }
        });
    }

    function loadCreatePermission() {
        if (root.isSuperAdmin) {
            root.canCreateUsers = true;
            return;
        }
        if (!root.api) return;
        root.api.get("/api/admin/settings", function(response) {
            if (!response || !response.ok) {
                root.canCreateUsers = false;
                return;
            }
            const settings = response.data && Array.isArray(response.data.data) ? response.data.data : [];
            let allowed = false;
            for (let i = 0; i < settings.length; ++i) {
                if (settings[i].key === "admin.can_create_users" && settings[i].value === true) {
                    allowed = true;
                    break;
                }
            }
            root.canCreateUsers = allowed;
        });
    }

    function setRoleFilter(value) {
        if (root.roleFilter === value) return;
        root.roleFilter = value;
        root.offset = 0;
        root.reloadUsers();
    }

    function setStatusFilter(value) {
        if (root.statusFilter === value) return;
        root.statusFilter = value;
        root.offset = 0;
        root.reloadUsers();
    }

    function nextPage() {
        if (!root.total || root.offset + root.limit >= root.total) return;
        root.offset += root.limit;
        root.reloadUsers();
    }

    function previousPage() {
        if (root.offset <= 0) return;
        root.offset = Math.max(0, root.offset - root.limit);
        root.reloadUsers();
    }

    function reopen(dialog) {
        Qt.callLater(function() { if (!dialog.opened) dialog.open(); });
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
        if (root.createBusy) return;
        const email = root.createEmail.trim();
        const name = root.createName.trim();
        if (email.length === 0 || name.length === 0 || root.createPassword.length < 8) {
            root.createError = "Email, name and a password of at least 8 characters are required.";
            root.reopen(createDialog);
            return;
        }
        if (!root.api) {
            root.createError = "Administrator API is not available.";
            root.reopen(createDialog);
            return;
        }
        const roles = [root.isSuperAdmin ? root.createRole : "ROLE_USER"];
        root.createBusy = true;
        root.createError = "";
        root.api.post("/api/admin/users", {
            email: email,
            name: name,
            password: root.createPassword,
            roles: roles
        }, function(response) {
            root.createBusy = false;
            if (!response || !response.ok) {
                root.createError = root.apiError(response, "Could not create user.");
                root.reopen(createDialog);
                return;
            }
            createDialog.close();
            root.actionNotice = "User created.";
            root.actionError = "";
            root.reloadUsers();
        });
    }

    // Create guest
    function openCreateGuest() {
        root.guestName = "";
        root.guestExpiry = "day";
        root.guestSelectedLibraries = [];
        root.guestLibraries = [];
        root.guestLibrariesLoading = false;
        root.guestLibrariesError = "";
        root.guestBusy = false;
        root.guestError = "";
        root.guestSetupLink = null;
        root.copyStatus = "";
        createGuestDialog.open();
        root.loadGuestLibraries();
    }

    function loadGuestLibraries() {
        if (!root.api) {
            root.guestLibrariesError = "Libraries failed to load.";
            root.guestLibrariesLoading = false;
            return;
        }
        root.guestLibrariesLoading = true;
        root.guestLibrariesError = "";
        root.api.get("/api/libraries", function(response) {
            root.guestLibrariesLoading = false;
            if (!response || !response.ok) {
                root.guestLibraries = [];
                root.guestLibrariesError = root.apiError(response, "Libraries failed to load.");
                return;
            }
            const data = response.data && response.data.data !== undefined ? response.data.data : [];
            root.guestLibraries = Array.isArray(data) ? data : [];
        });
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
        root.copyStatus = "Copied to the clipboard.";
    }

    function submitCreateGuest() {
        if (root.guestBusy) return;
        const name = root.guestName.trim();
        if (name.length === 0) {
            root.guestError = "Enter the guest's name.";
            root.reopen(createGuestDialog);
            return;
        }
        if (!root.api) {
            root.guestError = "Administrator API is not available.";
            root.reopen(createGuestDialog);
            return;
        }
        root.guestBusy = true;
        root.guestError = "";
        root.api.post("/api/admin/users/guests", {
            name: name,
            expiry: root.guestExpiry,
            libraries: root.guestSelectedLibraries.slice()
        }, function(response) {
            root.guestBusy = false;
            if (!response || !response.ok) {
                root.guestError = root.apiError(response, "Could not create the guest account.");
                root.reopen(createGuestDialog);
                return;
            }
            root.guestSetupLink = response.data && response.data.data ? response.data.data : null;
            root.copyStatus = "";
            root.actionNotice = "Guest account created.";
            root.actionError = "";
            root.reloadUsers();
            root.reopen(createGuestDialog);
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
        root.editSettingsLoading = false;
        root.editSettingsError = "";
        root.editBusy = false;
        root.editError = "";
        editDialog.open();
        if (root.api && user.publicId) {
            root.editSettingsLoading = true;
            root.api.get("/api/admin/users/" + encodeURIComponent(String(user.publicId)) + "/settings", function(response) {
                root.editSettingsLoading = false;
                if (!response || !response.ok) {
                    root.editSettingsError = root.apiError(response, "Unable to load the language.");
                    return;
                }
                const list = response.data && Array.isArray(response.data.data) ? response.data.data : [];
                let language = null;
                for (let i = 0; i < list.length; ++i) {
                    if (list[i].key === "language") { language = list[i]; break; }
                }
                root.editLanguageSetting = language;
                if (language) {
                    root.editLanguageSelection = language.storedValue !== null && language.storedValueValid === true
                        ? String(language.storedValue) : "__server_default__";
                }
            });
        }
    }

    function submitEdit() {
        if (!root.isSuperAdmin || root.editBusy || !root.editTarget) return;
        const name = root.editName.trim();
        const email = root.editEmail.trim();
        if (name.length === 0) {
            root.editError = "Name is required.";
            root.reopen(editDialog);
            return;
        }
        if (root.editTarget.email !== null && root.editTarget.email !== undefined && email.length === 0) {
            root.editError = "Email is required for this user.";
            root.reopen(editDialog);
            return;
        }
        if (!root.api) {
            root.editError = "Administrator API is not available.";
            root.reopen(editDialog);
            return;
        }
        const userId = String(root.editTarget.publicId);
        root.editBusy = true;
        root.editError = "";
        const language = root.editLanguageSetting;
        const applyUserPatch = function() {
            const body = { name: name };
            if (email.length > 0) body.email = email;
            root.api.patch("/api/admin/users/" + encodeURIComponent(userId), body, function(response) {
                root.editBusy = false;
                if (!response || !response.ok) {
                    root.editError = root.apiError(response, "Could not save the user.");
                    root.reopen(editDialog);
                    return;
                }
                editDialog.close();
                root.actionNotice = "User updated.";
                root.actionError = "";
                root.reloadUsers();
            });
        };
        if (language && root.editLanguageSelection !== "__server_default__") {
            const selected = root.editLanguageSelection;
            if (String(language.value) !== selected) {
                let optionValue = selected;
                const options = language.options ? language.options : [];
                for (let i = 0; i < options.length; ++i) {
                    if (String(options[i].value) === selected) { optionValue = options[i].value; break; }
                }
                root.api.put("/api/admin/users/" + encodeURIComponent(userId) + "/settings/" + encodeURIComponent(language.key), {
                    value: optionValue
                }, function(response) {
                    if (!response || !response.ok) {
                        root.editBusy = false;
                        root.editError = "Could not save the language: " + root.apiError(response, "Request failed.");
                        root.reopen(editDialog);
                        return;
                    }
                    applyUserPatch();
                });
                return;
            }
        } else if (language && root.editLanguageSelection === "__server_default__" && language.storedValue !== null && language.storedValue !== undefined) {
            root.api.remove("/api/admin/users/" + encodeURIComponent(userId) + "/settings/" + encodeURIComponent(language.key), {}, function(response) {
                if (!response || !response.ok) {
                    root.editBusy = false;
                    root.editError = "Could not reset the language: " + root.apiError(response, "Request failed.");
                    root.reopen(editDialog);
                    return;
                }
                applyUserPatch();
            });
            return;
        }
        applyUserPatch();
    }

    // Roles
    function openAssignRoles(user) {
        if (!user) return;
        root.rolesTarget = user;
        root.rolesAdmin = false;
        root.rolesSuperAdmin = false;
        const roles = user.roles ? user.roles : [];
        for (let i = 0; i < roles.length; ++i) {
            if (roles[i] === "ROLE_ADMIN") root.rolesAdmin = true;
            if (roles[i] === "ROLE_SUPER_ADMIN") root.rolesSuperAdmin = true;
        }
        root.rolesBusy = false;
        root.rolesError = "";
        rolesDialog.open();
    }

    function submitRoles() {
        if (root.rolesBusy || !root.rolesTarget) return;
        if (!root.api) {
            root.rolesError = "Administrator API is not available.";
            root.reopen(rolesDialog);
            return;
        }
        let finalRoles = ["ROLE_USER"];
        if (root.rolesSuperAdmin) finalRoles = ["ROLE_USER", "ROLE_ADMIN", "ROLE_SUPER_ADMIN"];
        else if (root.rolesAdmin) finalRoles = ["ROLE_USER", "ROLE_ADMIN"];
        root.rolesBusy = true;
        root.rolesError = "";
        root.api.post("/api/admin/users/" + encodeURIComponent(String(root.rolesTarget.publicId)) + "/roles", {
            roles: finalRoles
        }, function(response) {
            root.rolesBusy = false;
            if (!response || !response.ok) {
                root.rolesError = root.apiError(response, "Could not assign roles.");
                root.reopen(rolesDialog);
                return;
            }
            rolesDialog.close();
            root.actionNotice = "Roles saved.";
            root.actionError = "";
            root.reloadUsers();
        });
    }

    // Library access
    function openLibraries(user) {
        if (!user) return;
        root.librariesTarget = user;
        root.libraryAccessRows = [];
        root.librariesLoading = false;
        root.librariesError = "";
        root.librariesSaving = false;
        root.librariesSaveError = "";
        librariesDialog.open();
        root.loadLibraryAccess();
    }

    function loadLibraryAccess() {
        if (!root.api || !root.librariesTarget) return;
        root.librariesLoading = true;
        root.librariesError = "";
        root.api.get("/api/admin/users/" + encodeURIComponent(String(root.librariesTarget.publicId)) + "/libraries", function(response) {
            root.librariesLoading = false;
            if (!response || !response.ok) {
                root.libraryAccessRows = [];
                root.librariesError = "Unable to load the libraries.";
                return;
            }
            const data = response.data && Array.isArray(response.data.data) ? response.data.data : [];
            const rows = [];
            for (let i = 0; i < data.length; ++i) {
                rows.push({
                    libraryId: String(data[i].libraryId),
                    name: String(data[i].name || ""),
                    slug: String(data[i].slug || ""),
                    type: String(data[i].type || ""),
                    granted: data[i].granted === true,
                    checked: data[i].granted === true
                });
            }
            root.libraryAccessRows = rows;
        });
    }

    function toggleLibraryAccess(libraryId, checked) {
        const next = [];
        for (let i = 0; i < root.libraryAccessRows.length; ++i) {
            const row = root.libraryAccessRows[i];
            if (row.libraryId === libraryId) {
                next.push({
                    libraryId: row.libraryId, name: row.name, slug: row.slug, type: row.type,
                    granted: row.granted, checked: checked === true
                });
            } else {
                next.push(row);
            }
        }
        root.libraryAccessRows = next;
    }

    function submitLibraries() {
        if (root.librariesSaving || !root.librariesTarget) return;
        if (!root.api) {
            root.librariesSaveError = "Administrator API is not available.";
            root.reopen(librariesDialog);
            return;
        }
        const changes = [];
        for (let i = 0; i < root.libraryAccessRows.length; ++i) {
            const row = root.libraryAccessRows[i];
            if (row.checked !== row.granted) changes.push(row);
        }
        if (changes.length === 0) {
            librariesDialog.close();
            return;
        }
        root.librariesSaving = true;
        root.librariesSaveError = "";
        const userId = encodeURIComponent(String(root.librariesTarget.publicId));
        const failed = [];
        let index = 0;
        const applyNext = function() {
            if (index >= changes.length) {
                root.librariesSaving = false;
                if (failed.length > 0) {
                    root.librariesSaveError = "Access to " + failed.join(", ") + " was not saved.";
                    root.reopen(librariesDialog);
                    return;
                }
                librariesDialog.close();
                root.actionNotice = "Library access saved.";
                root.actionError = "";
                return;
            }
            const change = changes[index++];
            const path = "/api/admin/users/" + userId + "/libraries/" + encodeURIComponent(change.libraryId);
            const handle = function(response) {
                if (!response || !response.ok) failed.push(change.name);
                applyNext();
            };
            if (change.checked) root.api.put(path, {}, handle);
            else root.api.remove(path, {}, handle);
        };
        applyNext();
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
        if (root.resetPasswordBusy || !root.resetPasswordTarget) return;
        if (root.resetPasswordValue.length < 8) {
            root.resetPasswordError = "Password must be at least 8 characters.";
            root.reopen(resetPasswordDialog);
            return;
        }
        if (root.resetPasswordValue !== root.resetPasswordConfirm) {
            root.resetPasswordError = "Passwords do not match.";
            root.reopen(resetPasswordDialog);
            return;
        }
        if (!root.api) {
            root.resetPasswordError = "Administrator API is not available.";
            root.reopen(resetPasswordDialog);
            return;
        }
        root.resetPasswordBusy = true;
        root.resetPasswordError = "";
        root.api.post("/api/admin/users/" + encodeURIComponent(String(root.resetPasswordTarget.publicId)) + "/reset-password", {
            password: root.resetPasswordValue
        }, function(response) {
            root.resetPasswordBusy = false;
            if (!response || !response.ok) {
                root.resetPasswordError = root.apiError(response, "Could not reset the password.");
                root.reopen(resetPasswordDialog);
                return;
            }
            const message = response.data && response.data.data && response.data.data.message
                ? String(response.data.data.message) : "Password reset";
            resetPasswordDialog.close();
            root.actionNotice = message;
            root.actionError = "";
        });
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
        if (root.resetTotpBusy || !root.resetTotpTarget) return;
        if (!root.api) {
            root.resetTotpError = "Administrator API is not available.";
            root.reopen(resetTotpDialog);
            return;
        }
        root.resetTotpBusy = true;
        root.resetTotpError = "";
        root.api.post("/api/admin/users/" + encodeURIComponent(String(root.resetTotpTarget.publicId)) + "/reset-totp", {}, function(response) {
            root.resetTotpBusy = false;
            if (!response || !response.ok) {
                root.resetTotpError = root.apiError(response, "Could not reset TOTP.");
                root.reopen(resetTotpDialog);
                return;
            }
            resetTotpDialog.close();
            root.actionNotice = "TOTP is off.";
            root.actionError = "";
            root.reloadUsers();
        });
    }

    // Verify email
    function verifyUserEmail(user) {
        if (!user || !root.api) return;
        root.actionError = "";
        root.api.post("/api/admin/users/" + encodeURIComponent(String(user.publicId)) + "/verify-email", {}, function(response) {
            if (!response || !response.ok) {
                root.actionError = root.apiError(response, "Could not mark the email verified.");
                return;
            }
            root.actionNotice = "Email marked verified.";
            root.reloadUsers();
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
        if (root.deleteBusy || !root.deleteTarget) return;
        if (!root.api) {
            root.deleteError = "Administrator API is not available.";
            root.reopen(deleteDialog);
            return;
        }
        root.deleteBusy = true;
        root.deleteError = "";
        root.api.remove("/api/admin/users/" + encodeURIComponent(String(root.deleteTarget.publicId)), {}, function(response) {
            root.deleteBusy = false;
            if (!response || !response.ok) {
                root.deleteError = root.apiError(response, "Could not delete the user.");
                root.reopen(deleteDialog);
                return;
            }
            deleteDialog.close();
            root.actionNotice = "User deleted.";
            root.actionError = "";
            root.reloadUsers();
        });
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
        if (root.extendBusy || !root.extendTarget) return;
        if (!root.api) {
            root.extendError = "Administrator API is not available.";
            root.reopen(extendDialog);
            return;
        }
        root.extendBusy = true;
        root.extendError = "";
        root.api.post("/api/admin/users/" + encodeURIComponent(String(root.extendTarget.publicId)) + "/extend", {
            expiry: root.extendExpiry
        }, function(response) {
            root.extendBusy = false;
            if (!response || !response.ok) {
                root.extendError = root.apiError(response, "Could not extend the guest account.");
                root.reopen(extendDialog);
                return;
            }
            extendDialog.close();
            root.actionNotice = "Guest account extended.";
            root.actionError = "";
            root.reloadUsers();
        });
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
        if (root.setupLinkBusy || !root.setupLinkTarget) return;
        if (!root.api) {
            root.setupLinkError = "Administrator API is not available.";
            root.reopen(setupLinkDialog);
            return;
        }
        root.setupLinkBusy = true;
        root.setupLinkError = "";
        root.api.post("/api/admin/users/" + encodeURIComponent(String(root.setupLinkTarget.publicId)) + "/setup-link", {}, function(response) {
            root.setupLinkBusy = false;
            if (!response || !response.ok) {
                root.setupLinkError = root.apiError(response, "Could not issue the setup link.");
                root.reopen(setupLinkDialog);
                return;
            }
            root.setupLinkResult = response.data && response.data.data ? response.data.data : null;
            root.copyStatus = "";
            root.reopen(setupLinkDialog);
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
        if (root.toggleBusy || !root.toggleTarget) return;
        if (!root.api) {
            root.toggleError = "Administrator API is not available.";
            root.reopen(toggleDialog);
            return;
        }
        const disabling = root.toggleTarget.disabled !== true;
        root.toggleBusy = true;
        root.toggleError = "";
        const path = "/api/admin/users/" + encodeURIComponent(String(root.toggleTarget.publicId))
            + (disabling ? "/disable" : "/enable");
        root.api.post(path, {}, function(response) {
            root.toggleBusy = false;
            if (!response || !response.ok) {
                root.toggleError = root.apiError(response, disabling ? "Could not disable the user." : "Could not enable the user.");
                root.reopen(toggleDialog);
                return;
            }
            toggleDialog.close();
            root.actionNotice = disabling ? "User disabled." : "User enabled.";
            root.actionError = "";
            root.reloadUsers();
        });
    }

    // Party hosting permission
    function toggleHosting(user) {
        if (!user || !root.api) return;
        root.actionError = "";
        root.api.get("/api/admin/users/" + encodeURIComponent(String(user.publicId)) + "/settings", function(response) {
            if (!response || !response.ok) {
                root.actionError = root.apiError(response, "Could not read the hosting permission.");
                return;
            }
            const list = response.data && Array.isArray(response.data.data) ? response.data.data : [];
            let setting = null;
            for (let i = 0; i < list.length; ++i) {
                if (list[i].key === "party.may_host") { setting = list[i]; break; }
            }
            if (!setting) {
                root.actionError = "This user has no party hosting permission setting.";
                return;
            }
            const nextValue = setting.value !== true;
            root.api.put("/api/admin/users/" + encodeURIComponent(String(user.publicId)) + "/settings/" + encodeURIComponent(setting.key), {
                value: nextValue
            }, function(updateResponse) {
                if (!updateResponse || !updateResponse.ok) {
                    root.actionError = root.apiError(updateResponse, "Could not change the hosting permission.");
                    return;
                }
                root.actionNotice = "Party hosting permission saved.";
            });
        });
    }

    // Per-user settings
    function openSettings(user) {
        if (!user) return;
        root.settingsTarget = user;
        root.userSettings = [];
        root.settingsLoading = false;
        root.settingsError = "";
        root.settingsNotice = "";
        root.settingsBusyKey = "";
        root.settingDrafts = ({});
        settingsDialog.open();
        root.loadUserSettings();
    }

    function loadUserSettings() {
        if (!root.api || !root.settingsTarget) return;
        root.settingsLoading = true;
        root.settingsError = "";
        root.api.get("/api/admin/users/" + encodeURIComponent(String(root.settingsTarget.publicId)) + "/settings", function(response) {
            root.settingsLoading = false;
            if (!response || !response.ok) {
                root.userSettings = [];
                root.settingsError = root.apiError(response, "Unable to load the user's settings.");
                return;
            }
            const list = response.data && Array.isArray(response.data.data) ? response.data.data : [];
            const drafts = {};
            for (let i = 0; i < list.length; ++i) {
                const entry = list[i];
                if (entry.type === "integer" || entry.type === "string") drafts[entry.key] = String(entry.value);
            }
            root.userSettings = list;
            root.settingDrafts = drafts;
        });
    }

    function replaceSetting(updated) {
        if (!updated) return;
        const next = [];
        for (let i = 0; i < root.userSettings.length; ++i) {
            next.push(root.userSettings[i].key === updated.key ? updated : root.userSettings[i]);
        }
        root.userSettings = next;
        if (updated.type === "integer" || updated.type === "string") {
            const drafts = {};
            const keys = Object.keys(root.settingDrafts);
            for (let i = 0; i < keys.length; ++i) drafts[keys[i]] = root.settingDrafts[keys[i]];
            drafts[updated.key] = String(updated.value);
            root.settingDrafts = drafts;
        }
    }

    function setSettingValue(setting, value) {
        if (!setting || !root.settingsTarget || root.settingsBusyKey.length > 0) return;
        if (!root.api) {
            root.settingsError = "Administrator API is not available.";
            return;
        }
        root.settingsBusyKey = setting.key;
        root.settingsError = "";
        root.settingsNotice = "";
        root.api.put("/api/admin/users/" + encodeURIComponent(String(root.settingsTarget.publicId))
            + "/settings/" + encodeURIComponent(setting.key), { value: value }, function(response) {
            root.settingsBusyKey = "";
            if (!response || !response.ok) {
                root.settingsError = root.apiError(response, "Could not save " + String(setting.label || setting.key) + ".");
                return;
            }
            root.replaceSetting(response.data && response.data.data ? response.data.data : null);
            root.settingsNotice = String(setting.label || setting.key) + " saved.";
        });
    }

    function setDraftText(key, value) {
        const next = {};
        const keys = Object.keys(root.settingDrafts);
        for (let i = 0; i < keys.length; ++i) next[keys[i]] = root.settingDrafts[keys[i]];
        next[key] = value;
        root.settingDrafts = next;
    }

    function submitDraftSetting(setting) {
        if (!setting || root.settingsBusyKey.length > 0) return;
        const text = root.settingDrafts[setting.key] !== undefined ? String(root.settingDrafts[setting.key]) : "";
        if (setting.type === "integer") {
            const value = Number(text);
            if (text.trim().length === 0 || !isFinite(value) || Math.floor(value) !== value) {
                root.settingsError = "Enter a whole number for " + String(setting.label || setting.key) + ".";
                return;
            }
            root.setSettingValue(setting, value);
        } else {
            root.setSettingValue(setting, text);
        }
    }

    function resetSetting(setting) {
        if (!setting || !root.settingsTarget || root.settingsBusyKey.length > 0) return;
        if (!root.api) {
            root.settingsError = "Administrator API is not available.";
            return;
        }
        root.settingsBusyKey = setting.key;
        root.settingsError = "";
        root.settingsNotice = "";
        root.api.remove("/api/admin/users/" + encodeURIComponent(String(root.settingsTarget.publicId))
            + "/settings/" + encodeURIComponent(setting.key), {}, function(response) {
            root.settingsBusyKey = "";
            if (!response || !response.ok) {
                root.settingsError = root.apiError(response, "Could not reset " + String(setting.label || setting.key) + ".");
                return;
            }
            root.replaceSetting(response.data && response.data.data ? response.data.data : null);
            root.settingsNotice = String(setting.label || setting.key) + " reset.";
        });
    }

    Component.onCompleted: {
        if (root.api) {
            root.loadCreatePermission();
            root.reloadUsers();
        }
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
                        model: root.users
                        delegate: Rectangle {
                            readonly property var user: modelData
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
                                                text: root.roleLabel(modelData)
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
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openEdit(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userRolesButton-" + String(user.publicId)
                                        text: "Roles"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openAssignRoles(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userLibrariesButton-" + String(user.publicId)
                                        text: "Library access"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openLibraries(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userResetPasswordButton-" + String(user.publicId)
                                        text: "Reset password"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openResetPassword(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userResetTotpButton-" + String(user.publicId)
                                        text: "Reset TOTP"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openResetTotp(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userVerifyEmailButton-" + String(user.publicId)
                                        text: "Verify email"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.verifyUserEmail(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userSettingsButton-" + String(user.publicId)
                                        text: "Settings"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openSettings(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin && isGuest
                                        objectName: "userExtendButton-" + String(user.publicId)
                                        text: "Extend"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openExtend(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin && isGuest
                                        objectName: "userSetupLinkButton-" + String(user.publicId)
                                        text: "New setup link"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openSetupLink(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin && !isGuest
                                        objectName: "userHostingButton-" + String(user.publicId)
                                        text: "Toggle party hosting"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.toggleHosting(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userToggleButton-" + String(user.publicId)
                                        text: user.disabled ? "Enable" : "Disable"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openToggle(user)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin
                                        objectName: "userDeleteButton-" + String(user.publicId)
                                        text: "Delete"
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
            height: 34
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
                            Layout.alignment: Qt.AlignTop
                            text: "Retry"
                            size: "sm"
                            variant: "ghost"
                            onClicked: root.loadGuestLibraries()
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
            + (root.editTarget.email === null ? root.editTarget.name : root.editTarget.email)
            : "Name, email and language of " + (root.editTarget.email === null ? root.editTarget.name : root.editTarget.email)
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
            + (root.rolesTarget.email === null ? root.rolesTarget.name : root.rolesTarget.email) + "." : ""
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
            + (root.librariesTarget.email === null ? root.librariesTarget.name : root.librariesTarget.email) + " can see." : ""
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
                        onClicked: root.loadLibraryAccess()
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
            + (root.resetPasswordTarget.email === null ? root.resetPasswordTarget.name : root.resetPasswordTarget.email) + "." : ""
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
        message: "Turn off TOTP for " + String(root.resetTotpTarget ? (root.resetTotpTarget.email === null ? root.resetTotpTarget.name : root.resetTotpTarget.email) : "")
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
        message: "Permanently delete " + String(root.deleteTarget ? (root.deleteTarget.email === null ? root.deleteTarget.name : root.deleteTarget.email) : "")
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
                + (root.toggleTarget.email === null ? root.toggleTarget.name : root.toggleTarget.email) + "?"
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
            + (root.settingsTarget.email === null ? root.settingsTarget.name : root.settingsTarget.email) : ""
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
                            onClicked: root.loadUserSettings()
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
                        model: root.settingsLoading ? [] : root.userSettings
                        delegate: Rectangle {
                            readonly property var setting: modelData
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
                                    text: setting.value === true ? "On" : "Off"
                                    checked: setting.value === true
                                    enabled: root.settingsBusyKey.length === 0
                                    onToggled: function(checked) { root.setSettingValue(setting, checked) }
                                }

                                DesktopComboBox {
                                    visible: setting.type === "enum"
                                    objectName: "userSettingEnum-" + String(setting.key)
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
                                    onOptionSelected: function(optionValue) {
                                        const options = setting.options ? setting.options : [];
                                        for (let i = 0; i < options.length; ++i) {
                                            if (String(options[i].value) === optionValue) {
                                                root.setSettingValue(setting, options[i].value);
                                                return;
                                            }
                                        }
                                    }
                                }

                                Row {
                                    visible: setting.type === "integer" || setting.type === "string"
                                    spacing: 6

                                    DesktopTextField {
                                        objectName: "userSettingTextField-" + String(setting.key)
                                        width: 270
                                        text: root.settingDrafts[setting.key] !== undefined ? String(root.settingDrafts[setting.key]) : ""
                                        enabled: root.settingsBusyKey.length === 0
                                        onTextChanged: {
                                            if (root.settingDrafts[setting.key] === undefined || root.settingDrafts[setting.key] !== text) {
                                                root.setDraftText(setting.key, text);
                                            }
                                        }
                                    }

                                    DesktopButton {
                                        objectName: "userSettingSetButton-" + String(setting.key)
                                        text: "Set"
                                        size: "sm"
                                        variant: "primary"
                                        enabled: root.settingsBusyKey.length === 0
                                        onClicked: root.submitDraftSetting(setting)
                                    }
                                }

                                DesktopButton {
                                    objectName: "userSettingResetButton-" + String(setting.key)
                                    text: "Reset"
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
