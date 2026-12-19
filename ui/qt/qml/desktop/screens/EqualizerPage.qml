import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Desktop equalizer and audio-processing page. Loads and saves the member's audio
 * preferences, edits the graphic and parametric EQ, manages named EQ profiles and output
 * assignments, shows the shared MusicEngine's processing state, and hosts the desktop
 * visualizer. Supported settings apply to playback through `MusicEngine::refreshPreferences`;
 * settings without a lavfi stage in the engine stay visible but are disabled and labelled.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "equalizer"
    property string title: "Equalizer"
    property string subtitle: "Audio processing, equalizer profiles, output assignments and visualizer."
    property string iconName: "equalizer"
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property bool autoLoad: true

    readonly property var model: equalizerModel
    readonly property var playback: playbackProjection
    readonly property var musicEngine: root.controller && root.controller.musicEngine !== undefined
        ? root.controller.musicEngine : null
    readonly property bool hasApi: root.api !== null && root.api !== undefined

    // Profile create/edit/delete/import/export form state.
    property string newProfileName: ""
    property string newProfileIcon: "custom"
    property bool showCreateProfileForm: false
    property string profileFormError: ""
    property string editingProfileId: ""
    property string editProfileName: ""
    property string editProfileIcon: "custom"
    property string editProfileError: ""
    property string pendingDeleteProfileId: ""
    property bool deleteProfileDialogOpen: false
    property string deleteProfileError: ""
    property bool deleteViaDialog: false
    property string importProfileName: ""
    property string importProfileIcon: "custom"
    property string importProfileText: ""
    property string importProfileError: ""
    property bool importDialogOpen: false
    property bool importViaDialog: false
    property string exportProfileId: ""
    property string exportFormat: "baander"
    property string exportText: ""
    property string exportError: ""
    property string exportStatus: ""
    property bool exportDialogOpen: false

    // Output assignment form state.
    property string outputFormDeviceId: ""
    property string outputFormOutputKey: ""
    property string outputFormLabel: ""
    property string outputFormProfileId: ""
    property string outputEditingId: ""
    property string outputError: ""

    // Validation drafts.
    property string targetLufsDraft: "-14"
    property string targetLufsError: ""
    property string filterError: ""
    property string eqValidationError: ""

    focus: false
    activeFocusOnTab: true
    anchors.fill: parent

    function focusInitial() {
        root.forceActiveFocus();
    }

    EqualizerModel {
        id: equalizerModel
    }

    EqualizerPlayback {
        id: playbackProjection
        controller: root.controller
    }

    Connections {
        target: equalizerModel
        ignoreUnknownSignals: true
        function onTargetLufsChanged() {
            root.targetLufsDraft = String(equalizerModel.targetLufs);
            root.targetLufsError = "";
        }
    }

    Component.onCompleted: {
        Qt.callLater(function() {
            if (root.autoLoad) root.loadAll();
        });
    }

    onDeleteProfileDialogOpenChanged: root.syncDialogs()
    onImportDialogOpenChanged: root.syncDialogs()
    onExportDialogOpenChanged: root.syncDialogs()

    function syncDialogs() {
        if (root.deleteProfileDialogOpen) {
            if (!deleteProfileDialog.opened) deleteProfileDialog.open();
        } else if (deleteProfileDialog.opened) {
            deleteProfileDialog.close();
        }
        if (root.importDialogOpen) {
            if (!importDialog.opened) importDialog.open();
        } else if (importDialog.opened) {
            importDialog.close();
        }
        if (root.exportDialogOpen) {
            if (!exportDialog.opened) exportDialog.open();
        } else if (exportDialog.opened) {
            exportDialog.close();
        }
    }

    // ---- Request helpers ----

    function callGet(path, callback) {
        if (!root.hasApi) {
            callback(root.bridgeFailure());
            return;
        }
        if (typeof root.api.get === "function") root.api.get(path, callback);
        else root.api.request("GET", path, {}, {}, callback);
    }

    function callPost(path, body, callback) {
        if (!root.hasApi) {
            callback(root.bridgeFailure());
            return;
        }
        if (typeof root.api.post === "function") root.api.post(path, body || {}, callback);
        else root.api.request("POST", path, body || {}, {}, callback);
    }

    function callPut(path, body, callback) {
        if (!root.hasApi) {
            callback(root.bridgeFailure());
            return;
        }
        if (typeof root.api.put === "function") root.api.put(path, body || {}, callback);
        else root.api.request("PUT", path, body || {}, {}, callback);
    }

    function callRemove(path, callback) {
        if (!root.hasApi) {
            callback(root.bridgeFailure());
            return;
        }
        if (typeof root.api.remove === "function") root.api.remove(path, {}, callback);
        else if (typeof root.api.del === "function") root.api.del(path, {}, callback);
        else root.api.request("DELETE", path, {}, {}, callback);
    }

    function bridgeFailure() {
        return {
            ok: false, status: 0, data: null,
            error: "The desktop API bridge is not connected.",
            errorCode: "bridge_unavailable", errorReason: "", retryAfterSeconds: 0, networkError: 1
        };
    }

    function describeError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.status) return fallback + " (status " + response.status + ").";
        return fallback;
    }

    function unwrapData(response) {
        const body = response ? response.data : null;
        if (body && typeof body === "object" && !Array.isArray(body) && body.data !== undefined) return body.data;
        return body;
    }

    function refreshEngine() {
        const engine = root.musicEngine;
        if (engine && typeof engine.refreshPreferences === "function") engine.refreshPreferences();
    }

    function applyPreferencesToEngine(payload) {
        const engine = root.musicEngine;
        if (engine && typeof engine.applyAudioPreferencesPayload === "function") {
            return engine.applyAudioPreferencesPayload(payload) !== false;
        }
        return false;
    }

    function applyAccountSettingsLocally() {
        if (!equalizerModel.restoreAccountSettings()) return false;
        equalizerModel.dirty = false;
        equalizerModel.saveError = "";
        root.applyPreferencesToEngine(equalizerModel.capturePayload());
        return true;
    }

    // ---- Loading ----

    function loadAll() {
        root.loadPreferences();
        root.loadProfiles();
        root.loadOutputs();
    }

    function loadPreferences() {
        equalizerModel.prefsLoading = true;
        equalizerModel.prefsError = "";
        equalizerModel.saveError = "";
        equalizerModel.hasConflict = false;
        if (!root.hasApi) {
            equalizerModel.applySettings(equalizerModel.defaultSettings());
            equalizerModel.rememberAccountSettings();
            equalizerModel.activeProfileId = "";
            equalizerModel.version = 0;
            equalizerModel.prefsLoading = false;
            equalizerModel.prefsLoaded = true;
            equalizerModel.prefsEmpty = true;
            equalizerModel.dirty = false;
            equalizerModel.statusMessage = "Connect to load audio preferences.";
            return;
        }
        root.callGet("/api/user/audio-preferences/", function(response) {
            equalizerModel.prefsLoading = false;
            if (response && response.ok && response.status === 204) {
                equalizerModel.applySettings(equalizerModel.defaultSettings());
                equalizerModel.rememberAccountSettings();
                equalizerModel.activeProfileId = "";
                equalizerModel.version = 0;
                equalizerModel.prefsLoaded = true;
                equalizerModel.prefsEmpty = true;
                equalizerModel.dirty = false;
                equalizerModel.statusMessage = "No saved audio preferences yet. Showing defaults.";
                return;
            }
            if (!response || !response.ok) {
                equalizerModel.prefsError = root.describeError(response, "The audio preferences could not be loaded.");
                return;
            }
            const entry = root.unwrapData(response);
            if (!entry || !equalizerModel.isObject(entry.payload)) {
                equalizerModel.prefsError = "The server returned invalid audio preferences.";
                return;
            }
            const version = Number(entry.version);
            equalizerModel.applySettings(entry.payload);
            equalizerModel.rememberAccountSettings();
            equalizerModel.activeProfileId = "";
            equalizerModel.version = isFinite(version) && version >= 0 ? version : 0;
            equalizerModel.prefsLoaded = true;
            equalizerModel.prefsEmpty = false;
            equalizerModel.dirty = false;
            equalizerModel.prefsError = "";
            equalizerModel.saveError = "";
            equalizerModel.statusMessage = "Loaded audio preferences (revision " + equalizerModel.version + ").";
        });
    }

    function savePreferences() {
        if (equalizerModel.saving) return;
        if (!root.hasApi) {
            equalizerModel.saveError = "The desktop API bridge is not connected.";
            return;
        }
        const payload = equalizerModel.capturePayload();
        const validation = equalizerModel.validatePayload(payload);
        if (validation.length > 0) {
            equalizerModel.saveError = validation;
            root.eqValidationError = validation;
            return;
        }
        root.eqValidationError = "";
        if (equalizerModel.activeProfileId.length > 0) {
            if (!root.applyPreferencesToEngine(payload)) {
                equalizerModel.saveError = "The active profile could not be applied to the playback engine.";
                return;
            }
            equalizerModel.dirty = false;
            equalizerModel.saveError = "";
            equalizerModel.statusMessage = "Applied locally to the active profile; save the profile to keep the change, or use account settings to edit account preferences.";
            return;
        }
        root.putPreferences(payload, equalizerModel.version);
    }

    function putPreferences(payload, expectedVersion) {
        equalizerModel.saving = true;
        equalizerModel.saveError = "";
        equalizerModel.statusMessage = "Saving audio preferences…";
        root.callPut("/api/user/audio-preferences/", { payload: payload, version: expectedVersion }, function(response) {
            equalizerModel.saving = false;
            if (response && response.ok) {
                const entry = root.unwrapData(response);
                const nextVersion = entry && isFinite(Number(entry.version)) ? Number(entry.version) : expectedVersion + 1;
                equalizerModel.version = nextVersion;
                if (entry && equalizerModel.isObject(entry.payload)) equalizerModel.applySettings(entry.payload);
                equalizerModel.rememberAccountSettings();
                equalizerModel.dirty = false;
                equalizerModel.hasConflict = false;
                equalizerModel.conflictVersion = 0;
                equalizerModel.saveError = "";
                equalizerModel.statusMessage = "Audio preferences saved; playback updated.";
                root.refreshEngine();
                return;
            }
            if (response && response.status === 409) {
                const details = response.data && response.data.error && response.data.error.details
                    ? response.data.error.details : {};
                const current = Number(details.currentVersion);
                equalizerModel.conflictVersion = isFinite(current) ? current : 0;
                equalizerModel.hasConflict = true;
                equalizerModel.saveError = "Audio preferences changed elsewhere. Choose which version to keep.";
                equalizerModel.statusMessage = "";
                return;
            }
            equalizerModel.saveError = root.describeError(response,
                "The audio preferences could not be saved. Your changes are kept for retry.");
            equalizerModel.statusMessage = "";
        });
    }

    function overwriteConflict() {
        equalizerModel.version = equalizerModel.conflictVersion;
        equalizerModel.hasConflict = false;
        root.savePreferences();
    }

    function useServerConflict() {
        equalizerModel.hasConflict = false;
        root.loadPreferences();
    }

    // ---- EQ controls ----

    function commitTargetLufs() {
        const text = String(root.targetLufsDraft).trim();
        const value = Number(text);
        if (text.length === 0 || !isFinite(value)) {
            root.targetLufsError = "Enter a finite number in LUFS.";
            return false;
        }
        root.targetLufsError = "";
        equalizerModel.setTargetLufs(value);
        root.targetLufsDraft = String(equalizerModel.targetLufs);
        return true;
    }

    function setTargetLufsPreset(value) {
        root.targetLufsError = "";
        root.targetLufsDraft = String(value);
        equalizerModel.setTargetLufs(value);
    }

    function applyFilterField(index, field, rawText) {
        const text = String(rawText === undefined || rawText === null ? "" : rawText).trim();
        const value = Number(text);
        if (text.length === 0 || !isFinite(value)) {
            root.filterError = "Enter a finite number for " + field + " on filter " + (index + 1) + ".";
            return false;
        }
        let min = 0;
        let max = 0;
        if (field === "frequency") { min = 20; max = 20000; }
        else if (field === "gain") { min = -24; max = 24; }
        else if (field === "q") { min = 0.1; max = 20; }
        else return false;
        if (value < min || value > max) {
            root.filterError = field + " on filter " + (index + 1) + " must be between " + min + " and " + max + ".";
            return false;
        }
        root.filterError = "";
        const patch = {};
        patch[field] = value;
        equalizerModel.updateFilter(index, patch);
        return true;
    }

    // ---- Profiles ----

    function loadProfiles() {
        equalizerModel.profilesLoading = true;
        equalizerModel.profilesError = "";
        equalizerModel.profilesStatus = "";
        if (!root.hasApi) {
            equalizerModel.profiles = [];
            equalizerModel.profilesLoading = false;
            equalizerModel.profilesLoaded = true;
            equalizerModel.profilesStatus = "Connect to load named EQ profiles.";
            return;
        }
        root.callGet("/api/user/eq-profiles/", function(response) {
            equalizerModel.profilesLoading = false;
            if (!response || !response.ok) {
                equalizerModel.profilesError = root.describeError(response, "The EQ profiles could not be loaded.");
                return;
            }
            const entry = root.unwrapData(response);
            equalizerModel.profiles = entry && Array.isArray(entry.profiles) ? entry.profiles : [];
            equalizerModel.profilesLoaded = true;
            equalizerModel.profilesError = "";
        });
    }

    function toggleCreateProfileForm() {
        root.showCreateProfileForm = !root.showCreateProfileForm;
        root.profileFormError = "";
        if (root.showCreateProfileForm) {
            root.newProfileName = "";
            root.newProfileIcon = "custom";
        }
    }

    function createProfile() {
        let name = "";
        try {
            name = equalizerModel.validateProfileName(root.newProfileName);
        } catch (error) {
            root.profileFormError = error.message;
            return;
        }
        const validation = equalizerModel.validatePayload(equalizerModel.capturePayload());
        if (validation.length > 0) {
            root.profileFormError = validation;
            return;
        }
        root.profileFormError = "";
        equalizerModel.profilesBusy = true;
        const icon = equalizerModel.profileIcons.indexOf(root.newProfileIcon) >= 0 ? root.newProfileIcon : "custom";
        root.callPost("/api/user/eq-profiles/", {
            name: name,
            icon: icon,
            payload: equalizerModel.capturePayload()
        }, function(response) {
            equalizerModel.profilesBusy = false;
            if (!response || !response.ok) {
                root.profileFormError = root.describeError(response, "The profile could not be created. Your form is kept for retry.");
                return;
            }
            const profile = root.unwrapData(response);
            if (!profile || !profile.publicId) {
                root.profileFormError = "The server returned an invalid profile.";
                return;
            }
            equalizerModel.profiles = equalizerModel.profiles.concat([profile]);
            equalizerModel.profilesStatus = "Profile \"" + String(profile.name || name) + "\" created.";
            root.newProfileName = "";
            root.newProfileIcon = "custom";
            root.showCreateProfileForm = false;
        });
    }

    function saveCurrentSettingsToProfile(id) {
        if (!root.hasApi) {
            equalizerModel.profilesStatus = "The desktop API bridge is not connected.";
            return;
        }
        let profile = null;
        for (let i = 0; i < equalizerModel.profiles.length; ++i) {
            if (equalizerModel.profiles[i].publicId === id) profile = equalizerModel.profiles[i];
        }
        if (!profile) return;
        const payload = equalizerModel.capturePayload();
        const validation = equalizerModel.validatePayload(payload);
        if (validation.length > 0) {
            equalizerModel.profilesStatus = validation;
            return;
        }
        equalizerModel.profilesBusy = true;
        root.callPut("/api/user/eq-profiles/" + encodeURIComponent(id), {
            payload: payload,
            baselineRevision: profile.version
        }, function(response) {
            equalizerModel.profilesBusy = false;
            if (!response || !response.ok) {
                equalizerModel.profilesStatus = root.describeError(response,
                    "The profile could not be saved. Your draft is kept for retry.");
                return;
            }
            const updated = root.unwrapData(response);
            if (updated && updated.publicId) {
                equalizerModel.profiles = equalizerModel.profiles.map(function(item) {
                    return item.publicId === id ? updated : item;
                });
                equalizerModel.profilesStatus = updated.superseded === true
                    ? "Saved as revision " + updated.version + "; another change had updated this profile."
                    : "Saved current settings to \"" + String(updated.name) + "\" (revision " + updated.version + ").";
            } else {
                equalizerModel.profilesStatus = "Profile saved.";
            }
        });
    }

    function beginEditProfile(profile) {
        if (!profile) return;
        root.editingProfileId = String(profile.publicId);
        root.editProfileName = String(profile.name || "");
        root.editProfileIcon = equalizerModel.profileIcons.indexOf(profile.icon) >= 0 ? profile.icon : "custom";
        root.editProfileError = "";
    }

    function cancelEditProfile() {
        root.editingProfileId = "";
        root.editProfileError = "";
    }

    function saveProfileMetadata() {
        if (root.editingProfileId.length === 0) return;
        let name = "";
        try {
            name = equalizerModel.validateProfileName(root.editProfileName);
        } catch (error) {
            root.editProfileError = error.message;
            return;
        }
        root.editProfileError = "";
        equalizerModel.profilesBusy = true;
        const id = root.editingProfileId;
        const icon = equalizerModel.profileIcons.indexOf(root.editProfileIcon) >= 0 ? root.editProfileIcon : "custom";
        root.callPut("/api/user/eq-profiles/" + encodeURIComponent(id), { name: name, icon: icon }, function(response) {
            equalizerModel.profilesBusy = false;
            if (!response || !response.ok) {
                root.editProfileError = root.describeError(response, "The profile details could not be saved.");
                return;
            }
            const updated = root.unwrapData(response);
            if (updated && updated.publicId) {
                equalizerModel.profiles = equalizerModel.profiles.map(function(item) {
                    return item.publicId === id ? updated : item;
                });
            }
            equalizerModel.profilesStatus = "Profile details saved.";
            root.editingProfileId = "";
        });
    }

    function activateProfile(id) {
        if (!root.hasApi) {
            equalizerModel.profilesStatus = "The desktop API bridge is not connected.";
            return;
        }
        let profile = null;
        for (let i = 0; i < equalizerModel.profiles.length; ++i) {
            if (equalizerModel.profiles[i].publicId === id) profile = equalizerModel.profiles[i];
        }
        if (!profile) return;
        equalizerModel.profilesBusy = true;
        root.callPost("/api/user/eq-profiles/" + encodeURIComponent(id) + "/activate", {}, function(response) {
            equalizerModel.profilesBusy = false;
            if (!response || !response.ok) {
                equalizerModel.profilesStatus = root.describeError(response, "The profile could not be activated.");
                return;
            }
            const decoded = equalizerModel.decodeProfilePayload(profile.payload, equalizerModel.capturePayload());
            if (!decoded) {
                equalizerModel.profilesStatus = "This profile contains settings this version cannot apply. You can still export it.";
                return;
            }
            equalizerModel.applySettings(decoded);
            equalizerModel.activeProfileId = id;
            equalizerModel.dirty = false;
            equalizerModel.saveError = "";
            equalizerModel.statusMessage = "Profile \"" + String(profile.name)
                + "\" applied locally; account audio preferences unchanged.";
            equalizerModel.profilesStatus = "Activated \"" + String(profile.name)
                + "\" and applied it to local playback. Account preferences were not changed.";
            root.applyPreferencesToEngine(equalizerModel.capturePayload());
        });
    }

    function useAccountSettings() {
        equalizerModel.activeProfileId = "";
        if (root.applyAccountSettingsLocally()) {
            equalizerModel.statusMessage = "Account audio preferences applied locally.";
            equalizerModel.profilesStatus = "Using account audio preferences.";
        } else {
            equalizerModel.profilesStatus = "Using account audio preferences.";
            root.loadPreferences();
        }
    }

    function requestDeleteProfile(id) {
        root.pendingDeleteProfileId = String(id);
        root.deleteProfileError = "";
        root.deleteProfileDialogOpen = true;
    }

    function cancelDeleteProfile() {
        root.deleteProfileDialogOpen = false;
        root.pendingDeleteProfileId = "";
        root.deleteProfileError = "";
    }

    function deleteProfile(id) {
        const target = String(id === undefined ? root.pendingDeleteProfileId : id);
        if (target.length === 0) return;
        if (!root.hasApi) {
            root.deleteProfileError = "The desktop API bridge is not connected.";
            return;
        }
        equalizerModel.profilesBusy = true;
        root.callRemove("/api/user/eq-profiles/" + encodeURIComponent(target), function(response) {
            equalizerModel.profilesBusy = false;
            if (!response || !response.ok) {
                root.deleteProfileError = root.describeError(response, "The profile could not be deleted.");
                equalizerModel.profilesStatus = root.deleteProfileError;
                if (root.deleteViaDialog) {
                    Qt.callLater(function() { root.deleteProfileDialogOpen = true; });
                }
                return;
            }
            equalizerModel.profiles = equalizerModel.profiles.filter(function(item) {
                return item.publicId !== target;
            });
            if (equalizerModel.activeProfileId === target) {
                equalizerModel.activeProfileId = "";
                if (root.applyAccountSettingsLocally()) {
                    equalizerModel.profilesStatus = "Profile deleted. Using account audio preferences.";
                } else {
                    equalizerModel.profilesStatus = "Profile deleted.";
                }
            } else {
                equalizerModel.profilesStatus = "Profile deleted.";
            }
            root.deleteProfileDialogOpen = false;
            root.pendingDeleteProfileId = "";
            root.deleteProfileError = "";
        });
    }

    function openImportDialog() {
        root.importProfileName = "";
        root.importProfileIcon = "custom";
        root.importProfileText = "";
        root.importProfileError = "";
        root.importDialogOpen = true;
    }

    function closeImportDialog() {
        root.importDialogOpen = false;
        root.importProfileError = "";
    }

    function importProfile() {
        let parsed = null;
        try {
            const fallback = String(root.importProfileName).trim().length > 0 ? root.importProfileName : "Imported profile";
            parsed = equalizerModel.parseImportText(root.importProfileText, fallback);
        } catch (error) {
            root.importProfileError = error.message;
            if (root.importViaDialog) Qt.callLater(function() { root.importDialogOpen = true; });
            return;
        }
        if (!root.hasApi) {
            root.importProfileError = "The desktop API bridge is not connected.";
            if (root.importViaDialog) Qt.callLater(function() { root.importDialogOpen = true; });
            return;
        }
        root.importProfileError = "";
        equalizerModel.profilesBusy = true;
        root.callPost("/api/user/eq-profiles/", {
            name: parsed.name,
            icon: parsed.icon,
            payload: parsed.payload
        }, function(response) {
            equalizerModel.profilesBusy = false;
            if (!response || !response.ok) {
                root.importProfileError = root.describeError(response, "The profile could not be imported.");
                if (root.importViaDialog) Qt.callLater(function() { root.importDialogOpen = true; });
                return;
            }
            const profile = root.unwrapData(response);
            if (profile && profile.publicId) {
                equalizerModel.profiles = equalizerModel.profiles.concat([profile]);
                equalizerModel.profilesStatus = "Imported \"" + String(profile.name || parsed.name) + "\".";
            }
            root.importDialogOpen = false;
        });
    }

    function openExportDialog(id, format) {
        root.exportProfileId = String(id);
        root.exportFormat = format === "apo" ? "apo" : "baander";
        root.exportStatus = "";
        root.buildExportText();
        root.exportDialogOpen = true;
    }

    function setExportFormat(format) {
        root.exportFormat = format === "apo" ? "apo" : "baander";
        root.exportStatus = "";
        root.buildExportText();
    }

    function currentExportProfile() {
        for (let i = 0; i < equalizerModel.profiles.length; ++i) {
            if (equalizerModel.profiles[i].publicId === root.exportProfileId) return equalizerModel.profiles[i];
        }
        return null;
    }

    function buildExportText() {
        const profile = root.currentExportProfile();
        root.exportError = "";
        root.exportText = "";
        if (!profile) {
            root.exportError = "No profile is selected.";
            return;
        }
        try {
            root.exportText = root.exportFormat === "apo"
                ? equalizerModel.exportApoCorrection(profile)
                : equalizerModel.exportBaanderProfile(profile);
        } catch (error) {
            root.exportError = error.message;
        }
    }

    function closeExportDialog() {
        root.exportDialogOpen = false;
        root.exportStatus = "";
    }

    function copyExportText() {
        if (root.exportText.length === 0) return;
        if (exportTextArea && exportTextArea.area) {
            exportTextArea.area.selectAll();
            exportTextArea.area.copy();
            root.exportStatus = "Copied to clipboard.";
        }
    }

    // ---- Output assignments ----

    function loadOutputs() {
        equalizerModel.outputsLoading = true;
        equalizerModel.outputsError = "";
        if (!root.hasApi) {
            equalizerModel.devices = [];
            equalizerModel.assignments = [];
            equalizerModel.outputsLoading = false;
            equalizerModel.outputsLoaded = true;
            equalizerModel.outputsStatus = "Connect to load output assignments.";
            return;
        }
        let pending = 2;
        let firstError = "";
        const finish = function() {
            pending -= 1;
            if (pending > 0) return;
            equalizerModel.outputsLoading = false;
            if (firstError.length > 0) {
                equalizerModel.outputsError = firstError;
            } else {
                equalizerModel.outputsLoaded = true;
                equalizerModel.outputsError = "";
            }
        };
        root.callGet("/api/user/eq-output-assignments/", function(response) {
            if (!response || !response.ok) {
                if (firstError.length === 0) firstError = root.describeError(response, "The output assignments could not be loaded.");
            } else {
                const entry = root.unwrapData(response);
                equalizerModel.assignments = entry && Array.isArray(entry.assignments) ? entry.assignments : [];
            }
            finish();
        });
        root.callGet("/api/devices", function(response) {
            if (!response || !response.ok) {
                if (firstError.length === 0) firstError = root.describeError(response, "The registered devices could not be loaded.");
            } else {
                const list = root.unwrapData(response);
                equalizerModel.devices = Array.isArray(list) ? list : [];
            }
            finish();
        });
    }

    function outputDeviceOptions() {
        const options = [{ label: "Select a registered device", value: "" }];
        for (let i = 0; i < equalizerModel.devices.length; ++i) {
            const device = equalizerModel.devices[i];
            options.push({ label: String(device.name || device.publicId), value: String(device.publicId) });
        }
        return options;
    }

    function outputProfileOptions() {
        const options = [{ label: "Select a profile", value: "" }];
        for (let i = 0; i < equalizerModel.profiles.length; ++i) {
            const profile = equalizerModel.profiles[i];
            options.push({
                label: String(profile.name) + (profile.deviceId ? " (legacy device profile)" : ""),
                value: String(profile.publicId)
            });
        }
        return options;
    }

    function editOutputAssignment(assignment) {
        if (!assignment) return;
        root.outputEditingId = String(assignment.publicId || "");
        root.outputFormDeviceId = String(assignment.devicePublicId || "");
        root.outputFormOutputKey = String(assignment.outputKey || "");
        root.outputFormLabel = String(assignment.label || "");
        root.outputFormProfileId = String(assignment.profilePublicId || "");
        root.outputError = "";
    }

    function clearOutputForm() {
        root.outputEditingId = "";
        root.outputFormOutputKey = "";
        root.outputFormLabel = "";
        root.outputFormProfileId = "";
        root.outputError = "";
    }

    function assignOutput() {
        const deviceId = String(root.outputFormDeviceId || "").trim();
        const outputKey = String(root.outputFormOutputKey || "").trim();
        const label = String(root.outputFormLabel || "").trim();
        const profileId = String(root.outputFormProfileId || "").trim();
        if (deviceId.length === 0) {
            root.outputError = "Choose a registered device before assigning an output.";
            return;
        }
        if (outputKey.length === 0 || outputKey.length > 255) {
            root.outputError = "Output key must contain 1–255 characters.";
            return;
        }
        if (label.length === 0 || label.length > 255) {
            root.outputError = "Output name must contain 1–255 characters.";
            return;
        }
        if (profileId.length === 0) {
            root.outputError = "Choose a profile before assigning an output.";
            return;
        }
        if (!root.hasApi) {
            root.outputError = "The desktop API bridge is not connected.";
            return;
        }
        root.outputError = "";
        equalizerModel.outputsBusy = true;
        const editingId = root.outputEditingId;
        const finish = function(response) {
            equalizerModel.outputsBusy = false;
            if (!response || !response.ok) {
                root.outputError = root.describeError(response,
                    "The assignment could not be saved. Your selection is still available; try again.");
                return;
            }
            const saved = root.unwrapData(response);
            if (saved && saved.publicId) {
                if (editingId.length > 0) {
                    equalizerModel.assignments = equalizerModel.assignments.map(function(item) {
                        return item.publicId === editingId ? saved : item;
                    });
                } else {
                    equalizerModel.assignments = equalizerModel.assignments.filter(function(item) {
                        return !(item.devicePublicId === saved.devicePublicId && item.outputKey === saved.outputKey);
                    }).concat([saved]);
                }
            }
            equalizerModel.outputsStatus = "Output assignment saved.";
            root.outputEditingId = "";
        };
        if (editingId.length > 0) {
            root.callPut("/api/user/eq-output-assignments/" + encodeURIComponent(editingId), {
                outputKey: outputKey,
                label: label,
                profilePublicId: profileId
            }, finish);
        } else {
            root.callPost("/api/user/eq-output-assignments/", {
                devicePublicId: deviceId,
                outputKey: outputKey,
                label: label,
                profilePublicId: profileId
            }, finish);
        }
    }

    function deleteOutputAssignment(id) {
        if (!root.hasApi) {
            root.outputError = "The desktop API bridge is not connected.";
            return;
        }
        root.outputError = "";
        equalizerModel.outputsBusy = true;
        root.callRemove("/api/user/eq-output-assignments/" + encodeURIComponent(id), function(response) {
            equalizerModel.outputsBusy = false;
            if (!response || !response.ok) {
                root.outputError = root.describeError(response, "The output assignment could not be removed.");
                return;
            }
            equalizerModel.assignments = equalizerModel.assignments.filter(function(item) {
                return item.publicId !== id;
            });
            if (root.outputEditingId === String(id)) root.outputEditingId = "";
            equalizerModel.outputsStatus = "Output assignment removed.";
        });
    }

    function profileName(profileId) {
        for (let i = 0; i < equalizerModel.profiles.length; ++i) {
            if (equalizerModel.profiles[i].publicId === profileId) return String(equalizerModel.profiles[i].name || "");
        }
        return "Unavailable profile";
    }

    function deviceName(devicePublicId) {
        for (let i = 0; i < equalizerModel.devices.length; ++i) {
            if (equalizerModel.devices[i].publicId === devicePublicId) return String(equalizerModel.devices[i].name || devicePublicId);
        }
        return "Unavailable device";
    }

    // ---- UI ----

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        id: scrollArea
        objectName: "equalizerScrollArea"
        anchors.fill: parent

        Column {
            id: contentColumn
            x: 28
            y: 24
            width: Math.max(0, scrollArea.availableWidth - 56)
            spacing: 16

            // Header
            Item {
                width: parent.width
                height: Math.max(headerRow.implicitHeight, saveRow.implicitHeight)

                Row {
                    id: headerRow
                    width: Math.max(0, parent.width - saveRow.width - 12)
                    spacing: 14

                    Rectangle {
                        width: 48
                        height: 48
                        radius: DesktopTheme.radius.lg
                        color: DesktopTheme.color.secondary
                        border.color: DesktopTheme.color.border
                        border.width: 1
                        DesktopIcon {
                            anchors.centerIn: parent
                            name: root.iconName
                            size: 22
                            color: DesktopTheme.color.foreground
                        }
                    }

                    Column {
                        width: Math.max(0, parent.width - 62)
                        anchors.verticalCenter: parent.verticalCenter
                        spacing: 4

                        DesktopText {
                            id: headingLabel
                            objectName: "equalizerHeading"
                            width: parent.width
                            text: root.title
                            typeRole: DesktopTheme.text.title
                            color: DesktopTheme.color.foreground
                            elide: Text.ElideRight
                        }

                        DesktopText {
                            width: parent.width
                            text: root.subtitle
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }
                }

                Row {
                    id: saveRow
                    anchors.right: parent.right
                    anchors.verticalCenter: parent.verticalCenter
                    spacing: 8

                    DesktopButton {
                        objectName: "equalizerReloadButton"
                        text: "Reload"
                        variant: "ghost"
                        size: "sm"
                        iconName: "refresh"
                        enabled: !equalizerModel.saving
                        onClicked: root.loadAll()
                    }

                    DesktopButton {
                        id: saveButton
                        objectName: "equalizerSaveButton"
                        text: equalizerModel.saving ? "Saving…"
                            : (equalizerModel.activeProfileId.length > 0 ? "Apply locally" : "Save changes")
                        variant: "primary"
                        size: "sm"
                        iconName: "check"
                        enabled: equalizerModel.prefsLoaded && equalizerModel.dirty
                            && !equalizerModel.saving && !equalizerModel.hasConflict
                        onClicked: root.savePreferences()
                    }
                }
            }

            // Engine and save status
            Row {
                width: parent.width
                spacing: 8

                DesktopBadge {
                    objectName: "equalizerEngineBadge"
                    text: root.playback.outputMode === "bit-perfect" ? "Engine: Bit-perfect"
                        : (root.playback.outputMode.length > 0 ? "Engine: Processed" : "Engine: Unavailable")
                    variant: root.playback.bitPerfect ? "success" : "default"
                }
                DesktopBadge {
                    objectName: "equalizerDirtyBadge"
                    visible: equalizerModel.dirty
                    text: "Unsaved changes"
                    variant: "warning"
                }
                DesktopBadge {
                    objectName: "equalizerRevisionBadge"
                    visible: equalizerModel.prefsLoaded
                    text: "Revision " + equalizerModel.version
                    variant: "outline"
                }
                DesktopText {
                    objectName: "equalizerStatusText"
                    width: Math.max(0, parent.width - 320)
                    text: equalizerModel.statusMessage
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopText {
                objectName: "equalizerSaveError"
                visible: equalizerModel.saveError.length > 0
                width: parent.width
                text: equalizerModel.saveError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                objectName: "equalizerEqValidationError"
                visible: root.eqValidationError.length > 0
                width: parent.width
                text: root.eqValidationError
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            // Conflict resolution
            DesktopCard {
                objectName: "equalizerConflictCard"
                visible: equalizerModel.hasConflict
                width: parent.width
                title: "Audio preferences changed elsewhere"
                Column {
                    width: parent.width
                    spacing: 10
                    DesktopText {
                        width: parent.width
                        text: "The server has revision " + equalizerModel.conflictVersion
                            + " while this editor started from revision " + equalizerModel.version
                            + ". Choose which settings to keep."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.cardForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                    Row {
                        spacing: 8
                        DesktopButton {
                            objectName: "equalizerUseServerButton"
                            text: "Use server settings"
                            variant: "outline"
                            size: "sm"
                            onClicked: root.useServerConflict()
                        }
                        DesktopButton {
                            objectName: "equalizerOverwriteButton"
                            text: "Overwrite with mine"
                            variant: "primary"
                            size: "sm"
                            onClicked: root.overwriteConflict()
                        }
                    }
                }
            }

            // Loading / error / content
            DesktopCard {
                objectName: "equalizerLoadingCard"
                visible: equalizerModel.prefsLoading
                width: parent.width
                Row {
                    spacing: 10
                    DesktopSpinner {
                        width: 20
                        height: 20
                        anchors.verticalCenter: parent.verticalCenter
                    }
                    DesktopText {
                        text: "Loading audio preferences…"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }
                }
            }

            DesktopErrorState {
                objectName: "equalizerPrefsErrorState"
                visible: !equalizerModel.prefsLoading && equalizerModel.prefsError.length > 0
                width: parent.width
                height: 200
                title: "Audio preferences unavailable"
                message: equalizerModel.prefsError
                onRetryRequested: root.loadPreferences()
            }

            Column {
                id: mainContent
                objectName: "equalizerMainContent"
                visible: !equalizerModel.prefsLoading && equalizerModel.prefsError.length === 0
                width: parent.width
                spacing: 16

                // Visualizer / analyzer card
                DesktopCard {
                    width: parent.width
                    title: "Input analyzer & visualizer"

                    Column {
                        width: parent.width
                        spacing: 10

                        Flow {
                            width: parent.width
                            spacing: 4
                            Repeater {
                                model: equalizerModel.visualizerModes
                                delegate: DesktopButton {
                                    readonly property string modeId: String(modelData.value)
                                    objectName: "equalizerVisualizerMode-" + modeId
                                    text: String(modelData.label)
                                    size: "sm"
                                    variant: equalizerModel.visualizerMode === modeId ? "secondary" : "ghost"
                                    onClicked: equalizerModel.setVisualizerMode(modeId)
                                }
                            }
                        }

                        Rectangle {
                            width: parent.width
                            height: 190
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.muted
                            border.color: DesktopTheme.color.border
                            border.width: 1
                            clip: true

                            DesktopVisualizer {
                                id: visualizer
                                objectName: "equalizerVisualizer"
                                anchors.fill: parent
                                model: equalizerModel
                                controller: root.controller
                            }
                        }

                        DesktopText {
                            objectName: "equalizerVisualizerLimitation"
                            width: parent.width
                            text: visualizer.limitationText
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        Row {
                            width: parent.width
                            spacing: 18
                            DesktopText {
                                text: visualizer.modeSummary
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }
                            DesktopText {
                                text: "Engine: " + (root.playback.state.length > 0 ? root.playback.state : "idle")
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }
                            DesktopText {
                                text: "Mode: " + root.playback.outputMode
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }
                        }
                    }
                }

                // Equalizer card
                DesktopCard {
                    width: parent.width
                    title: "Equalizer"

                    Column {
                        width: parent.width
                        spacing: 12

                        Row {
                            width: parent.width
                            spacing: 10

                            DesktopSwitch {
                                objectName: "equalizerEnabledSwitch"
                                checked: equalizerModel.enabled
                                text: "EQ enabled"
                                onToggled: function(checked) { equalizerModel.setEnabled(checked) }
                            }

                            Item { width: Math.max(0, parent.width - 420); height: 1 }

                            DesktopButton {
                                id: graphicModeButton
                                objectName: "equalizerGraphicModeButton"
                                text: "Simple"
                                size: "sm"
                                variant: equalizerModel.eqMode === "graphic" ? "secondary" : "ghost"
                                onClicked: equalizerModel.setEqMode("graphic")
                            }
                            DesktopButton {
                                id: parametricModeButton
                                objectName: "equalizerParametricModeButton"
                                text: "Parametric"
                                size: "sm"
                                variant: equalizerModel.eqMode === "parametric" ? "secondary" : "ghost"
                                onClicked: equalizerModel.setEqMode("parametric")
                            }
                            DesktopButton {
                                id: resetEqButton
                                objectName: "equalizerResetEqButton"
                                text: "Reset EQ"
                                size: "sm"
                                variant: "outline"
                                iconName: "refresh"
                                onClicked: equalizerModel.resetEq()
                            }
                        }

                        Row {
                            width: parent.width
                            spacing: 10

                            DesktopText {
                                text: "Input preamp"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                                anchors.verticalCenter: parent.verticalCenter
                            }
                            DesktopSlider {
                                objectName: "equalizerPreampSlider"
                                width: Math.max(120, parent.width - 190)
                                from: -24
                                to: 24
                                stepSize: 0.1
                                value: equalizerModel.preampDb
                                onMoved: function(value) { equalizerModel.setPreampDb(value) }
                            }
                            DesktopText {
                                objectName: "equalizerPreampValue"
                                width: 64
                                text: (equalizerModel.preampDb >= 0 ? "+" : "") + equalizerModel.preampDb.toFixed(1) + " dB"
                                typeRole: DesktopTheme.text.bodySm
                                mono: true
                                horizontalAlignment: Text.AlignRight
                                anchors.verticalCenter: parent.verticalCenter
                            }
                        }

                        // Presets
                        Flow {
                            width: parent.width
                            spacing: 4
                            Repeater {
                                model: equalizerModel.presetNames
                                delegate: DesktopButton {
                                    readonly property string presetName: String(modelData)
                                    objectName: "equalizerPreset-" + presetName
                                    text: presetName
                                    size: "sm"
                                    variant: equalizerModel.preset === presetName ? "secondary" : "ghost"
                                    onClicked: equalizerModel.applyPreset(presetName)
                                }
                            }
                        }

                        // Graphic 10-band controls
                        Item {
                            visible: equalizerModel.eqMode === "graphic"
                            width: parent.width
                            height: visible ? graphicRow.implicitHeight + 4 : 0

                            Row {
                                id: graphicRow
                                width: parent.width
                                spacing: 4
                                Repeater {
                                    id: bandRepeater
                                    objectName: "equalizerBandRepeater"
                                    model: equalizerModel.bands
                                    delegate: Item {
                                        width: Math.max(34, (graphicRow.width - 36) / 10)
                                        height: 190

                                        Column {
                                            anchors.fill: parent
                                            spacing: 4

                                            DesktopText {
                                                width: parent.width
                                                text: equalizerModel.bandLabels[index]
                                                typeRole: DesktopTheme.text.label
                                                color: DesktopTheme.color.mutedForeground
                                                horizontalAlignment: Text.AlignHCenter
                                            }

                                            DesktopSlider {
                                                objectName: "equalizerBandSlider-" + index
                                                anchors.horizontalCenter: parent.horizontalCenter
                                                width: 24
                                                height: 112
                                                orientation: Qt.Vertical
                                                from: -12
                                                to: 12
                                                stepSize: 0.5
                                                value: modelData.gain
                                                onMoved: function(value) { equalizerModel.setBandGain(index, value) }
                                            }

                                            DesktopText {
                                                objectName: "equalizerBandValue-" + index
                                                width: parent.width
                                                text: (modelData.gain >= 0 ? "+" : "") + Number(modelData.gain).toFixed(1)
                                                typeRole: DesktopTheme.text.caption
                                                mono: true
                                                horizontalAlignment: Text.AlignHCenter
                                                color: modelData.gain > 0 ? DesktopTheme.color.accentText
                                                    : (modelData.gain < 0 ? DesktopTheme.color.mutedForeground : DesktopTheme.color.foreground)
                                            }
                                        }
                                    }
                                }
                            }
                        }

                        // Parametric controls
                        Column {
                            visible: equalizerModel.eqMode === "parametric"
                            width: parent.width
                            spacing: 10

                            EqualizerCurve {
                                objectName: "equalizerParametricCurve"
                                width: parent.width
                                height: 190
                                model: equalizerModel
                            }

                            DesktopText {
                                width: parent.width
                                text: "Drag points in the web player or edit the filters below. Frequency 20–20000 Hz, gain ±24 dB, Q 0.1–20. Press Enter to apply a value."
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            DesktopText {
                                objectName: "equalizerFilterError"
                                visible: root.filterError.length > 0
                                width: parent.width
                                text: root.filterError
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.destructive
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            Column {
                                id: filterListColumn
                                width: parent.width
                                spacing: 8
                                Repeater {
                                    id: filterRepeater
                                    objectName: "equalizerFilterRepeater"
                                    model: equalizerModel.filters
                                    delegate: Rectangle {
                                        width: filterListColumn.width
                                        height: filterDelegateColumn.implicitHeight + 20
                                        radius: DesktopTheme.radius.md
                                        color: DesktopTheme.color.background
                                        border.color: DesktopTheme.color.border
                                        border.width: 1

                                        Column {
                                            id: filterDelegateColumn
                                            x: 10
                                            y: 8
                                            width: parent.width - 20
                                            spacing: 6

                                            Row {
                                                width: parent.width
                                                spacing: 8

                                                DesktopCheckBox {
                                                    objectName: "equalizerFilterEnabled-" + index
                                                    checked: modelData.enabled
                                                    text: "Filter " + (index + 1)
                                                    onToggled: function(checked) { equalizerModel.updateFilter(index, { enabled: checked }) }
                                                }
                                                Item { width: Math.max(0, parent.width - 320); height: 1 }
                                                DesktopButton {
                                                    objectName: "equalizerRemoveFilter-" + index
                                                    text: "Remove"
                                                    size: "sm"
                                                    variant: "ghost"
                                                    destructive: false
                                                    onClicked: equalizerModel.removeFilter(index)
                                                }
                                            }

                                            Flow {
                                                width: parent.width
                                                spacing: 8

                                                DesktopComboBox {
                                                    objectName: "equalizerFilterType-" + index
                                                    width: 118
                                                    height: 34
                                                    options: [
                                                        { label: "Peaking", value: "peaking" },
                                                        { label: "Low shelf", value: "lowshelf" },
                                                        { label: "High shelf", value: "highshelf" }
                                                    ]
                                                    value: modelData.type
                                                    onOptionSelected: function(value) { equalizerModel.updateFilter(index, { type: value }) }
                                                }

                                                DesktopTextField {
                                                    id: filterFrequencyField
                                                    objectName: "equalizerFilterFrequency-" + index
                                                    width: 128
                                                    label: "Frequency (Hz)"
                                                    text: String(Number(modelData.frequency).toFixed(2)).replace(/\.00$/, "")
                                                    onAccepted: root.applyFilterField(index, "frequency", filterFrequencyField.text)
                                                }

                                                DesktopTextField {
                                                    id: filterGainField
                                                    objectName: "equalizerFilterGain-" + index
                                                    width: 110
                                                    label: "Gain (dB)"
                                                    text: String(Number(modelData.gain).toFixed(2)).replace(/\.00$/, "")
                                                    onAccepted: root.applyFilterField(index, "gain", filterGainField.text)
                                                }

                                                DesktopTextField {
                                                    id: filterQField
                                                    objectName: "equalizerFilterQ-" + index
                                                    width: 96
                                                    label: "Q"
                                                    text: String(Number(modelData.q).toFixed(2)).replace(/\.00$/, "")
                                                    onAccepted: root.applyFilterField(index, "q", filterQField.text)
                                                }
                                            }
                                        }
                                    }
                                }
                            }

                            Row {
                                spacing: 8
                                DesktopButton {
                                    id: addFilterButton
                                    objectName: "equalizerAddFilterButton"
                                    text: "Add filter"
                                    size: "sm"
                                    variant: "outline"
                                    enabled: equalizerModel.filters.length < equalizerModel.maxFilters
                                    onClicked: equalizerModel.addFilter()
                                }
                                DesktopText {
                                    text: equalizerModel.filters.length + " of " + equalizerModel.maxFilters + " filters"
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    anchors.verticalCenter: parent.verticalCenter
                                }
                            }
                        }
                    }
                }

                // Processing card
                DesktopCard {
                    width: parent.width
                    title: "Processing"

                    Column {
                        width: parent.width
                        spacing: 12

                        DesktopText {
                            objectName: "equalizerProcessingNote"
                            width: parent.width
                            text: "The Qt music engine applies the full processing chain in your saved stage order through mpv's lavfi filters: EQ and preamp, compressor, stereo width, crossfeed, loudness contour, master gain and loudness normalisation."
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        // EQ stage summary
                        Rectangle {
                            width: parent.width
                            height: 78
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.background
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                x: 12
                                y: 8
                                width: parent.width - 24
                                spacing: 4
                                Row {
                                    spacing: 8
                                    DesktopText { text: "EQ"; typeRole: DesktopTheme.text.bodySm; fontWeight: 500 }
                                    DesktopBadge { text: "Supported"; variant: "success" }
                                    DesktopBadge { text: equalizerModel.eqMode === "parametric" ? "Parametric" : "10-band graphic"; variant: "outline" }
                                }
                                DesktopText {
                                    width: parent.width
                                    text: "Preamp " + (equalizerModel.preampDb >= 0 ? "+" : "") + equalizerModel.preampDb.toFixed(1)
                                        + " dB · master gain " + (equalizerModel.masterGain >= 0 ? "+" : "") + equalizerModel.masterGain.toFixed(1) + " dB"
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }
                            }
                        }

                        // Master gain and normalization
                        Rectangle {
                            width: parent.width
                            height: processingSupportedColumn.implicitHeight + 20
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.background
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: processingSupportedColumn
                                x: 12
                                y: 8
                                width: parent.width - 24
                                spacing: 8

                                Row {
                                    spacing: 8
                                    DesktopText { text: "Master gain & loudness normalization"; typeRole: DesktopTheme.text.bodySm; fontWeight: 500 }
                                    DesktopBadge { text: "Supported"; variant: "success" }
                                }

                                Row {
                                    width: parent.width
                                    spacing: 8
                                    DesktopText {
                                        text: "Master gain"
                                        width: 100
                                        typeRole: DesktopTheme.text.label
                                        color: DesktopTheme.color.mutedForeground
                                        anchors.verticalCenter: parent.verticalCenter
                                    }
                                    DesktopSlider {
                                        objectName: "equalizerMasterGainSlider"
                                        width: Math.max(120, parent.width - 190)
                                        from: -12
                                        to: 12
                                        stepSize: 0.5
                                        value: equalizerModel.masterGain
                                        onMoved: function(value) { equalizerModel.setMasterGain(value) }
                                    }
                                    DesktopText {
                                        objectName: "equalizerMasterGainValue"
                                        width: 64
                                        text: (equalizerModel.masterGain >= 0 ? "+" : "") + equalizerModel.masterGain.toFixed(1) + " dB"
                                        typeRole: DesktopTheme.text.bodySm
                                        mono: true
                                        horizontalAlignment: Text.AlignRight
                                        anchors.verticalCenter: parent.verticalCenter
                                    }
                                }

                                Row {
                                    width: parent.width
                                    spacing: 12
                                    DesktopSwitch {
                                        id: normalizationSwitch
                                        objectName: "equalizerNormalizationSwitch"
                                        checked: equalizerModel.normalizationEnabled
                                        text: "Loudness normalization"
                                        onToggled: function(checked) { equalizerModel.setNormalizationEnabled(checked) }
                                    }
                                    DesktopText {
                                        text: "Engine gain " + (root.playback.normalizationGainDb >= 0 ? "+" : "")
                                            + Number(root.playback.normalizationGainDb).toFixed(1) + " dB"
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        anchors.verticalCenter: parent.verticalCenter
                                    }
                                }

                                Column {
                                    width: parent.width
                                    spacing: 6
                                    DesktopText {
                                        text: "Loudness target (LUFS)"
                                        typeRole: DesktopTheme.text.label
                                        color: DesktopTheme.color.mutedForeground
                                    }
                                    Flow {
                                        width: parent.width
                                        spacing: 4
                                        Repeater {
                                            model: equalizerModel.loudnessPresets
                                            delegate: DesktopButton {
                                                objectName: "equalizerLoudnessPreset-" + String(modelData.value)
                                                text: String(modelData.name) + " (" + String(modelData.value) + ")"
                                                size: "sm"
                                                variant: Math.abs(equalizerModel.targetLufs - modelData.value) < 0.001 ? "secondary" : "ghost"
                                                enabled: equalizerModel.normalizationEnabled
                                                onClicked: root.setTargetLufsPreset(modelData.value)
                                            }
                                        }
                                    }
                                    Row {
                                        spacing: 8
                                        DesktopTextField {
                                            id: targetLufsField
                                            objectName: "equalizerTargetLufsField"
                                            width: 150
                                            enabled: equalizerModel.normalizationEnabled
                                            text: root.targetLufsDraft
                                            placeholderText: "-14"
                                            errorText: root.targetLufsError
                                            onAccepted: root.commitTargetLufs()
                                        }
                                        DesktopButton {
                                            objectName: "equalizerTargetLufsApplyButton"
                                            text: "Apply"
                                            size: "sm"
                                            enabled: equalizerModel.normalizationEnabled
                                            anchors.bottom: parent.bottom
                                            onClicked: root.commitTargetLufs()
                                        }
                                    }
                                    Connections {
                                        target: targetLufsField.input
                                        function onTextChanged() {
                                            if (root.targetLufsDraft !== targetLufsField.input.text) {
                                                root.targetLufsDraft = targetLufsField.input.text;
                                                root.targetLufsError = "";
                                            }
                                        }
                                    }
                                    DesktopText {
                                        width: parent.width
                                        text: "Playback gain limits still apply, so some recordings may not reach this target."
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        wrapMode: Text.WordWrap
                                        elide: Text.ElideNone
                                    }
                                }
                            }
                        }

                        // Custom DSP chain
                        Rectangle {
                            objectName: "equalizerProcessingStages"
                            width: parent.width
                            height: processingStagesColumn.implicitHeight + 20
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.background
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: processingStagesColumn
                                x: 12
                                y: 8
                                width: parent.width - 24
                                spacing: 10

                                Row {
                                    spacing: 8
                                    DesktopText {
                                        text: "Custom DSP chain"
                                        typeRole: DesktopTheme.text.bodySm
                                        fontWeight: 500
                                    }
                                    DesktopBadge { text: "Supported"; variant: "success" }
                                }

                                DesktopText {
                                    text: "Stages run in this order; each enabled stage is rendered by mpv's lavfi audio filter graph."
                                    width: parent.width
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }

                                DesktopText {
                                    text: "Stage order"
                                    typeRole: DesktopTheme.text.label
                                    color: DesktopTheme.color.mutedForeground
                                }

                                Column {
                                    width: parent.width
                                    spacing: 4
                                    Repeater {
                                        model: equalizerModel.chainOrder
                                        delegate: Row {
                                            width: processingStagesColumn.width
                                            height: 30
                                            spacing: 6
                                            DesktopText {
                                                width: 24
                                                text: String(index + 1) + "."
                                                typeRole: DesktopTheme.text.caption
                                                color: DesktopTheme.color.mutedForeground
                                                anchors.verticalCenter: parent.verticalCenter
                                            }
                                            DesktopText {
                                                width: 190
                                                text: equalizerModel.chainLabels[String(modelData)] || String(modelData)
                                                typeRole: DesktopTheme.text.bodySm
                                                color: DesktopTheme.color.foreground
                                                anchors.verticalCenter: parent.verticalCenter
                                            }
                                            DesktopButton {
                                                objectName: "equalizerChainUp-" + index
                                                text: "Up"
                                                size: "sm"
                                                variant: "outline"
                                                enabled: index > 0
                                                onClicked: equalizerModel.moveChainStage(index, -1)
                                            }
                                            DesktopButton {
                                                objectName: "equalizerChainDown-" + index
                                                text: "Down"
                                                size: "sm"
                                                variant: "outline"
                                                enabled: index < equalizerModel.chainOrder.length - 1
                                                onClicked: equalizerModel.moveChainStage(index, 1)
                                            }
                                        }
                                    }
                                }

                                // Compressor
                                Row {
                                    width: parent.width
                                    spacing: 8
                                    DesktopSwitch {
                                        objectName: "equalizerCompressionSwitch"
                                        checked: equalizerModel.compressionEnabled
                                        text: "Compressor"
                                        onToggled: function(checked) { equalizerModel.setCompressionEnabled(checked) }
                                    }
                                    DesktopBadge { text: "lavfi acompressor"; variant: "outline" }
                                }
                                Row {
                                    width: parent.width
                                    spacing: 8
                                    DesktopText { text: "Threshold"; width: 100; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground; anchors.verticalCenter: parent.verticalCenter }
                                    DesktopSlider {
                                        objectName: "equalizerCompressorThresholdSlider"
                                        width: Math.max(120, parent.width - 190)
                                        from: -50
                                        to: 0
                                        stepSize: 1
                                        value: equalizerModel.compressorThreshold
                                        onMoved: function(value) { equalizerModel.setCompressorThreshold(value) }
                                    }
                                    DesktopText {
                                        width: 70
                                        text: Number(equalizerModel.compressorThreshold).toFixed(0) + " dB"
                                        typeRole: DesktopTheme.text.bodySm
                                        mono: true
                                        horizontalAlignment: Text.AlignRight
                                        anchors.verticalCenter: parent.verticalCenter
                                    }
                                }
                                Row {
                                    width: parent.width
                                    spacing: 8
                                    DesktopText { text: "Ratio"; width: 100; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground; anchors.verticalCenter: parent.verticalCenter }
                                    DesktopSlider {
                                        objectName: "equalizerCompressorRatioSlider"
                                        width: Math.max(120, parent.width - 190)
                                        from: 1
                                        to: 20
                                        stepSize: 0.5
                                        value: equalizerModel.compressorRatio
                                        onMoved: function(value) { equalizerModel.setCompressorRatio(value) }
                                    }
                                    DesktopText {
                                        width: 70
                                        text: Number(equalizerModel.compressorRatio).toFixed(1) + ":1"
                                        typeRole: DesktopTheme.text.bodySm
                                        mono: true
                                        horizontalAlignment: Text.AlignRight
                                        anchors.verticalCenter: parent.verticalCenter
                                    }
                                }
                                Row {
                                    width: parent.width
                                    spacing: 8
                                    DesktopText { text: "Knee"; width: 100; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground; anchors.verticalCenter: parent.verticalCenter }
                                    DesktopSlider {
                                        objectName: "equalizerCompressorKneeSlider"
                                        width: Math.max(120, parent.width - 190)
                                        from: 0
                                        to: 40
                                        stepSize: 1
                                        value: equalizerModel.compressorKnee
                                        onMoved: function(value) { equalizerModel.setCompressorKnee(value) }
                                    }
                                    DesktopText {
                                        width: 70
                                        text: Number(equalizerModel.compressorKnee).toFixed(0) + " dB"
                                        typeRole: DesktopTheme.text.bodySm
                                        mono: true
                                        horizontalAlignment: Text.AlignRight
                                        anchors.verticalCenter: parent.verticalCenter
                                    }
                                }
                                Row {
                                    width: parent.width
                                    spacing: 8
                                    DesktopText { text: "Attack"; width: 100; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground; anchors.verticalCenter: parent.verticalCenter }
                                    DesktopSlider {
                                        objectName: "equalizerCompressorAttackSlider"
                                        width: Math.max(120, parent.width - 190)
                                        from: 0.1
                                        to: 100
                                        stepSize: 0.1
                                        value: equalizerModel.compressorAttack
                                        onMoved: function(value) { equalizerModel.setCompressorAttack(value) }
                                    }
                                    DesktopText {
                                        width: 70
                                        text: Number(equalizerModel.compressorAttack).toFixed(1) + " ms"
                                        typeRole: DesktopTheme.text.bodySm
                                        mono: true
                                        horizontalAlignment: Text.AlignRight
                                        anchors.verticalCenter: parent.verticalCenter
                                    }
                                }
                                Row {
                                    width: parent.width
                                    spacing: 8
                                    DesktopText { text: "Release"; width: 100; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground; anchors.verticalCenter: parent.verticalCenter }
                                    DesktopSlider {
                                        objectName: "equalizerCompressorReleaseSlider"
                                        width: Math.max(120, parent.width - 190)
                                        from: 10
                                        to: 1000
                                        stepSize: 10
                                        value: equalizerModel.compressorRelease
                                        onMoved: function(value) { equalizerModel.setCompressorRelease(value) }
                                    }
                                    DesktopText {
                                        width: 70
                                        text: Number(equalizerModel.compressorRelease).toFixed(0) + " ms"
                                        typeRole: DesktopTheme.text.bodySm
                                        mono: true
                                        horizontalAlignment: Text.AlignRight
                                        anchors.verticalCenter: parent.verticalCenter
                                    }
                                }

                                // Stereo width
                                Row {
                                    width: parent.width
                                    spacing: 8
                                    DesktopSwitch {
                                        objectName: "equalizerStereoSwitch"
                                        checked: equalizerModel.stereoEnabled
                                        text: "Stereo width"
                                        onToggled: function(checked) { equalizerModel.setStereoEnabled(checked) }
                                    }
                                    DesktopText { text: "Mode"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground; anchors.verticalCenter: parent.verticalCenter }
                                    Repeater {
                                        model: ["normal", "mid", "side"]
                                        delegate: DesktopButton {
                                            objectName: "equalizerStereoMode-" + String(modelData)
                                            text: String(modelData)
                                            size: "sm"
                                            variant: equalizerModel.stereoMode === String(modelData) ? "secondary" : "ghost"
                                            onClicked: equalizerModel.setStereoMode(String(modelData))
                                        }
                                    }
                                }
                                Row {
                                    width: parent.width
                                    spacing: 8
                                    DesktopText { text: "Width"; width: 100; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground; anchors.verticalCenter: parent.verticalCenter }
                                    DesktopSlider {
                                        objectName: "equalizerStereoWidthSlider"
                                        width: Math.max(120, parent.width - 190)
                                        from: 0
                                        to: 2
                                        stepSize: 0.05
                                        value: equalizerModel.stereoWidth
                                        onMoved: function(value) { equalizerModel.setStereoWidth(value) }
                                    }
                                    DesktopText {
                                        width: 70
                                        text: Number(equalizerModel.stereoWidth).toFixed(2)
                                        typeRole: DesktopTheme.text.bodySm
                                        mono: true
                                        horizontalAlignment: Text.AlignRight
                                        anchors.verticalCenter: parent.verticalCenter
                                    }
                                }

                                // Crossfeed
                                Row {
                                    width: parent.width
                                    spacing: 8
                                    DesktopSwitch {
                                        objectName: "equalizerCrossfeedSwitch"
                                        checked: equalizerModel.crossfeedEnabled
                                        text: "Crossfeed"
                                        onToggled: function(checked) { equalizerModel.setCrossfeedEnabled(checked) }
                                    }
                                    DesktopText { text: "Preset"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground; anchors.verticalCenter: parent.verticalCenter }
                                    Repeater {
                                        model: ["light", "normal", "heavy"]
                                        delegate: DesktopButton {
                                            objectName: "equalizerCrossfeedPreset-" + String(modelData)
                                            text: String(modelData)
                                            size: "sm"
                                            variant: equalizerModel.crossfeedPreset === String(modelData) ? "secondary" : "ghost"
                                            onClicked: equalizerModel.setCrossfeedPreset(String(modelData))
                                        }
                                    }
                                }

                                // Loudness contour
                                Row {
                                    width: parent.width
                                    spacing: 8
                                    DesktopSwitch {
                                        objectName: "equalizerLoudnessContourSwitch"
                                        checked: equalizerModel.loudnessContourEnabled
                                        text: "Loudness contour"
                                        onToggled: function(checked) { equalizerModel.setLoudnessContourEnabled(checked) }
                                    }
                                    DesktopText {
                                        width: Math.max(0, parent.width - 180)
                                        text: "Low-volume loudness gain follows the playback volume (web ISO 226 approximation)."
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        wrapMode: Text.WordWrap
                                        elide: Text.ElideNone
                                        anchors.verticalCenter: parent.verticalCenter
                                    }
                                }
                            }
                        }
                    }
                }

                // A/B compare card
                DesktopCard {
                    width: parent.width
                    title: "A/B compare"

                    Column {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            width: parent.width
                            text: "Capture the current settings into local slots A or B, then switch between them. Applying a slot marks the preferences dirty and saves them when you choose to switch."
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        Row {
                            spacing: 12

                            Column {
                                spacing: 4
                                DesktopButton {
                                    objectName: "equalizerCaptureAButton"
                                    width: 180
                                    text: "Capture slot A"
                                    size: "sm"
                                    variant: equalizerModel.activeSlot === "A" ? "secondary" : "outline"
                                    onClicked: equalizerModel.captureSlot("A")
                                }
                                DesktopText {
                                    text: equalizerModel.slotA
                                        ? "Saved " + new Date(equalizerModel.slotA.timestamp).toLocaleTimeString()
                                        : "Click to capture"
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }
                                Row {
                                    spacing: 4
                                    DesktopButton {
                                        objectName: "equalizerApplyAButton"
                                        text: "Apply A"
                                        size: "sm"
                                        variant: "ghost"
                                        enabled: equalizerModel.slotA !== null
                                        onClicked: { equalizerModel.applySlot("A"); root.savePreferences(); }
                                    }
                                    DesktopButton {
                                        objectName: "equalizerClearAButton"
                                        text: "Clear"
                                        size: "sm"
                                        variant: "ghost"
                                        enabled: equalizerModel.slotA !== null
                                        onClicked: equalizerModel.clearSlot("A")
                                    }
                                }
                            }

                            Column {
                                spacing: 4
                                DesktopButton {
                                    objectName: "equalizerCaptureBButton"
                                    width: 180
                                    text: "Capture slot B"
                                    size: "sm"
                                    variant: equalizerModel.activeSlot === "B" ? "secondary" : "outline"
                                    onClicked: equalizerModel.captureSlot("B")
                                }
                                DesktopText {
                                    text: equalizerModel.slotB
                                        ? "Saved " + new Date(equalizerModel.slotB.timestamp).toLocaleTimeString()
                                        : "Click to capture"
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }
                                Row {
                                    spacing: 4
                                    DesktopButton {
                                        objectName: "equalizerApplyBButton"
                                        text: "Apply B"
                                        size: "sm"
                                        variant: "ghost"
                                        enabled: equalizerModel.slotB !== null
                                        onClicked: { equalizerModel.applySlot("B"); root.savePreferences(); }
                                    }
                                    DesktopButton {
                                        objectName: "equalizerClearBButton"
                                        text: "Clear"
                                        size: "sm"
                                        variant: "ghost"
                                        enabled: equalizerModel.slotB !== null
                                        onClicked: equalizerModel.clearSlot("B")
                                    }
                                }
                            }

                            Column {
                                spacing: 4
                                anchors.verticalCenter: parent.verticalCenter
                                DesktopButton {
                                    id: toggleCompareButton
                                    objectName: "equalizerToggleCompareButton"
                                    text: equalizerModel.activeSlot === "A" ? "Toggle to B" : "Toggle to A"
                                    size: "sm"
                                    variant: "ghost"
                                    enabled: equalizerModel.slotA !== null && equalizerModel.slotB !== null
                                    onClicked: { equalizerModel.toggleCompare(); root.savePreferences(); }
                                }
                                DesktopButton {
                                    objectName: "equalizerClearCompareButton"
                                    text: "Clear all"
                                    size: "sm"
                                    variant: "ghost"
                                    enabled: equalizerModel.slotA !== null || equalizerModel.slotB !== null
                                    onClicked: equalizerModel.clearCompare()
                                }
                            }
                        }
                    }
                }

                // Profiles card
                DesktopCard {
                    width: parent.width
                    title: "EQ profiles"

                    Column {
                        width: parent.width
                        spacing: 10

                        Row {
                            width: parent.width
                            spacing: 8

                            DesktopButton {
                                objectName: "equalizerUseAccountButton"
                                text: "Use account settings"
                                size: "sm"
                                variant: "outline"
                                enabled: equalizerModel.activeProfileId.length > 0
                                onClicked: root.useAccountSettings()
                            }
                            DesktopButton {
                                objectName: "equalizerNewProfileButton"
                                text: root.showCreateProfileForm ? "Close form" : "+ New"
                                size: "sm"
                                variant: "outline"
                                onClicked: root.toggleCreateProfileForm()
                            }
                            DesktopButton {
                                objectName: "equalizerImportProfileButton"
                                text: "Import profile"
                                size: "sm"
                                variant: "outline"
                                onClicked: root.openImportDialog()
                            }
                        }

                        Row {
                            objectName: "equalizerProfilesLoading"
                            visible: equalizerModel.profilesLoading
                            spacing: 8
                            DesktopSpinner { width: 18; height: 18; anchors.verticalCenter: parent.verticalCenter }
                            DesktopText {
                                text: "Loading EQ profiles…"
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                anchors.verticalCenter: parent.verticalCenter
                            }
                        }

                        DesktopText {
                            objectName: "equalizerProfilesStatus"
                            visible: equalizerModel.profilesStatus.length > 0
                            width: parent.width
                            text: equalizerModel.profilesStatus
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopErrorState {
                            objectName: "equalizerProfilesErrorState"
                            visible: !equalizerModel.profilesLoading && equalizerModel.profilesError.length > 0
                            width: parent.width
                            height: 180
                            title: "EQ profiles unavailable"
                            message: equalizerModel.profilesError
                            onRetryRequested: root.loadProfiles()
                        }

                        DesktopCard {
                            objectName: "equalizerCreateProfileForm"
                            visible: root.showCreateProfileForm
                            width: parent.width
                            padding: 12
                            Column {
                                width: parent.width
                                spacing: 8
                                DesktopTextField {
                                    id: newProfileNameField
                                    objectName: "equalizerNewProfileNameField"
                                    width: parent.width
                                    label: "Profile name"
                                    placeholderText: "Profile name"
                                    text: root.newProfileName
                                    maximumLength: 255
                                    errorText: root.profileFormError
                                    onAccepted: root.createProfile()
                                }
                                Connections {
                                    target: newProfileNameField.input
                                    function onTextChanged() {
                                        if (root.newProfileName !== newProfileNameField.input.text) root.newProfileName = newProfileNameField.input.text;
                                    }
                                }
                                DesktopComboBox {
                                    objectName: "equalizerNewProfileIconBox"
                                    width: 180
                                    options: equalizerModel.profileIcons.map(function(icon) {
                                        return { label: equalizerModel.profileIconLabels[icon] + " — " + icon, value: icon };
                                    })
                                    value: root.newProfileIcon
                                    onOptionSelected: function(value) { root.newProfileIcon = value }
                                }
                                Row {
                                    spacing: 8
                                    DesktopButton {
                                        objectName: "equalizerCreateProfileButton"
                                        text: "Create"
                                        size: "sm"
                                        variant: "primary"
                                        enabled: !equalizerModel.profilesBusy
                                        onClicked: root.createProfile()
                                    }
                                    DesktopButton {
                                        text: "Cancel"
                                        size: "sm"
                                        variant: "ghost"
                                        onClicked: { root.showCreateProfileForm = false; root.profileFormError = ""; }
                                    }
                                }
                            }
                        }

                        DesktopText {
                            objectName: "equalizerProfilesEmpty"
                            visible: equalizerModel.profilesLoaded && equalizerModel.profiles.length === 0
                                && !root.showCreateProfileForm && equalizerModel.profilesError.length === 0
                            width: parent.width
                            text: "No profiles yet. Create one to save EQ settings per device."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        Column {
                            id: profileListColumn
                            width: parent.width
                            spacing: 6
                            Repeater {
                                id: profileRepeater
                                objectName: "equalizerProfileRepeater"
                                model: equalizerModel.profiles
                                delegate: Rectangle {
                                    objectName: "equalizerProfileRow-" + index
                                    width: profileListColumn.width
                                    height: profileDelegateColumn.implicitHeight + 16
                                    radius: DesktopTheme.radius.md
                                    color: equalizerModel.activeProfileId === modelData.publicId
                                        ? DesktopTheme.color.highlight : DesktopTheme.color.background
                                    border.color: equalizerModel.activeProfileId === modelData.publicId
                                        ? DesktopTheme.color.accentText : DesktopTheme.color.border
                                    border.width: 1

                                    Column {
                                        id: profileDelegateColumn
                                        x: 10
                                        y: 8
                                        width: parent.width - 20
                                        spacing: 6

                                        Row {
                                            width: parent.width
                                            spacing: 8
                                            DesktopText {
                                                text: String(modelData.icon ? equalizerModel.profileIconLabels[modelData.icon] || modelData.icon : "...")
                                                width: 42
                                                typeRole: DesktopTheme.text.caption
                                                color: DesktopTheme.color.mutedForeground
                                            }
                                            DesktopText {
                                                text: String(modelData.name || "")
                                                width: Math.max(80, parent.width - 260)
                                                typeRole: DesktopTheme.text.bodySm
                                                fontWeight: 500
                                                elide: Text.ElideRight
                                            }
                                            DesktopBadge {
                                                visible: modelData.isDefault === true
                                                text: "Default"
                                                variant: "outline"
                                            }
                                        }

                                        DesktopText {
                                            width: parent.width
                                            text: "Revision " + String(modelData.version || 0)
                                                + (modelData.updatedAt ? " · Saved " + String(modelData.updatedAt) : "")
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                        }

                                        Flow {
                                            width: parent.width
                                            spacing: 4
                                            DesktopButton {
                                                objectName: "equalizerProfileActivate-" + index
                                                text: "Use"
                                                size: "sm"
                                                variant: equalizerModel.activeProfileId === modelData.publicId ? "secondary" : "outline"
                                                enabled: !equalizerModel.profilesBusy
                                                onClicked: root.activateProfile(modelData.publicId)
                                            }
                                            DesktopButton {
                                                objectName: "equalizerProfileSave-" + index
                                                text: "Save"
                                                size: "sm"
                                                variant: "ghost"
                                                enabled: !equalizerModel.profilesBusy
                                                onClicked: root.saveCurrentSettingsToProfile(modelData.publicId)
                                            }
                                            DesktopButton {
                                                objectName: "equalizerProfileEdit-" + index
                                                text: "Edit"
                                                size: "sm"
                                                variant: "ghost"
                                                onClicked: root.beginEditProfile(modelData)
                                            }
                                            DesktopButton {
                                                objectName: "equalizerProfileExport-" + index
                                                text: "Export"
                                                size: "sm"
                                                variant: "ghost"
                                                onClicked: root.openExportDialog(modelData.publicId, "baander")
                                            }
                                            DesktopButton {
                                                objectName: "equalizerProfileDelete-" + index
                                                text: "Delete"
                                                size: "sm"
                                                variant: "ghost"
                                                enabled: modelData.isDefault !== true && !equalizerModel.profilesBusy
                                                onClicked: root.requestDeleteProfile(modelData.publicId)
                                            }
                                        }

                                        Column {
                                            visible: root.editingProfileId === String(modelData.publicId)
                                            width: parent.width
                                            spacing: 6
                                            DesktopTextField {
                                                id: editProfileNameField
                                                objectName: "equalizerEditProfileNameField"
                                                width: parent.width
                                                label: "Profile name"
                                                text: root.editProfileName
                                                maximumLength: 255
                                                errorText: root.editProfileError
                                                onAccepted: root.saveProfileMetadata()
                                            }
                                            Connections {
                                                target: editProfileNameField.input
                                                function onTextChanged() {
                                                    if (root.editProfileName !== editProfileNameField.input.text) root.editProfileName = editProfileNameField.input.text;
                                                }
                                            }
                                            DesktopComboBox {
                                                objectName: "equalizerEditProfileIconBox"
                                                width: 180
                                                options: equalizerModel.profileIcons.map(function(icon) {
                                                    return { label: equalizerModel.profileIconLabels[icon] + " — " + icon, value: icon };
                                                })
                                                value: root.editProfileIcon
                                                onOptionSelected: function(value) { root.editProfileIcon = value }
                                            }
                                            Row {
                                                spacing: 8
                                                DesktopButton {
                                                    objectName: "equalizerSaveProfileMetadataButton"
                                                    text: "Save details"
                                                    size: "sm"
                                                    variant: "primary"
                                                    enabled: !equalizerModel.profilesBusy
                                                    onClicked: root.saveProfileMetadata()
                                                }
                                                DesktopButton {
                                                    text: "Cancel"
                                                    size: "sm"
                                                    variant: "ghost"
                                                    onClicked: root.cancelEditProfile()
                                                }
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                // Output assignments card
                DesktopCard {
                    width: parent.width
                    title: "Audio system & output assignments"

                    Column {
                        width: parent.width
                        spacing: 10

                        DesktopText {
                            objectName: "equalizerOutputsNote"
                            width: parent.width
                            text: "Output assignments are stored on your account for clients that route audio outputs. The Qt music engine's audio output device is configured by the playback client; this screen manages the account assignments only."
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopErrorState {
                            objectName: "equalizerOutputsErrorState"
                            visible: !equalizerModel.outputsLoading && equalizerModel.outputsError.length > 0
                            width: parent.width
                            height: 180
                            title: "Output assignments unavailable"
                            message: equalizerModel.outputsError
                            onRetryRequested: root.loadOutputs()
                        }

                        DesktopCard {
                            objectName: "equalizerOutputsLoadingCard"
                            visible: equalizerModel.outputsLoading
                            width: parent.width
                            padding: 12
                            Row {
                                spacing: 8
                                DesktopSpinner { width: 18; height: 18; anchors.verticalCenter: parent.verticalCenter }
                                DesktopText {
                                    text: "Loading devices and output assignments…"
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }
                            }
                        }

                        Column {
                            visible: !equalizerModel.outputsLoading && equalizerModel.outputsError.length === 0
                            width: parent.width
                            spacing: 8

                            DesktopText {
                                objectName: "equalizerOutputsStatus"
                                visible: equalizerModel.outputsStatus.length > 0
                                width: parent.width
                                text: equalizerModel.outputsStatus
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            DesktopText {
                                objectName: "equalizerOutputError"
                                visible: root.outputError.length > 0
                                width: parent.width
                                text: root.outputError
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.destructive
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            DesktopText {
                                visible: equalizerModel.devices.length === 0
                                width: parent.width
                                text: "No registered devices. Register this client in Devices before assigning outputs."
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            Flow {
                                width: parent.width
                                spacing: 8

                                DesktopComboBox {
                                    objectName: "equalizerOutputDeviceBox"
                                    width: 210
                                    label: "Device"
                                    options: root.outputDeviceOptions()
                                    value: root.outputFormDeviceId
                                    onOptionSelected: function(value) { root.outputFormDeviceId = value }
                                }

                                DesktopTextField {
                                    id: outputKeyField
                                    objectName: "equalizerOutputKeyField"
                                    width: 170
                                    label: "Output key"
                                    placeholderText: "default or output:…"
                                    text: root.outputFormOutputKey
                                    maximumLength: 255
                                    onAccepted: root.assignOutput()
                                }
                                Connections {
                                    target: outputKeyField.input
                                    function onTextChanged() {
                                        if (root.outputFormOutputKey !== outputKeyField.input.text) root.outputFormOutputKey = outputKeyField.input.text;
                                    }
                                }

                                DesktopTextField {
                                    id: outputLabelField
                                    objectName: "equalizerOutputLabelField"
                                    width: 190
                                    label: "Output name"
                                    placeholderText: "Headphones"
                                    text: root.outputFormLabel
                                    maximumLength: 255
                                    onAccepted: root.assignOutput()
                                }
                                Connections {
                                    target: outputLabelField.input
                                    function onTextChanged() {
                                        if (root.outputFormLabel !== outputLabelField.input.text) {
                                            root.outputFormLabel = outputLabelField.input.text;
                                            root.outputError = "";
                                        }
                                    }
                                }

                                DesktopComboBox {
                                    objectName: "equalizerOutputProfileBox"
                                    width: 220
                                    label: "Output profile"
                                    options: root.outputProfileOptions()
                                    value: root.outputFormProfileId
                                    onOptionSelected: function(value) { root.outputFormProfileId = value }
                                }
                            }

                            Row {
                                spacing: 8
                                DesktopButton {
                                    objectName: "equalizerAssignOutputButton"
                                    text: root.outputEditingId.length > 0 ? "Update assignment" : "Assign profile"
                                    size: "sm"
                                    variant: "primary"
                                    enabled: !equalizerModel.outputsBusy
                                    onClicked: root.assignOutput()
                                }
                                DesktopButton {
                                    text: "Clear"
                                    size: "sm"
                                    variant: "ghost"
                                    visible: root.outputEditingId.length > 0
                                    onClicked: root.clearOutputForm()
                                }
                            }

                            DesktopText {
                                objectName: "equalizerAssignmentsEmpty"
                                visible: equalizerModel.outputsLoaded && equalizerModel.assignments.length === 0
                                width: parent.width
                                text: "No output assignments yet. Choose a device, output and profile to save one."
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            Column {
                                id: assignmentListColumn
                                width: parent.width
                                spacing: 6
                                Repeater {
                                    id: assignmentRepeater
                                    objectName: "equalizerAssignmentRepeater"
                                    model: equalizerModel.assignments
                                    delegate: Rectangle {
                                        objectName: "equalizerAssignmentRow-" + index
                                        width: assignmentListColumn.width
                                        height: assignmentDelegateRow.implicitHeight + 14
                                        radius: DesktopTheme.radius.md
                                        color: DesktopTheme.color.background
                                        border.color: DesktopTheme.color.border
                                        border.width: 1

                                        Row {
                                            id: assignmentDelegateRow
                                            x: 10
                                            y: 7
                                            width: parent.width - 20
                                            spacing: 8

                                            Column {
                                                width: Math.max(120, parent.width - 190)
                                                spacing: 2
                                                DesktopText {
                                                    width: parent.width
                                                    text: root.deviceName(modelData.devicePublicId) + " · " + String(modelData.label || "")
                                                        + " · " + root.profileName(modelData.profilePublicId)
                                                    typeRole: DesktopTheme.text.bodySm
                                                    color: DesktopTheme.color.foreground
                                                    elide: Text.ElideRight
                                                }
                                                DesktopText {
                                                    width: parent.width
                                                    text: "Output key: " + String(modelData.outputKey || "")
                                                    typeRole: DesktopTheme.text.caption
                                                    color: DesktopTheme.color.mutedForeground
                                                    elide: Text.ElideMiddle
                                                }
                                            }

                                            DesktopButton {
                                                objectName: "equalizerAssignmentEdit-" + index
                                                text: "Use"
                                                size: "sm"
                                                variant: "ghost"
                                                enabled: !equalizerModel.outputsBusy
                                                onClicked: root.editOutputAssignment(modelData)
                                            }
                                            DesktopButton {
                                                objectName: "equalizerAssignmentDelete-" + index
                                                text: "Remove"
                                                size: "sm"
                                                variant: "ghost"
                                                enabled: !equalizerModel.outputsBusy
                                                onClicked: root.deleteOutputAssignment(modelData.publicId)
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                // Audio system / engine info card
                DesktopCard {
                    width: parent.width
                    title: "Audio system"

                    Column {
                        width: parent.width
                        spacing: 8

                        Flow {
                            width: parent.width
                            spacing: 24

                            Column {
                                width: Math.min(340, parent.width)
                                spacing: 2
                                DesktopText { text: "PLAYBACK ENGINE"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground }
                                DesktopText {
                                    objectName: "equalizerEngineState"
                                    text: "State: " + (root.playback.state.length > 0 ? root.playback.state : "idle")
                                    typeRole: DesktopTheme.text.bodySm
                                }
                                DesktopText {
                                    text: "Output path: " + (root.playback.outputMode.length > 0 ? root.playback.outputMode : "unavailable")
                                    typeRole: DesktopTheme.text.bodySm
                                }
                                DesktopText {
                                    text: "Normalization gain: " + (root.playback.normalizationGainDb >= 0 ? "+" : "")
                                        + Number(root.playback.normalizationGainDb).toFixed(1) + " dB"
                                    typeRole: DesktopTheme.text.bodySm
                                }
                                DesktopText {
                                    text: "Crossfade: " + (root.playback.crossfadeActive ? "active" : "inactive")
                                    typeRole: DesktopTheme.text.bodySm
                                }
                            }

                            Column {
                                width: Math.min(340, parent.width)
                                spacing: 2
                                DesktopText { text: "ENGINE FILTER GRAPH"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground }
                                DesktopText {
                                    objectName: "equalizerFilterGraphText"
                                    width: parent.width
                                    text: root.playback.filterGraph.length > 0 ? root.playback.filterGraph : "No active audio filters (bit-perfect path when supported)"
                                    typeRole: DesktopTheme.text.caption
                                    mono: true
                                    color: DesktopTheme.color.mutedForeground
                                    wrapMode: Text.WrapAnywhere
                                    elide: Text.ElideNone
                                }
                            }

                            Column {
                                width: Math.min(300, parent.width)
                                spacing: 2
                                DesktopText { text: "ENGINE LIMITATIONS"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground }
                                DesktopText {
                                    objectName: "equalizerEngineUnavailable"
                                    width: parent.width
                                    text: "Live FFT, level meters and stereo phase are not exposed by the Qt music engine; the processing chain stages are."
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }
                                DesktopText {
                                    visible: root.playback.unavailableSettings && root.playback.unavailableSettings.length > 0
                                    width: parent.width
                                    text: "Reported unavailable: " + root.playback.unavailableSettings.join(", ")
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.warning
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }
                            }
                        }

                        Row {
                            width: parent.width
                            spacing: 10
                            DesktopText {
                                text: "Volume"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                                anchors.verticalCenter: parent.verticalCenter
                            }
                            DesktopSlider {
                                objectName: "equalizerVolumeSlider"
                                width: Math.max(120, parent.width - 190)
                                from: 0
                                to: 1
                                stepSize: 0.01
                                value: root.playback.volume
                                onMoved: function(value) { root.playback.setVolume(value) }
                            }
                            DesktopText {
                                width: 64
                                text: Math.round(root.playback.volume * 100) + "%"
                                typeRole: DesktopTheme.text.bodySm
                                mono: true
                                horizontalAlignment: Text.AlignRight
                                anchors.verticalCenter: parent.verticalCenter
                            }
                        }
                    }
                }

                Item { width: 1; height: 16 }
            }
        }
    }

    // ---- Dialogs ----

    DesktopDialog {
        id: deleteProfileDialog
        objectName: "equalizerDeleteProfileDialog"
        title: "Delete EQ profile"
        message: "Delete this profile from your account? This cannot be undone."
        confirmText: "Delete"
        cancelText: "Cancel"
        danger: true
        onAccepted: {
            root.deleteViaDialog = true;
            root.deleteProfileDialogOpen = false;
            root.deleteProfile(root.pendingDeleteProfileId);
            root.deleteViaDialog = false;
        }
        onRejected: root.cancelDeleteProfile()
    }

    DesktopDialog {
        id: importDialog
        objectName: "equalizerImportDialog"
        title: "Import EQ profile"
        message: "Paste a Bånder profile JSON document or an Equalizer APO correction."
        confirmText: "Import"
        cancelText: "Cancel"
        onAccepted: {
            root.importViaDialog = true;
            root.importDialogOpen = false;
            root.importProfile();
            root.importViaDialog = false;
        }
        onRejected: root.closeImportDialog()
        contentComponent: Component {
            Column {
                width: parent ? parent.width : 400
                spacing: 8

                DesktopTextField {
                    id: importNameField
                    objectName: "equalizerImportNameField"
                    width: parent.width
                    label: "Profile name for APO text"
                    placeholderText: "Imported profile"
                    text: root.importProfileName
                    maximumLength: 255
                }
                Connections {
                    target: importNameField.input
                    function onTextChanged() {
                        if (root.importProfileName !== importNameField.input.text) root.importProfileName = importNameField.input.text;
                    }
                }

                DesktopTextArea {
                    id: importTextArea
                    objectName: "equalizerImportTextArea"
                    width: parent.width
                    height: 150
                    label: "Profile file contents"
                    text: root.importProfileText
                    wrapMode: TextEdit.Wrap
                }
                Connections {
                    target: importTextArea.area
                    function onTextChanged() {
                        if (root.importProfileText !== importTextArea.area.text) root.importProfileText = importTextArea.area.text;
                    }
                }

                DesktopText {
                    objectName: "equalizerImportError"
                    visible: root.importProfileError.length > 0
                    width: parent.width
                    text: root.importProfileError
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }
        }
    }

    DesktopDialog {
        id: exportDialog
        objectName: "equalizerExportDialog"
        title: "Export EQ profile"
        message: "Copy the exported profile text to a file for backup or sharing."
        confirmText: "Close"
        showCancel: false
        onAccepted: root.closeExportDialog()
        onRejected: root.closeExportDialog()
        contentComponent: Component {
            Column {
                width: parent ? parent.width : 400
                spacing: 8

                Row {
                    spacing: 8
                    DesktopButton {
                        objectName: "equalizerExportBaanderButton"
                        text: "Bånder JSON"
                        size: "sm"
                        variant: root.exportFormat === "baander" ? "secondary" : "ghost"
                        onClicked: root.setExportFormat("baander")
                    }
                    DesktopButton {
                        objectName: "equalizerExportApoButton"
                        text: "Correction text"
                        size: "sm"
                        variant: root.exportFormat === "apo" ? "secondary" : "ghost"
                        onClicked: root.setExportFormat("apo")
                    }
                }

                DesktopTextArea {
                    id: exportTextArea
                    objectName: "equalizerExportTextArea"
                    width: parent.width
                    height: 180
                    readOnly: true
                    label: root.exportFormat === "apo" ? "Equalizer APO correction" : "Bånder profile JSON"
                    text: root.exportText
                    wrapMode: TextEdit.NoWrap
                }

                Row {
                    spacing: 8
                    DesktopButton {
                        objectName: "equalizerCopyExportButton"
                        text: "Copy"
                        size: "sm"
                        variant: "outline"
                        enabled: root.exportText.length > 0
                        onClicked: root.copyExportText()
                    }
                    DesktopText {
                        text: root.exportStatus
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        anchors.verticalCenter: parent.verticalCenter
                    }
                }

                DesktopText {
                    objectName: "equalizerExportError"
                    visible: root.exportError.length > 0
                    width: parent.width
                    text: root.exportError
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }
        }
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: 8
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        radius: DesktopTheme.radius.md
        visible: root.activeFocus
        z: 1000
    }
}
