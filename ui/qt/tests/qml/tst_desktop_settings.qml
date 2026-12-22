import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Screens

TestCase {
    id: testCase
    name: "DesktopSettings"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: fakeApiComponent
        QtObject {
            id: api
            property var calls: []
            property var routes: ({})
            property int nextId: 1
            function record(method, path, body, query) {
                const entry = {
                    method: method,
                    path: path,
                    body: body ? JSON.parse(JSON.stringify(body)) : null,
                    query: query ? JSON.parse(JSON.stringify(query)) : null
                }
                const list = api.calls.slice()
                list.push(entry)
                api.calls = list
            }
            function dispatch(method, path, body, query, callback) {
                api.record(method, path, body, query)
                const handler = api.routes[method + " " + path]
                let response
                if (typeof handler === "function") response = handler(body || {}, query || {})
                else if (handler !== undefined) response = handler
                else response = { ok: false, status: 404, data: null, error: "Unexpected request " + method + " " + path, errorCode: "not_found", errorReason: "", retryAfterSeconds: 0, networkError: 0 }
                response = JSON.parse(JSON.stringify(response))
                const id = api.nextId++
                if (callback && typeof callback === "function") callback(response)
                api.responseReady(id, response)
                return id
            }
            function get(path, callback) { return api.dispatch("GET", path, {}, {}, callback) }
            function getWithQuery(path, query, callback) { return api.dispatch("GET", path, {}, query || {}, callback) }
            function post(path, body, callback) { return api.dispatch("POST", path, body || {}, {}, callback) }
            function postWithQuery(path, body, query, callback) { return api.dispatch("POST", path, body || {}, query || {}, callback) }
            function put(path, body, callback) { return api.dispatch("PUT", path, body || {}, {}, callback) }
            function putWithQuery(path, body, query, callback) { return api.dispatch("PUT", path, body || {}, query || {}, callback) }
            function patch(path, body, callback) { return api.dispatch("PATCH", path, body || {}, {}, callback) }
            function patchWithQuery(path, body, query, callback) { return api.dispatch("PATCH", path, body || {}, query || {}, callback) }
            function remove(path, body, callback) { return api.dispatch("DELETE", path, body || {}, {}, callback) }
            function del(path, body, callback) { return api.dispatch("DELETE", path, body || {}, {}, callback) }
            function request(method, path, body, query, callback) { return api.dispatch(String(method).toUpperCase(), path, body || {}, query || {}, callback) }
            signal responseReady(int id, var response)
        }
    }

    Component {
        id: fakeAuthComponent
        QtObject {
            id: auth
            property bool authenticated: true
            property string publicId: "member-1"
            property string name: "Member"
            property string email: "member@baander.app"
            property var roles: ["ROLE_USER"]
            property bool guest: false
            property bool hasPassword: true
            property string emailVerifiedAt: "2026-10-01T09:00:00+00:00"
            property string pendingEmail: ""
            property bool totpEnabled: false
            property string guestExpiresAt: ""
            property bool isAdmin: false
            property bool isSuperAdmin: false
            property int refreshProfileCalls: 0
            property int logoutCalls: 0
            signal profileChanged()
            signal emailChangedChanged()
            function refreshProfile() { refreshProfileCalls += 1; profileChanged() }
            function logout() { logoutCalls += 1 }
        }
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property QtObject musicEngine: QtObject {
                property int refreshPreferencesCalls: 0
                function refreshPreferences() { refreshPreferencesCalls += 1 }
            }
        }
    }

    Component {
        id: fakeRouterComponent
        QtObject {
            property string path: "/settings"
            property string route: "/settings"
            property string query: ""
            property string mediaMode: "music"
            property int navigateCalls: 0
            function navigate(target) { navigateCalls += 1; path = target; route = target }
            function replace(target) { path = target; route = target }
        }
    }

    Component {
        id: pageComponent
        SettingsPage { anchors.fill: parent }
    }

    function ok(data, status) {
        return { ok: true, status: status || 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: 0 }
    }

    function fail(status, error) {
        return { ok: false, status: status, data: null, error: error, errorCode: "error", errorReason: "", retryAfterSeconds: 0, networkError: 0 }
    }

    function setting(key, value, choice, resetValue, definition) {
        return {
            key: key,
            choice: choice === undefined ? null : choice,
            value: value,
            resetValue: resetValue === undefined ? value : resetValue,
            source: choice === null || choice === undefined ? "default" : "user",
            editable: true,
            definition: definition || {
                key: key,
                label: key,
                description: "Preference " + key,
                options: []
            }
        }
    }

    function baseRoutes(overrides) {
        const routes = {
            "GET /api/user/settings": ok({ data: [
                setting("video.auto_skip_intro", false, null, false),
                setting("video.autoplay_next_episode", true, null, true),
                setting("video.subtitle_language", "source", null, "source"),
                setting("video.subtitle_forced_only", false, null, false),
                setting("party.count_in_history", true, null, true),
                setting("language", "en", null, "en", {
                    key: "language", label: "Language",
                    description: "The language of the emails and messages Baander sends you.",
                    options: [
                        { value: "en", label: "English" },
                        { value: "th", label: "ไทย" }
                    ]
                })
            ] }),
            "GET /api/user/theme-mood/": ok({ mood: "dark" }),
            "GET /api/user/accent-color/": ok({ data: { color: "violet" } }),
            "GET /api/user/audio-preferences/": ok({ data: { payload: { normalizationEnabled: true, targetLufs: -16 }, version: 2 } }),
            "GET /api/user/player-preferences/": ok({ data: { payload: { volume: 0.8 }, version: 1 } }),
            "GET /api/devices": ok({ data: [] }),
            "GET /api/user/signed-in-devices": ok({ data: [] }),
            "GET /api/oauth/clients/": ok({ data: [] }),
            "GET /api/user/sidebar-config/music": fail(404, "Not found"),
            "PUT /api/user/theme-mood/": ok({ mood: "dark" }),
            "PUT /api/user/accent-color/": ok({ data: { color: "violet" } })
        }
        for (const key in (overrides || {})) routes[key] = overrides[key]
        return routes
    }

    function createPage(routes, authChanges) {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem)
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem)
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem)
        api.routes = routes || baseRoutes()
        if (authChanges) {
            for (const key in authChanges) auth[key] = authChanges[key]
        }
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, {
            api: api, auth: auth, controller: controller, router: router
        })
        wait(0)
        return { page: page, api: api, auth: auth, controller: controller, router: router }
    }

    function callsFor(api, method, path) {
        const result = []
        for (let i = 0; i < api.calls.length; ++i) {
            const call = api.calls[i]
            if (call.method === method && call.path === path) result.push(call)
        }
        return result
    }

    function cleanup() {
        DesktopTheme.applyTheme("dark", "violet")
    }

    Component {
        id: localSettingsComponent
        QtObject {
            property bool hardwareDecoding: true
            property bool writable: true
            function setHardwareDecoding(enabled) {
                if (!writable) return false
                hardwareDecoding = enabled
                return true
            }
        }
    }

    function test_desktop_app_group_switches_hardware_decoding() {
        const f = createPage()
        const local = createTemporaryObject(localSettingsComponent, testCase.Window.window.contentItem)
        f.page.localSettings = local
        wait(0)
        const toggle = findChild(f.page, "settingsHardwareDecoding")
        verify(toggle !== null && toggle.visible)
        compare(toggle.checked, true)
        toggle.toggle()
        compare(local.hardwareDecoding, false)
        compare(toggle.checked, false)

        local.writable = false
        toggle.toggle()
        compare(local.hardwareDecoding, false)
        compare(toggle.checked, false)
        const error = findChild(f.page, "settingsHardwareDecodingError")
        verify(error.visible)
        compare(error.text, "Unable to save the hardware decoding setting. Try again.")

        local.writable = true
        toggle.toggle()
        compare(toggle.checked, true)
        verify(!error.visible)
    }

    function test_page_loads_sections_with_web_defaults_and_server_preferences() {
        const f = createPage(baseRoutes({
            "GET /api/user/theme-mood/": ok({ mood: "warm" }),
            "GET /api/user/accent-color/": ok({ data: { color: "blue" } })
        }), { isAdmin: true })
        const page = f.page
        verify(page !== null)
        compare(page.routeName, "settings")
        compare(page.isAdmin, true)
        compare(f.api.calls.filter(c => c.method === "GET" && c.path === "/api/user/settings").length, 1)
        compare(f.api.calls.filter(c => c.method === "GET" && c.path === "/api/user/theme-mood/").length, 1)
        compare(f.api.calls.filter(c => c.method === "GET" && c.path === "/api/user/accent-color/").length, 1)
        compare(f.api.calls.filter(c => c.method === "GET" && c.path === "/api/user/audio-preferences/").length, 1)
        compare(f.api.calls.filter(c => c.method === "GET" && c.path === "/api/user/player-preferences/").length, 1)

        // Server theme applied to the real DesktopTheme palette.
        compare(DesktopTheme.mood, "warm")
        compare(DesktopTheme.accentName, "blue")
        compare(String(DesktopTheme.color.background).toLowerCase(), DesktopTheme.palettes.warm.blue.background)

        compare(page.autoSkipToggle.checked, false)
        compare(page.autoplayToggle.checked, true)
        compare(page.partyHistoryToggle.checked, true)
        compare(page.forcedSubtitlesToggle.checked, false)
        compare(page.subtitleDefaults.mode, "source")

        compare(page.audioSection.normalizationEnabled, true)
        compare(page.audioSection.targetLufs, -16)
        compare(page.audioSection.loudnessCombo.value, "-16")
        compare(page.audioSection.normalizationSwitch.checked, true)

        compare(page.appearanceSection.selectedMood, "warm")
        compare(page.appearanceSection.selectedAccent, "blue")
        compare(page.accountSection.emailValue.text, "member@baander.app")
        compare(page.accountSection.languageCombo.value, "__server_default__")
        compare(page.accountSection.languageCombo.optionCount, 3)
        verify(page.securitySection.passkeyNoteLabel.text.indexOf("Passkeys are unavailable") >= 0)
        verify(page.securitySection.totpNoteLabel.text.indexOf("TOTP") >= 0)
        compare(page.aboutSection.versionLabel.text, "v0.1.0")
        compare(page.aboutSection.adminButton.visible, true)
        verify(page.aboutSection.tmdbAttributionLabel.text.indexOf("TMDB") >= 0)
        verify(page.aboutSection.tvdbAttributionLabel.text.indexOf("TheTVDB.com") >= 0)
    }

    function test_keyed_toggle_save_reset_and_failure() {
        let current = setting("video.auto_skip_intro", false, null, false)
        const routes = baseRoutes({
            "GET /api/user/settings": function() { return ok({ data: [
                current,
                setting("video.autoplay_next_episode", true, null, true),
                setting("video.subtitle_language", "source", null, "source"),
                setting("video.subtitle_forced_only", false, null, false),
                setting("party.count_in_history", true, null, true)
            ] }) },
            "PUT /api/user/settings/video.auto_skip_intro": function(body) {
                current = setting("video.auto_skip_intro", body.value, body.value, false)
                return ok({ data: current })
            },
            "DELETE /api/user/settings/video.auto_skip_intro": function() {
                current = setting("video.auto_skip_intro", false, null, false)
                return ok({ data: current })
            }
        })
        const f = createPage(routes)
        const toggle = f.page.autoSkipToggle
        compare(toggle.checked, false)
        toggle.switchItem.toggle()
        wait(0)
        compare(toggle.checked, true)
        compare(callsFor(f.api, "PUT", "/api/user/settings/video.auto_skip_intro").length, 1)
        compare(callsFor(f.api, "PUT", "/api/user/settings/video.auto_skip_intro")[0].body.value, true)
        verify(toggle.resetButton.visible)
        toggle.resetButton.activate()
        wait(0)
        compare(callsFor(f.api, "DELETE", "/api/user/settings/video.auto_skip_intro").length, 1)
        compare(toggle.checked, false)
        compare(toggle.hasChoice, false)

        // Failed write reverts the visible switch and shows the inline error.
        const failingRoutes = baseRoutes({
            "PUT /api/user/settings/video.auto_skip_intro": fail(422, "Rejected value")
        })
        const g = createPage(failingRoutes)
        g.page.autoSkipToggle.switchItem.toggle()
        wait(0)
        compare(g.page.autoSkipToggle.checked, false)
        verify(g.page.autoSkipToggle.errorLabel.visible)
        verify(g.page.autoSkipToggle.errorLabel.text.length > 0)
    }

    function test_subtitle_defaults_save_language_and_reset() {
        let language = setting("video.subtitle_language", "source", null, "source")
        const routes = baseRoutes({
            "GET /api/user/settings": function() { return ok({ data: [
                setting("video.auto_skip_intro", false, null, false),
                setting("video.autoplay_next_episode", true, null, true),
                language,
                setting("video.subtitle_forced_only", false, null, false),
                setting("party.count_in_history", true, null, true)
            ] }) },
            "PUT /api/user/settings/video.subtitle_language": function(body) {
                language = setting("video.subtitle_language", body.value, body.value, "source")
                return ok({ data: language })
            },
            "DELETE /api/user/settings/video.subtitle_language": function() {
                language = setting("video.subtitle_language", "source", null, "source")
                return ok({ data: language })
            }
        })
        const f = createPage(routes)
        const subtitles = f.page.subtitleDefaults
        compare(subtitles.mode, "source")
        subtitles.selectMode("language")
        wait(0)
        compare(subtitles.mode, "language")
        compare(subtitles.languageField.visible, true)
        subtitles.languageField.text = "eng-GB"
        subtitles.saveLanguage()
        wait(0)
        compare(callsFor(f.api, "PUT", "/api/user/settings/video.subtitle_language").length, 1)
        compare(callsFor(f.api, "PUT", "/api/user/settings/video.subtitle_language")[0].body.value, "eng-GB")
        compare(subtitles.mode, "language")
        compare(subtitles.languageField.text, "eng-GB")
        verify(subtitles.resetButton.visible)
        subtitles.resetButton.activate()
        wait(0)
        compare(callsFor(f.api, "DELETE", "/api/user/settings/video.subtitle_language").length, 1)
        compare(subtitles.mode, "source")

        // Forced-only is its own boolean setting.
        f.page.forcedSubtitlesToggle.switchItem.toggle()
        wait(0)
        compare(callsFor(f.api, "PUT", "/api/user/settings/video.subtitle_forced_only").length, 1)
        compare(callsFor(f.api, "PUT", "/api/user/settings/video.subtitle_forced_only")[0].body.value, true)
    }

    function test_audio_preferences_save_refreshes_music_engine_and_opens_equalizer() {
        let version = 2
        const routes = baseRoutes({
            "PUT /api/user/audio-preferences/": function(body) {
                version += 1
                return ok({ data: { payload: body.payload, version: version } })
            }
        })
        const f = createPage(routes)
        const audio = f.page.audioSection
        compare(audio.normalizationEnabled, true)
        compare(audio.targetLufs, -16)

        // Pick custom and save a custom LUFS target while normalization is on.
        audio.loudnessCombo.selectIndex(4)
        wait(0)
        compare(audio.customMode, true)
        compare(audio.customField.visible, true)
        audio.customField.text = "-20.5"
        audio.saveCustomButton.activate()
        wait(0)
        const putsCustom = callsFor(f.api, "PUT", "/api/user/audio-preferences/")
        compare(putsCustom.length, 1)
        compare(putsCustom[0].body.version, 2)
        compare(putsCustom[0].body.payload.targetLufs, -20.5)
        compare(audio.targetLufs, -20.5)
        compare(f.controller.musicEngine.refreshPreferencesCalls, 1)

        audio.normalizationSwitch.toggle()
        wait(0)
        const puts = callsFor(f.api, "PUT", "/api/user/audio-preferences/")
        compare(puts.length, 2)
        compare(puts[1].body.version, 3)
        compare(puts[1].body.payload.normalizationEnabled, false)
        compare(puts[1].body.payload.targetLufs, -20.5)
        compare(puts[1].body.payload.bands.length, 10)
        compare(puts[1].body.payload.chainOrder.length, 6)
        compare(puts[1].body.payload.schemaVersion, 1)
        compare(audio.normalizationEnabled, false)
        compare(f.controller.musicEngine.refreshPreferencesCalls, 2)

        audio.equalizerButton.activate()
        wait(0)
        compare(f.router.path, "/equalizer")
    }

    function test_appearance_applies_mood_and_accent_palettes_at_runtime() {
        const routes = baseRoutes()
        const f = createPage(routes)
        const appearance = f.page.appearanceSection
        compare(DesktopTheme.mood, "dark")
        compare(DesktopTheme.accentName, "violet")

        appearance.selectMood("warm")
        wait(0)
        const moodCalls = callsFor(f.api, "PUT", "/api/user/theme-mood/")
        compare(moodCalls.length, 1)
        compare(moodCalls[0].body.mood, "warm")
        compare(DesktopTheme.mood, "warm")
        compare(String(DesktopTheme.color.background).toLowerCase(), DesktopTheme.palettes.warm.violet.background)

        appearance.selectAccent("blue")
        wait(0)
        const accentCalls = callsFor(f.api, "PUT", "/api/user/accent-color/")
        compare(accentCalls.length, 1)
        compare(accentCalls[0].body.color, "blue")
        compare(DesktopTheme.accentName, "blue")
        compare(String(DesktopTheme.color.primary).toLowerCase(), DesktopTheme.palettes.warm.blue.primary)
        compare(String(DesktopTheme.focus.ringColor).toLowerCase(), DesktopTheme.palettes.warm.blue.ring)
        compare(appearance.selectedMood, "warm")
        compare(appearance.selectedAccent, "blue")
        compare(appearance.moodRepeater.count, 4)
        compare(appearance.accentRepeater.count, 8)
    }

    function test_account_profile_email_password_language_and_logout() {
        const f = createPage(baseRoutes({
            "PUT /api/auth/me": ok({ data: { publicId: "member-1", name: "New Name", email: "member@baander.app" } }),
            "PUT /api/auth/me/email": ok({ data: { message: "Check the new address for a link to confirm the change." } }, 202),
            "PUT /api/auth/me/password": ok({ data: { message: "Password changed." } }),
            "PUT /api/user/settings/language": function(body) { return ok({ data: setting("language", body.value, body.value, "en", {
                key: "language", label: "Language", description: "The language of the emails and messages Baander sends you.",
                options: [{ value: "en", label: "English" }, { value: "th", label: "ไทย" }]
            }) }) },
            "DELETE /api/user/settings/language": ok({ data: setting("language", "en", null, "en", {
                key: "language", label: "Language", description: "The language of the emails and messages Baander sends you.",
                options: [{ value: "en", label: "English" }, { value: "th", label: "ไทย" }]
            }) }),
            "POST /api/auth/me/email/verification": ok({ data: { message: "Verification email sent." } })
        }), { totpEnabled: true })

        const account = f.page.accountSection
        compare(account.emailValue.text, "member@baander.app")

        account.profileNameField.text = "New Name"
        account.saveNameButton.activate()
        wait(0)
        compare(callsFor(f.api, "PUT", "/api/auth/me").length, 1)
        compare(callsFor(f.api, "PUT", "/api/auth/me")[0].body.name, "New Name")
        compare(f.auth.refreshProfileCalls, 1)
        verify(account.noticeLabel.text.indexOf("Profile updated") >= 0)

        // Email change with password + TOTP step-up.
        account.changeEmailButton.activate()
        wait(0)
        verify(account.emailDialog.visible)
        compare(account.emailDialog.totpField.visible, true)
        account.emailDialog.emailField.text = "new@baander.app"
        account.emailDialog.passwordField.text = "current-password"
        account.emailDialog.totpField.text = "123456"
        account.emailDialog.confirmButton.activate()
        wait(0)
        const emailCalls = callsFor(f.api, "PUT", "/api/auth/me/email")
        compare(emailCalls.length, 1)
        compare(emailCalls[0].body.email, "new@baander.app")
        compare(emailCalls[0].body.currentPassword, "current-password")
        compare(emailCalls[0].body.totpCode, "123456")
        verify(!account.emailDialog.visible)
        compare(f.auth.refreshProfileCalls, 2)

        // Password change: confirmation mismatch blocks the request.
        account.changePasswordButton.activate()
        wait(0)
        verify(account.passwordDialog.visible)
        account.passwordDialog.newPasswordField.text = "new-password"
        account.passwordDialog.confirmPasswordField.text = "different-password"
        account.passwordDialog.currentPasswordField.text = "current-password"
        account.passwordDialog.totpField.text = "654321"
        account.passwordDialog.confirmButton.activate()
        wait(0)
        compare(callsFor(f.api, "PUT", "/api/auth/me/password").length, 0)
        verify(account.passwordDialog.errorLabel.text.length > 0)
        verify(account.passwordDialog.visible)

        account.passwordDialog.confirmPasswordField.text = "new-password"
        account.passwordDialog.confirmButton.activate()
        wait(0)
        const passwordCalls = callsFor(f.api, "PUT", "/api/auth/me/password")
        compare(passwordCalls.length, 1)
        compare(passwordCalls[0].body.newPassword, "new-password")
        compare(passwordCalls[0].body.currentPassword, "current-password")
        compare(passwordCalls[0].body.totpCode, "654321")
        verify(!account.passwordDialog.visible)
        compare(f.auth.refreshProfileCalls, 3)

        // Language saves an explicit choice and resets to server default.
        account.languageCombo.selectIndex(1)
        wait(0)
        const langPuts = callsFor(f.api, "PUT", "/api/user/settings/language")
        compare(langPuts.length, 1)
        compare(langPuts[0].body.value, "en")
        account.languageCombo.selectIndex(0)
        wait(0)
        compare(callsFor(f.api, "DELETE", "/api/user/settings/language").length, 1)
        compare(account.languageCombo.value, "__server_default__")

        account.logoutButton.activate()
        wait(0)
        compare(f.auth.logoutCalls, 1)
    }

    function test_account_verification_resend_and_passkey_limitations() {
        const f = createPage(baseRoutes({
            "POST /api/auth/me/email/verification": ok({ data: { message: "Verification email sent." } })
        }), { hasPassword: false, emailVerifiedAt: "", pendingEmail: "pending@baander.app", totpEnabled: false })
        const page = f.page
        const account = page.accountSection
        compare(account.pendingEmailLabel.visible, true)
        verify(account.pendingEmailLabel.text.indexOf("pending@baander.app") >= 0)
        compare(page.securitySection.passwordStatusLabel.text, "Password is not set")
        compare(page.securitySection.totpStatusLabel.text, "Authenticator app (TOTP) is not enabled")
        verify(page.securitySection.emailStatusLabel.text.indexOf("pending@baander.app") >= 0)
        verify(page.securitySection.passkeyNoteLabel.text.indexOf("Passkeys are unavailable") >= 0)
        verify(account.passwordDialog.passwordlessNote.text.indexOf("Passkey") >= 0)

        account.resendButton.activate()
        wait(0)
        compare(callsFor(f.api, "POST", "/api/auth/me/email/verification").length, 1)

        account.changeEmailButton.activate()
        wait(0)
        verify(account.emailDialog.passwordlessNote.visible)
        account.emailDialog.emailField.text = "new@baander.app"
        account.emailDialog.submit()
        wait(0)
        compare(callsFor(f.api, "PUT", "/api/auth/me/email").length, 0)
        verify(account.emailDialog.errorLabel.text.indexOf("Passkey") >= 0)
        account.emailDialog.cancelButton.activate()

        account.changePasswordButton.activate()
        wait(0)
        verify(account.passwordDialog.passwordlessNote.visible)
        account.passwordDialog.newPasswordField.text = "new-password"
        account.passwordDialog.confirmPasswordField.text = "new-password"
        account.passwordDialog.submit()
        wait(0)
        compare(callsFor(f.api, "PUT", "/api/auth/me/password").length, 0)
        verify(account.passwordDialog.errorLabel.text.indexOf("Passkey") >= 0)
    }
}
