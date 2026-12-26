import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Screens
import Baander.Test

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
            /** What the next silent read finds, or null for a read that fails. */
            property var serverProfile: ({})
            property int silentReads: 0
            function refreshProfileSilently(done) {
                silentReads += 1
                for (const key in (serverProfile || {})) auth[key] = serverProfile[key]
                if (serverProfile !== null) profileChanged()
                if (done) done(serverProfile !== null)
            }
            property int resendCalls: 0
            signal operationFinished(string operation, bool ok, string message)
            function resendVerificationEmail() {
                resendCalls += 1
                operationFinished("resendVerificationEmail", true, "Verification email sent.")
            }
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

    Component { id: clientComponent; ScriptedClient {} }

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
            "GET /api/user/app-keys": ok({ data: [] }),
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
        const client = createTemporaryObject(clientComponent, testCase, { server: api, account: authChanges || ({}) })
        tryCompare(client, "current", true)
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, {
            client: client, auth: auth, controller: controller, router: router
        })
        const fixture = { page: page, api: api, client: client, auth: auth, controller: controller, router: router }
        settle(fixture)
        return fixture
    }

    /** Waits until the page asks its server nothing more. */
    function settle(f) {
        let asked = -1
        let since = 0
        tryVerify(() => {
            if (asked !== f.api.calls.length) since = Date.now()
            asked = f.api.calls.length
            return Date.now() - since >= 50
        })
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
            property bool refreshRateMatching: true
            property bool keepPlayingWhenClosed: true
            property bool desktopNotifications: true
            property bool writable: true
            function setHardwareDecoding(enabled) {
                if (!writable) return false
                hardwareDecoding = enabled
                return true
            }
            function setRefreshRateMatching(enabled) {
                if (!writable) return false
                refreshRateMatching = enabled
                return true
            }
            function setKeepPlayingWhenClosed(enabled) {
                if (!writable) return false
                keepPlayingWhenClosed = enabled
                return true
            }
            function setDesktopNotifications(enabled) {
                if (!writable) return false
                desktopNotifications = enabled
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

    function test_desktop_app_group_switches_the_window_and_the_screen_data() {
        return [
            { tag: "screen", name: "settingsRefreshRateMatching", property: "refreshRateMatching", label: "Match the screen to the film" },
            { tag: "closing", name: "settingsKeepPlaying", property: "keepPlayingWhenClosed", label: "Keep playing when the window is closed" },
            { tag: "notifications", name: "settingsDesktopNotifications", property: "desktopNotifications", label: "Show notifications on the desktop" }
        ]
    }

    function test_desktop_app_group_switches_the_window_and_the_screen(row) {
        const f = createPage()
        const local = createTemporaryObject(localSettingsComponent, testCase.Window.window.contentItem)
        f.page.localSettings = local
        wait(0)
        const toggle = findChild(f.page, row.name)
        verify(toggle.visible)
        compare(toggle.accessibleName, row.label)
        compare(toggle.checked, true)
        toggle.toggle()
        compare(local[row.property], false)
        compare(local.hardwareDecoding, true)

        local.writable = false
        toggle.toggle()
        compare(toggle.checked, false)
        const error = findChild(f.page, row.name + "Error")
        verify(error.visible)
        compare(error.text, "Unable to save this setting. Try again.")
        local.writable = true
        toggle.toggle()
        compare(local[row.property], true)
        verify(!error.visible)
    }

    function test_the_text_size_is_a_setting_of_this_computer() {
        const f = createPage()
        const sizes = () => findChild(f.page, "settingsTextSize")
        const local = createTemporaryObject(textSettingsComponent, testCase.Window.window.contentItem)
        f.page.localSettings = local
        wait(0)
        verify(sizes().visible)
        compare(sizes().currentLabel, "Default")
        sizes().selectIndex(2)
        compare(local.textSize, 130)
        compare(sizes().currentLabel, "Larger")

        const note = findChild(f.page, "settingsTextSizeNote")
        compare(note.text, "Choose how large text is on this computer")
        local.writable = false
        sizes().selectIndex(0)
        compare(local.textSize, 130)
        compare(sizes().currentLabel, "Larger")
        compare(note.text, "Unable to save the text size. Try again.")
    }

    Component {
        id: textSettingsComponent
        QtObject {
            property bool hardwareDecoding: true
            property int textSize: 100
            property bool writable: true
            function setTextSize(percent) {
                if (!writable) return false
                textSize = Number(percent)
                return true
            }
        }
    }

    ScreenReader { id: reader }

    function test_a_theme_and_an_accent_are_chosen_from_the_keyboard() {
        const f = createPage(baseRoutes({
            "PUT /api/user/theme-mood/": ok({ mood: "warm" }),
            "PUT /api/user/accent-color/": ok({ data: { color: "blue" } })
        }))
        for (const [name, chosen] of [["settingsMood-warm", () => DesktopTheme.mood], ["settingsAccent-blue", () => DesktopTheme.accentName]]) {
            const swatch = findChild(f.page, name)
            verify(swatch.activeFocusOnTab)
            const before = reader.read(swatch)
            compare(before.role, "RadioButton")
            compare(before.name, name === "settingsMood-warm" ? "Warm" : "Blue")
            verify(before.states.indexOf("checkable") >= 0 && before.states.indexOf("checked") < 0)
            swatch.forceActiveFocus()
            verify(findChild(swatch, "focusRing").visible)
            keyClick(Qt.Key_Space)
            compare(chosen(), name.split("-")[1])
            verify(reader.read(swatch).states.indexOf("checked") >= 0)
        }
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
        verify(page.securitySection.passkeyNoteLabel.text.indexOf("web app") >= 0)
        compare(page.securitySection.twoFactor.changeButton.text, "Set up")
        compare(page.aboutSection.versionLabel.text, "v0.1.0")
        compare(page.aboutSection.adminButton.visible, true)
        compare(page.aboutSection.tmdbAttribution.link.url, "https://www.themoviedb.org")
        verify(page.aboutSection.tmdbAttribution.noticeText.text.indexOf("not endorsed or certified by TMDB") >= 0)
        compare(page.aboutSection.tvdbAttribution.link.url, "https://thetvdb.com")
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
        settle(f)
        compare(toggle.checked, true)
        compare(callsFor(f.api, "PUT", "/api/user/settings/video.auto_skip_intro").length, 1)
        compare(callsFor(f.api, "PUT", "/api/user/settings/video.auto_skip_intro")[0].body.value, true)
        verify(toggle.resetButton.visible)
        toggle.resetButton.activate()
        settle(f)
        compare(callsFor(f.api, "DELETE", "/api/user/settings/video.auto_skip_intro").length, 1)
        compare(toggle.checked, false)
        compare(toggle.hasChoice, false)

        // Failed write reverts the visible switch and shows the inline error.
        const failingRoutes = baseRoutes({
            "PUT /api/user/settings/video.auto_skip_intro": fail(422, "Rejected value")
        })
        const g = createPage(failingRoutes)
        g.page.autoSkipToggle.switchItem.toggle()
        settle(g)
        compare(g.page.autoSkipToggle.checked, false)
        verify(g.page.autoSkipToggle.errorLabel.visible)
        verify(g.page.autoSkipToggle.errorLabel.text.length > 0)
    }

    function test_a_setting_the_server_does_not_list_offers_a_retry() {
        let listed = [setting("video.autoplay_next_episode", true, null, true)]
        const f = createPage(baseRoutes({ "GET /api/user/settings": function() { return ok({ data: listed }) } }))
        const toggle = f.page.autoSkipToggle
        verify(toggle.unavailable)
        verify(toggle.retryButton.visible)
        verify(!f.page.autoplayToggle.unavailable)
        verify(f.page.subtitleDefaults.showLoadError)

        listed = listed.concat(setting("video.auto_skip_intro", true, true, false))
        toggle.retryButton.activate()
        settle(f)
        verify(!toggle.unavailable)
        verify(!toggle.retryButton.visible)
        compare(toggle.checked, true)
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
        settle(f)
        compare(subtitles.mode, "language")
        compare(subtitles.languageField.visible, true)
        subtitles.languageField.text = "eng-GB"
        subtitles.saveLanguage()
        settle(f)
        compare(callsFor(f.api, "PUT", "/api/user/settings/video.subtitle_language").length, 1)
        compare(callsFor(f.api, "PUT", "/api/user/settings/video.subtitle_language")[0].body.value, "eng-GB")
        compare(subtitles.mode, "language")
        compare(subtitles.languageField.text, "eng-GB")
        verify(subtitles.resetButton.visible)
        subtitles.resetButton.activate()
        settle(f)
        compare(callsFor(f.api, "DELETE", "/api/user/settings/video.subtitle_language").length, 1)
        compare(subtitles.mode, "source")

        // Forced-only is its own boolean setting.
        f.page.forcedSubtitlesToggle.switchItem.toggle()
        settle(f)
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
        settle(f)
        compare(audio.customMode, true)
        compare(audio.customField.visible, true)
        audio.customField.text = "-20.5"
        audio.saveCustomButton.activate()
        settle(f)
        const putsCustom = callsFor(f.api, "PUT", "/api/user/audio-preferences/")
        compare(putsCustom.length, 1)
        compare(putsCustom[0].body.version, 2)
        compare(putsCustom[0].body.payload.targetLufs, -20.5)
        compare(audio.targetLufs, -20.5)
        compare(f.controller.musicEngine.refreshPreferencesCalls, 1)

        audio.normalizationSwitch.toggle()
        settle(f)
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
        settle(f)
        compare(f.router.path, "/equalizer")
    }

    function conflict(version) {
        return { ok: false, status: 409, error: "The preferences changed.", errorCode: "409", errorReason: "",
                 data: { error: { message: "The preferences changed.", code: 409, details: { currentVersion: version } } },
                 retryAfterSeconds: 0, networkError: 0 }
    }

    /** A preferences document at `path` that refuses a save naming another version than its own. */
    function documentRoutes(path, document) {
        const entry = () => ok({ data: { payload: document.payload, version: document.version } })
        return {
            ["GET " + path]: entry,
            ["PUT " + path]: body => {
                if (body.version !== document.version) return conflict(document.version)
                document.payload = body.payload
                document.version += 1
                return entry()
            }
        }
    }

    function test_an_audio_conflict_lets_the_user_choose() {
        const path = "/api/user/audio-preferences/"
        const server = { payload: { normalizationEnabled: true, targetLufs: -16 }, version: 2 }
        const f = createPage(baseRoutes(documentRoutes(path, server)))
        const audio = f.page.audioSection
        const dialog = f.page.conflictDialog

        server.version = 5
        server.payload = { normalizationEnabled: true, targetLufs: -23 }
        audio.normalizationSwitch.toggle()
        tryCompare(dialog, "opened", true)
        verify(dialog.message.indexOf("version 5") >= 0)
        dialog.confirmButton.activate()
        tryCompare(dialog, "visible", false)
        settle(f)
        compare(callsFor(f.api, "PUT", path)[1].body.version, 5)
        compare(server.payload.normalizationEnabled, false)
        compare(audio.normalizationEnabled, false)
        verify(!audio.saving)
        compare(f.controller.musicEngine.refreshPreferencesCalls, 1)

        server.version = 9
        server.payload = { normalizationEnabled: true, targetLufs: -23 }
        audio.setTargetLufs(-14)
        tryCompare(dialog, "opened", true)
        dialog.reject()
        tryCompare(dialog, "visible", false)
        settle(f)
        compare(audio.targetLufs, -23)
        compare(audio.normalizationEnabled, true)
        compare(audio.errorLabel.visible, false)
        verify(!audio.saving)
        compare(server.version, 9)
        audio.setTargetLufs(-14)
        settle(f)
        compare(server.version, 10)
        verify(!dialog.visible)
    }

    function test_a_player_conflict_lets_the_user_choose() {
        const path = "/api/user/player-preferences/"
        const server = { payload: { volume: 0.8, shuffle: false }, version: 1 }
        const f = createPage(baseRoutes(documentRoutes(path, server)))
        const store = f.page.store
        const dialog = f.page.conflictDialog
        const answers = []

        server.version = 4
        store.savePlayerPreferences({ crossfadeEnabled: true }, ok => answers.push(ok))
        tryCompare(dialog, "opened", true)
        compare(answers.length, 0)
        dialog.confirmButton.activate()
        tryVerify(() => answers.length === 1)
        compare(answers, [true])
        compare(server.version, 5)
        compare(server.payload.crossfadeEnabled, true)

        server.version = 8
        server.payload = { volume: 0.3, shuffle: true }
        store.savePlayerPreferences({ crossfadeEnabled: false }, ok => answers.push(ok))
        tryCompare(dialog, "opened", true)
        dialog.cancelButton.activate()
        tryVerify(() => answers.length === 2)
        compare(answers, [true, true])
        compare(store.playerPayload.shuffle, true)
        compare(store.player.version, 8)
        store.savePlayerPreferences({ crossfadeEnabled: true })
        tryVerify(() => server.version === 9)
    }

    function test_crossfade_is_saved_and_reaches_the_music_engine() {
        const path = "/api/user/player-preferences/"
        const server = { payload: { volume: 0.8 }, version: 1 }
        const f = createPage(baseRoutes(documentRoutes(path, server)))
        const crossfade = f.page.audioSection.crossfade
        const slider = crossfade.lengthSlider
        compare(crossfade.switchItem.checked, false)
        compare(crossfade.lengthLabel.text, "5 s")
        verify(!slider.enabled)

        crossfade.switchItem.toggle()
        verify(slider.enabled)
        tryVerify(() => server.payload.crossfadeEnabled === true)
        compare(server.payload.crossfadeDuration, 5)
        compare(server.payload.volume, 0.8)
        tryVerify(() => f.controller.musicEngine.refreshPreferencesCalls === 1)

        slider.control.forceActiveFocus()
        keyClick(Qt.Key_Right)
        keyClick(Qt.Key_Right)
        compare(crossfade.lengthLabel.text, "7 s")
        tryVerify(() => server.payload.crossfadeDuration === 7)
        verify(slider.control.activeFocus)
        settle(f)
        compare(crossfade.crossfadeDuration, 7)

        // A drag is saved once, where it ends.
        const saves = callsFor(f.api, "PUT", path).length
        const handle = slider.control.handle
        const y = slider.control.height / 2
        const from = handle.x + handle.width / 2
        mousePress(slider.control, from, y)
        for (let x = from; x < slider.control.width; x += 10) mouseMove(slider.control, x, y)
        mouseMove(slider.control, slider.control.width, y)
        compare(crossfade.lengthLabel.text, "12 s")
        compare(callsFor(f.api, "PUT", path).length, saves)
        mouseRelease(slider.control, slider.control.width, y)
        tryVerify(() => server.payload.crossfadeDuration === 12)
        settle(f)
        compare(callsFor(f.api, "PUT", path).length, saves + 1)
        compare(crossfade.lengthLabel.text, "12 s")
        verify(!crossfade.errorLabel.visible)
    }

    function test_crossfade_shows_what_the_server_has_after_a_refused_save() {
        const path = "/api/user/player-preferences/"
        const f = createPage(baseRoutes({
            ["GET " + path]: ok({ data: { payload: { crossfadeEnabled: true, crossfadeDuration: 8 }, version: 1 } }),
            ["PUT " + path]: fail(503, "Not now.")
        }))
        const crossfade = f.page.audioSection.crossfade
        compare(crossfade.switchItem.checked, true)
        compare(crossfade.lengthLabel.text, "8 s")

        crossfade.switchItem.toggle()
        tryCompare(crossfade.errorLabel, "visible", true)
        compare(crossfade.switchItem.checked, true)
        verify(!crossfade.retryButton.visible)
        compare(f.controller.musicEngine.refreshPreferencesCalls, 0)
    }

    function test_crossfade_is_read_again_after_a_failed_first_read() {
        const path = "/api/user/player-preferences/"
        const f = createPage(baseRoutes({ ["GET " + path]: fail(503, "Not now.") }))
        const crossfade = f.page.audioSection.crossfade
        compare(crossfade.errorLabel.visible, true)
        verify(!crossfade.switchItem.enabled)

        f.api.routes = baseRoutes({
            ["GET " + path]: ok({ data: { payload: { crossfadeEnabled: true, crossfadeDuration: 3 }, version: 1 } })
        })
        crossfade.retryButton.activate()
        tryCompare(crossfade.switchItem, "checked", true)
        verify(crossfade.switchItem.enabled)
        compare(crossfade.lengthLabel.text, "3 s")
        verify(!crossfade.errorLabel.visible)
    }

    function passkey(id, name, lastUsedAt) {
        return { publicId: id, name: name, createdAt: "2026-10-01T09:00:00+00:00", lastUsedAt: lastUsedAt }
    }

    function test_passkeys_are_listed_and_deleted_after_a_step_up() {
        let passkeys = [passkey("key-1", "Phone", null), passkey("key-2", "Laptop", "2026-10-02T09:00:00+00:00")]
        let answer = fail(422, "The password or code is incorrect.")
        const f = createPage(baseRoutes({
            "GET /api/auth/passkey": () => ok({ data: passkeys }),
            "DELETE /api/auth/passkey/key-1": () => {
                if (answer.ok) passkeys = passkeys.filter(entry => entry.publicId !== "key-1")
                return answer
            }
        }), { totpEnabled: true })
        const section = f.page.securitySection.passkeys
        compare(section.rows.count, 2)
        verify(findChild(section, "settingsPasskeyMeta-key-1").text.indexOf("Created") === 0)
        verify(findChild(section, "settingsPasskeyMeta-key-2").text.indexOf("Last used") > 0)

        findChild(section, "settingsDeletePasskey-key-1").activate()
        const dialog = section.dialog
        tryCompare(dialog, "opened", true)
        verify(dialog.descriptionLabel.text.indexOf("Phone") >= 0)
        verify(dialog.descriptionLabel.text.indexOf("other devices") >= 0)
        dialog.submit()
        tryCompare(dialog.errorLabel, "visible", true)
        compare(callsFor(f.api, "DELETE", "/api/auth/passkey/key-1").length, 0)

        dialog.passwordField.text = "wrong"
        dialog.totpField.text = "111111"
        dialog.confirmButton.activate()
        tryCompare(dialog, "busy", false)
        verify(dialog.visible)
        compare(dialog.errorLabel.text, "The password or code is incorrect.")
        compare(dialog.passwordField.text, "")

        answer = ok({ data: { message: "Passkey deleted." } })
        dialog.passwordField.text = "current-password"
        dialog.totpField.text = "222222"
        dialog.confirmButton.activate()
        settle(f)
        const deletions = callsFor(f.api, "DELETE", "/api/auth/passkey/key-1")
        compare(deletions.length, 2)
        compare(deletions[1].body, { currentPassword: "current-password", totpCode: "222222" })
        tryCompare(dialog, "visible", false)
        compare(section.rows.count, 1)

        // An account with a password may delete its only passkey, but hears what it means.
        findChild(section, "settingsDeletePasskey-key-2").activate()
        tryCompare(dialog, "opened", true)
        verify(dialog.descriptionLabel.text.indexOf("only passkey") >= 0)
    }

    function test_the_last_passkey_of_an_account_without_a_password_stays() {
        const f = createPage(baseRoutes({
            "GET /api/auth/passkey": ok({ data: [passkey("key-1", "Phone", null)] })
        }), { hasPassword: false })
        const section = f.page.securitySection.passkeys
        const button = findChild(section, "settingsDeletePasskey-key-1")
        verify(!button.enabled)
        verify(section.keptNote.visible)
        section.requestDelete(section.passkeys[0])
        verify(!section.dialog.visible)
    }

    function test_the_passkey_list_reports_a_failed_read() {
        let answer = fail(500, "Passkeys are unavailable.")
        const f = createPage(baseRoutes({ "GET /api/auth/passkey": () => answer }))
        const section = f.page.securitySection.passkeys
        verify(section.errorLabel.visible)
        verify(!section.emptyLabel.visible)
        answer = ok({ data: [] })
        section.retryButton.activate()
        tryCompare(section.emptyLabel, "visible", true)
        verify(!section.errorLabel.visible)
    }

    function test_an_app_key_is_made_after_a_step_up_shown_once_and_revoked() {
        let keys = [{ publicId: "key-1", name: "Car", createdAt: "2026-12-01T09:00:00+00:00", lastUsedAt: null }]
        let answer = fail(422, "The password or code is incorrect.")
        let revocation = fail(503, "Not now.")
        const f = createPage(baseRoutes({
            "GET /api/user/app-keys": () => ok({ data: keys }),
            "POST /api/user/app-keys": body => {
                if (!answer.ok) return answer
                const made = { publicId: "key-2", name: body.name, createdAt: "2026-12-25T09:00:00+00:00" }
                keys = [Object.assign({ lastUsedAt: null }, made)].concat(keys)
                return ok({ data: Object.assign({ key: "x7k2m-9qwer-4tyh8-z3cvb-n5p6d" }, made) }, 201)
            },
            "DELETE /api/user/app-keys/key-1": () => {
                if (revocation.ok) keys = keys.filter(entry => entry.publicId !== "key-1")
                return revocation
            }
        }), { totpEnabled: true })
        const section = f.page.appKeysSection
        compare(section.rows.count, 1)
        verify(findChild(section, "settingsAppKeyMeta-key-1").text.endsWith("Not used yet"))

        section.makeButton.activate()
        const dialog = section.dialog
        tryCompare(dialog, "opened", true)
        dialog.submit()
        compare(dialog.errorLabel.text, "Enter the name of the app or device.")
        dialog.nameField.text = "Phone"
        dialog.passwordField.text = "wrong"
        dialog.totpField.text = "111111"
        dialog.confirmButton.activate()
        tryCompare(dialog.errorLabel, "text", "The password or code is incorrect.")
        compare(dialog.passwordField.text, "")
        compare(dialog.nameField.text, "Phone")

        answer = ok({})
        dialog.passwordField.text = "current-password"
        dialog.totpField.text = "222222"
        dialog.confirmButton.activate()
        tryCompare(dialog.keyEntry, "text", "x7k2m-9qwer-4tyh8-z3cvb-n5p6d")
        compare(callsFor(f.api, "POST", "/api/user/app-keys")[1].body, { name: "Phone", currentPassword: "current-password", totpCode: "222222" })
        compare(dialog.userEntry.text, "anna@baander.app")
        verify(dialog.serverEntry.text.startsWith("https://"))
        verify(!dialog.passwordField.visible)
        dialog.keyEntry.copyButton.activate()
        compare(dialog.keyEntry.copyButton.text, "Copied")
        tryCompare(section.rows, "count", 2)
        dialog.confirmButton.activate()
        tryCompare(dialog, "visible", false)
        compare(dialog.keyEntry.text, "")

        findChild(section, "settingsRevokeAppKey-key-1").activate()
        tryCompare(section.revokeDialog, "opened", true)
        verify(section.revokeDialog.title.indexOf("Car") >= 0)
        compare(callsFor(f.api, "DELETE", "/api/user/app-keys/key-1").length, 0)
        section.revokeDialog.accept()
        tryCompare(section.errorLabel, "text", "Not now.")
        compare(section.rows.count, 2)
        revocation = ok(null, 204)
        section.requestRevoke(section.keys[1])
        section.revokeDialog.accept()
        tryCompare(section.rows, "count", 1)
        verify(!section.errorLabel.visible)
    }

    function test_a_new_app_key_leaves_the_screen_with_the_session() {
        const f = createPage(baseRoutes({
            "POST /api/user/app-keys": body => ok({ data: { publicId: "key-1", name: body.name, key: "x7k2m-9qwer-4tyh8-z3cvb-n5p6d", createdAt: "2026-12-25T09:00:00+00:00" } }, 201)
        }))
        const section = f.page.appKeysSection
        section.makeButton.activate()
        tryCompare(section.dialog, "opened", true)
        section.dialog.nameField.text = "Phone"
        section.dialog.passwordField.text = "current-password"
        section.dialog.confirmButton.activate()
        tryCompare(section.dialog.keyEntry, "text", "x7k2m-9qwer-4tyh8-z3cvb-n5p6d")

        f.auth.authenticated = false
        tryCompare(section.dialog, "visible", false)
        compare(section.dialog.keyEntry.text, "")
    }

    function test_app_keys_say_what_an_account_without_a_password_and_a_failed_read_need() {
        let answer = fail(500, "App keys are unavailable.")
        const f = createPage(baseRoutes({ "GET /api/user/app-keys": () => answer }), { hasPassword: false })
        const section = f.page.appKeysSection
        verify(section.errorLabel.visible)
        verify(!section.emptyLabel.visible)
        answer = ok({ data: [] })
        section.retryButton.activate()
        tryCompare(section.emptyLabel, "visible", true)
        verify(!section.errorLabel.visible)

        section.makeButton.activate()
        tryCompare(section.dialog, "opened", true)
        verify(section.dialog.passwordlessNote.visible)
        verify(!section.dialog.confirmButton.enabled)
        verify(!section.dialog.nameField.visible)
    }

    Component {
        id: liveComponent
        QtObject {
            property bool ready: true
            property var families: ["account"]
            signal changed(var families)
        }
    }

    Component {
        id: appearanceComponent
        QtObject {
            property string mood: "dark"
            property string accent: ""
            property bool followsSystem: true
            property var asked: []
            property bool stored: true
            function readMood(mood) { asked = asked.concat(["read " + mood]) }
            function setAccent(accent) { asked = asked.concat(["accent " + accent]) }
            function chooseMood(mood) {
                asked = asked.concat(["choose " + mood])
                this.mood = mood
                followsSystem = false
            }
            function setFollowsSystem(follows) {
                if (stored) followsSystem = follows
                return stored
            }
        }
    }

    function test_the_theme_can_follow_the_system() {
        const f = createPage(baseRoutes({ "GET /api/user/theme-mood/": ok({ mood: "warm" }) }))
        const section = findChild(f.page, "settingsAppearanceSection")
        const toggle = findChild(f.page, "settingsFollowSystem")
        verify(!toggle.visible)
        const appearance = createTemporaryObject(appearanceComponent, testCase)
        f.page.store.appearance = appearance
        verify(toggle.visible && toggle.checked)
        const shown = () => [0, 1, 2, 3].map(i => section.moodRepeater.itemAt(i)).filter(card => card.active).map(card => card.objectName)
        compare(shown(), ["settingsMood-dark"])

        section.moodRepeater.itemAt(2).choose()
        compare(appearance.asked, ["choose cool"])
        compare(shown(), ["settingsMood-cool"])
        verify(!toggle.checked)

        appearance.stored = false
        toggle.toggle()
        verify(!toggle.checked)
        verify(findChild(f.page, "settingsFollowSystemError").visible)
        appearance.stored = true
        toggle.toggle()
        verify(toggle.checked && !findChild(f.page, "settingsFollowSystemError").visible)
    }

    function test_preferences_follow_a_change_made_elsewhere() {
        const server = { skip: false, mood: "dark", audio: { normalizationEnabled: true, targetLufs: -16 }, volume: 0.8 }
        const f = createPage(baseRoutes({
            "GET /api/user/settings": () => ok({ data: [
                setting("video.auto_skip_intro", server.skip, server.skip ? true : null, false),
                setting("video.subtitle_language", "source", null, "source")
            ] }),
            "GET /api/user/theme-mood/": () => ok({ mood: server.mood }),
            "GET /api/user/audio-preferences/": () => ok({ data: { payload: server.audio, version: 3 } }),
            "GET /api/user/player-preferences/": () => ok({ data: { payload: { volume: server.volume }, version: 2 } })
        }))
        const store = f.page.store

        server.skip = true
        server.mood = "warm"
        server.audio = { normalizationEnabled: false, targetLufs: -23 }
        server.volume = 0.4
        f.client.change(["preferences"])
        tryCompare(f.page.autoSkipToggle, "checked", true)
        tryCompare(store, "themeMood", "warm")
        compare(DesktopTheme.mood, "warm")
        tryCompare(f.page.audioSection, "targetLufs", -23)
        compare(f.page.audioSection.normalizationSwitch.checked, false)
        tryVerify(() => store.playerPayload.volume === 0.4)
        compare(store.audio.version, 3)
        DesktopTheme.applyMood("dark")

        // A failed read keeps what is shown and says nothing.
        const loaded = f.api.routes
        f.api.routes = Object.assign({}, loaded, { "GET /api/user/audio-preferences/": fail(503, "Not now.") })
        server.skip = false
        f.client.change(["preferences"])
        const audioReads = callsFor(f.api, "GET", "/api/user/audio-preferences/").length
        tryVerify(() => callsFor(f.api, "GET", "/api/user/audio-preferences/").length > audioReads)
        tryCompare(f.page.autoSkipToggle, "checked", false)
        compare(f.page.audioSection.targetLufs, -23)
        verify(!f.page.audioSection.errorLabel.visible)
    }

    function test_a_live_read_overtaken_by_a_save_is_dropped() {
        let skip = false
        let duringRead = null
        const entry = () => setting("video.auto_skip_intro", skip, skip ? true : null, false)
        const f = createPage(baseRoutes({
            "GET /api/user/settings": () => {
                const answer = ok({ data: [entry()] })
                if (duringRead) duringRead()
                return answer
            },
            "PUT /api/user/settings/video.auto_skip_intro": body => {
                skip = body.value
                return ok({ data: entry() })
            }
        }))
        const shown = []
        f.page.store.settingsChanged.connect(() => shown.push(f.page.autoSkipToggle.checked))
        duringRead = () => {
            duringRead = null
            f.page.autoSkipToggle.requestToggle(true)
        }
        const reads = callsFor(f.api, "GET", "/api/user/settings").length
        f.client.change(["preferences"])
        // The dropped read is repeated.
        tryVerify(() => callsFor(f.api, "GET", "/api/user/settings").length === reads + 2)
        verify(shown.length > 0 && shown.every(checked => checked))
        compare(f.page.autoSkipToggle.checked, true)
    }

    function test_unsaved_preferences_hold_the_live_read() {
        const server = { language: "source" }
        const f = createPage(baseRoutes({
            "GET /api/user/settings": () => ok({ data: [
                setting("video.subtitle_language", server.language, server.language === "source" ? null : server.language, "source")
            ] }),
            "PUT /api/user/settings/video.subtitle_language": body => {
                server.language = body.value
                return ok({ data: setting("video.subtitle_language", body.value, body.value, "source") })
            }
        }))
        const subtitles = f.page.subtitleDefaults
        const reads = () => callsFor(f.api, "GET", "/api/user/settings").length
        const before = reads()

        subtitles.selectMode("language")
        subtitles.languageField.text = "da"
        f.client.change(["preferences"])
        wait(300)
        compare(reads(), before)
        compare(subtitles.languageField.text, "da")

        subtitles.saveLanguage()
        tryVerify(() => reads() === before + 1)
        compare(server.language, "da")
        compare(subtitles.mode, "language")

        const audio = f.page.audioSection
        audio.loudnessCombo.optionSelected("custom")
        audio.customField.text = "-19"
        f.client.change(["preferences"])
        wait(300)
        compare(reads(), before + 1)
        compare(audio.customField.text, "-19")
    }

    function test_the_account_follows_a_change_made_elsewhere() {
        const f = createPage()
        const live = createTemporaryObject(liveComponent, testCase)
        const account = f.page.accountSection
        account.liveReload.live = live

        f.auth.serverProfile = { name: "Renamed", totpEnabled: true, email: "new@baander.app" }
        live.changed(["account"])
        tryCompare(account.profileNameField, "text", "Renamed")
        compare(account.emailValue.text, "new@baander.app")
        compare(f.auth.silentReads, 1)

        account.profileNameField.text = "My draft"
        f.auth.serverProfile = { name: "Renamed again" }
        live.changed(["account"])
        tryCompare(account.liveReload, "newerAvailable", true)
        wait(300)
        compare(f.auth.silentReads, 1)
        compare(account.profileNameField.text, "My draft")
        // A profile read for another reason leaves the typed name alone too.
        f.auth.refreshProfileSilently()
        compare(account.profileNameField.text, "My draft")

        account.profileNameField.text = "Renamed again"
        tryCompare(f.auth, "silentReads", 3)
    }

    function test_a_saved_name_is_no_draft() {
        const f = createPage(baseRoutes({ "PUT /api/auth/me": ok({ data: {} }) }))
        const account = f.page.accountSection
        account.liveReload.live = createTemporaryObject(liveComponent, testCase)
        account.profileNameField.text = "  New name "
        verify(account.liveReload.held)
        account.saveNameButton.activate()
        tryCompare(account.liveReload, "held", false)
        f.auth.name = "New name"
        f.auth.profileChanged()
        compare(account.profileNameField.text, "New name")
    }

    function test_the_passkey_list_follows_the_account() {
        let passkeys = [passkey("key-1", "Phone", null)]
        const f = createPage(baseRoutes({ "GET /api/auth/passkey": () => ok({ data: passkeys }) }))
        const section = f.page.securitySection.passkeys
        passkeys = [passkey("key-1", "Phone", null), passkey("key-2", "Laptop", null)]
        f.client.change(["account"])
        tryCompare(section.rows, "count", 2)
    }

    function test_appearance_applies_mood_and_accent_palettes_at_runtime() {
        const routes = baseRoutes()
        const f = createPage(routes)
        const appearance = f.page.appearanceSection
        compare(DesktopTheme.mood, "dark")
        compare(DesktopTheme.accentName, "violet")

        appearance.selectMood("warm")
        settle(f)
        const moodCalls = callsFor(f.api, "PUT", "/api/user/theme-mood/")
        compare(moodCalls.length, 1)
        compare(moodCalls[0].body.mood, "warm")
        compare(DesktopTheme.mood, "warm")
        compare(String(DesktopTheme.color.background).toLowerCase(), DesktopTheme.palettes.warm.violet.background)

        appearance.selectAccent("blue")
        settle(f)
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
        }), { totpEnabled: true })

        const account = f.page.accountSection
        const accountReads = f.client.accountReads
        compare(account.emailValue.text, "member@baander.app")

        account.profileNameField.text = "New Name"
        account.saveNameButton.activate()
        settle(f)
        compare(callsFor(f.api, "PUT", "/api/auth/me").length, 1)
        compare(callsFor(f.api, "PUT", "/api/auth/me")[0].body.name, "New Name")
        tryCompare(f.client, "accountReads", accountReads + 1)
        verify(account.noticeLabel.text.indexOf("Profile updated") >= 0)

        // Email change with password + TOTP step-up.
        account.changeEmailButton.activate()
        settle(f)
        verify(account.emailDialog.visible)
        compare(account.emailDialog.totpField.visible, true)
        account.emailDialog.emailField.text = "new@baander.app"
        account.emailDialog.passwordField.text = "current-password"
        account.emailDialog.totpField.text = "123456"
        account.emailDialog.confirmButton.activate()
        settle(f)
        const emailCalls = callsFor(f.api, "PUT", "/api/auth/me/email")
        compare(emailCalls.length, 1)
        compare(emailCalls[0].body.email, "new@baander.app")
        compare(emailCalls[0].body.currentPassword, "current-password")
        compare(emailCalls[0].body.totpCode, "123456")
        verify(!account.emailDialog.visible)
        tryCompare(f.client, "accountReads", accountReads + 2)

        // Password change: confirmation mismatch blocks the request.
        account.changePasswordButton.activate()
        settle(f)
        verify(account.passwordDialog.visible)
        account.passwordDialog.newPasswordField.text = "new-password"
        account.passwordDialog.confirmPasswordField.text = "different-password"
        account.passwordDialog.currentPasswordField.text = "current-password"
        account.passwordDialog.totpField.text = "654321"
        account.passwordDialog.confirmButton.activate()
        settle(f)
        compare(callsFor(f.api, "PUT", "/api/auth/me/password").length, 0)
        verify(account.passwordDialog.errorLabel.text.length > 0)
        verify(account.passwordDialog.visible)

        account.passwordDialog.confirmPasswordField.text = "new-password"
        account.passwordDialog.confirmButton.activate()
        settle(f)
        const passwordCalls = callsFor(f.api, "PUT", "/api/auth/me/password")
        compare(passwordCalls.length, 1)
        compare(passwordCalls[0].body.newPassword, "new-password")
        compare(passwordCalls[0].body.currentPassword, "current-password")
        compare(passwordCalls[0].body.totpCode, "654321")
        verify(!account.passwordDialog.visible)
        tryCompare(f.client, "accountReads", accountReads + 3)

        // Language saves an explicit choice and resets to server default.
        account.languageCombo.selectIndex(1)
        settle(f)
        const langPuts = callsFor(f.api, "PUT", "/api/user/settings/language")
        compare(langPuts.length, 1)
        compare(langPuts[0].body.value, "en")
        account.languageCombo.selectIndex(0)
        settle(f)
        compare(callsFor(f.api, "DELETE", "/api/user/settings/language").length, 1)
        compare(account.languageCombo.value, "__server_default__")

        account.logoutButton.activate()
        settle(f)
        compare(f.auth.logoutCalls, 1)
    }

    function test_two_factor_sign_in_goes_on_with_the_first_code_of_the_app() {
        const secret = "JBSWY3DPEHPK3PXP".repeat(3) + "JBSW"
        const f = createPage(baseRoutes({
            "POST /api/auth/totp/setup": ok({ data: { secret: secret, provisioningUri: "otpauth://totp/B:a?secret=" + secret } }),
            "POST /api/auth/totp/enable": body => body.code === "123456"
                ? ok({ data: { message: "Two-factor authentication turned on." } })
                : fail(400, "That code was not accepted.")
        }), { totpEnabled: false })
        const section = f.page.securitySection.twoFactor
        const dialog = section.dialog
        section.changeButton.activate()
        settle(f)
        verify(dialog.visible)
        compare(dialog.codeField.visible, false)
        dialog.passwordField.text = "current-password"
        dialog.confirmButton.activate()
        settle(f)
        compare(callsFor(f.api, "POST", "/api/auth/totp/setup")[0].body.currentPassword, "current-password")
        compare(dialog.keyField.text, "JBSW Y3DP EHPK 3PXP ".repeat(3) + "JBSW")
        verify(dialog.keyField.area.contentHeight <= dialog.keyField.scrollView.height)
        verify(dialog.qrCode.visible && dialog.qrCode.moduleCount > 21)
        compare(dialog.passwordField.text, "")

        dialog.codeField.text = "000 000"
        dialog.confirmButton.activate()
        settle(f)
        compare(dialog.errorLabel.text, "That code was not accepted.")
        compare(dialog.codeField.text, "")
        verify(dialog.scanning)

        const reads = f.client.accountReads
        dialog.codeField.text = "123 456"
        dialog.confirmButton.activate()
        settle(f)
        compare(callsFor(f.api, "POST", "/api/auth/totp/enable")[1].body.code, "123456")
        verify(!dialog.visible)
        compare(dialog.setup, null)
        compare(section.noticeLabel.text, "Two-factor authentication turned on.")
        tryCompare(f.client, "accountReads", reads + 1)
    }

    function test_two_factor_sign_in_goes_off_with_the_password_and_a_code() {
        const f = createPage(baseRoutes({
            "POST /api/auth/totp/disable": ok({ data: { message: "Two-factor authentication turned off." } })
        }), { totpEnabled: true })
        const section = f.page.securitySection.twoFactor
        const dialog = section.dialog
        verify(section.statusLabel.text.startsWith("On."))
        compare(section.changeButton.text, "Turn off")
        section.changeButton.activate()
        settle(f)
        dialog.passwordField.text = "current-password"
        dialog.codeField.text = "654321"
        dialog.confirmButton.activate()
        settle(f)
        const calls = callsFor(f.api, "POST", "/api/auth/totp/disable")
        compare(calls.length, 1)
        compare(calls[0].body.currentPassword, "current-password")
        compare(calls[0].body.totpCode, "654321")
        verify(!dialog.visible)
        compare(section.noticeLabel.text, "Two-factor authentication turned off.")
    }

    function test_an_account_without_a_password_sets_up_two_factor_sign_in_on_the_web() {
        const f = createPage(baseRoutes({}), { hasPassword: false, totpEnabled: false })
        const section = f.page.securitySection.twoFactor
        section.changeButton.activate()
        settle(f)
        verify(section.dialog.passwordlessNote.visible)
        compare(section.dialog.confirmButton.enabled, false)
        section.dialog.submit()
        settle(f)
        compare(callsFor(f.api, "POST", "/api/auth/totp/setup").length, 0)
    }

    function test_account_verification_resend_and_passkey_limitations() {
        const f = createPage(baseRoutes({
        }), { hasPassword: false, emailVerifiedAt: "", pendingEmail: "pending@baander.app", totpEnabled: false })
        const page = f.page
        const account = page.accountSection
        compare(account.pendingEmailLabel.visible, true)
        verify(account.pendingEmailLabel.text.indexOf("pending@baander.app") >= 0)
        compare(page.securitySection.passwordStatusLabel.text, "Password is not set")
        verify(page.securitySection.twoFactor.statusLabel.text.startsWith("Off."))
        verify(page.securitySection.emailStatusLabel.text.indexOf("pending@baander.app") >= 0)
        verify(page.securitySection.passkeyNoteLabel.text.indexOf("web app") >= 0)
        verify(account.passwordDialog.passwordlessNote.text.indexOf("Passkey") >= 0)

        account.resendButton.activate()
        settle(f)
        compare(f.auth.resendCalls, 1)
        compare(account.resendMessage, "Verification email sent.")

        account.changeEmailButton.activate()
        settle(f)
        verify(account.emailDialog.passwordlessNote.visible)
        account.emailDialog.emailField.text = "new@baander.app"
        account.emailDialog.submit()
        settle(f)
        compare(callsFor(f.api, "PUT", "/api/auth/me/email").length, 0)
        verify(account.emailDialog.errorLabel.text.indexOf("Passkey") >= 0)
        account.emailDialog.cancelButton.activate()

        account.changePasswordButton.activate()
        settle(f)
        verify(account.passwordDialog.passwordlessNote.visible)
        account.passwordDialog.newPasswordField.text = "new-password"
        account.passwordDialog.confirmPasswordField.text = "new-password"
        account.passwordDialog.submit()
        settle(f)
        compare(callsFor(f.api, "PUT", "/api/auth/me/password").length, 0)
        verify(account.passwordDialog.errorLabel.text.indexOf("Passkey") >= 0)
    }
}
