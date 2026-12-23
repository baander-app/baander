import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopExtrasHomes"
    when: windowShown
    width: 1280
    height: 900

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    Component { id: clientComponent; ScriptedClient {} }

    /** The client core over the same server. */
    function createClient(api) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        return client;
    }

    function response(ok, status, data) {
        return { ok: ok, status: status, data: data, error: ok ? "" : "Request failed", errorCode: ok ? "" : "ERR", errorReason: "", retryAfterSeconds: 0, networkError: 0 };
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var calls: []
            property var handler: null
            function getWithQuery(path, query, callback) {
                calls = calls.concat([{ path: path, query: query || {} }]);
                const answer = handler ? handler(path, query || {}) : response(false, 500, null);
                if (callback && typeof callback === "function") callback(answer);
            }
            function get(path, callback) {
                calls = calls.concat([{ path: path, query: {} }]);
                const answer = handler ? handler(path, {}) : response(false, 500, null);
                if (callback && typeof callback === "function") callback(answer);
            }
        }
    }

    Component {
        id: podcastsComponent
        PodcastsHomePage {}
    }

    Component {
        id: concertsComponent
        ConcertsHomePage {}
    }

    Component {
        id: ebooksComponent
        EbooksHomePage {}
    }

    Component {
        id: routerComponent
        QtObject {
            property var navigations: []
            function navigate(path) { navigations = navigations.concat([path]); }
        }
    }

    Component {
        id: settingsComponent
        SettingsPage {}
    }

    function recentItem(title, subtitle, cover) {
        return {
            publicId: "recent-1",
            activityType: "music",
            songTitle: title,
            songPublicId: "song-1",
            albumTitle: null,
            albumPublicId: null,
            artistName: subtitle,
            coverImage: cover ? { url: cover } : null,
            lastPlayedAt: "2026-01-01T00:00:00Z",
            playCount: 1
        };
    }

    function test_recent_home_pages_request_media_type_and_render_items() {
        const cases = [
            { component: podcastsComponent, routeName: "podcasts.home", mediaType: "podcasts", title: "Podcasts", recentLabel: "Recently Played" },
            { component: concertsComponent, routeName: "concerts.home", mediaType: "concerts", title: "Concerts", recentLabel: "Recently Watched" },
            { component: ebooksComponent, routeName: "ebooks.home", mediaType: "ebooks", title: "Ebooks", recentLabel: "Recently Read" }
        ];
        for (let i = 0; i < cases.length; ++i) {
            const testCaseData = cases[i];
            const api = create(fakeApiComponent);
            api.handler = function(path, query) {
                if (path === "/api/user/recent") {
                    return response(true, 200, { data: [recentItem("Recent " + testCaseData.mediaType, "Creator", "https://img.baander.app/cover.jpg")] });
                }
                return response(false, 404, null);
            };
            const page = create(testCaseData.component, { client: createClient(api) });
            verify(page !== null);
            tryCompare(page, "state", "ready");
            compare(page.routeName, testCaseData.routeName);
            compare(page.title, testCaseData.title);
            compare(page.recentLabel, testCaseData.recentLabel);
            compare(page.mediaType, testCaseData.mediaType);
            compare(page.state, "ready");
            compare(page.items.length, 1);
            compare(page.items[0].title, "Recent " + testCaseData.mediaType);
            compare(page.items[0].subtitle, "Creator");
            compare(page.itemsRepeater.count, 1);
            compare(api.calls.length, 1);
            compare(api.calls[0].path, "/api/user/recent");
            compare(api.calls[0].query.mediaType, testCaseData.mediaType);
            compare(api.calls[0].query.limit, 10);
            compare(page.loadingSpinner.visible, false);
            compare(page.emptyState.visible, false);
            compare(page.errorState.visible, false);
        }
    }

    function test_recent_home_empty_error_and_retry_states() {
        const api = create(fakeApiComponent);
        api.handler = function() { return response(true, 200, { data: [] }); };
        const page = create(podcastsComponent, { client: createClient(api) });
        tryCompare(page, "state", "ready");
        compare(page.items.length, 0);
        compare(page.emptyState.visible, true);
        compare(page.itemsRepeater.count, 0);

        const errorApi = create(fakeApiComponent);
        errorApi.handler = function() {
            return { ok: false, status: 500, data: null, error: "Recent activity unavailable", errorCode: "ERR", errorReason: "", retryAfterSeconds: 0, networkError: 0 };
        };
        const errorPage = create(concertsComponent, { client: createClient(errorApi) });
        tryCompare(errorPage, "state", "error");
        compare(errorPage.errorMessage, "Recent activity unavailable");
        compare(errorPage.errorState.visible, true);
        errorApi.handler = function() { return response(true, 200, { data: [recentItem("Concert", "Band", "")] }); };
        errorPage.read.retry();
        tryCompare(errorPage, "state", "ready");
        compare(errorPage.items.length, 1);
        compare(errorPage.errorState.visible, false);
    }

    function test_settings_links_to_downloads() {
        const router = create(routerComponent);
        const page = create(settingsComponent, { router: router });
        verify(page !== null);
        page.downloadsButton.activate();
        wait(0);
        compare(router.navigations.length, 1);
        compare(router.navigations[0], "/downloads");
    }
}
