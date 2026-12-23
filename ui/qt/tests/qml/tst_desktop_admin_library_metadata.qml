import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopAdminLibraryMetadata"
    when: windowShown
    width: 1200
    height: 800

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool isAdmin: true
            property bool isSuperAdmin: true
            property var roles: ["ROLE_ADMIN", "ROLE_SUPER_ADMIN"]
            function hasRole(role) { return roles.indexOf(role) >= 0 }
        }
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var handler: null
            property var calls: []

            function perform(method, path, body, query, callback) {
                const next = calls.slice();
                next.push({ method: method, path: path, body: body || {}, query: query || {} });
                calls = next;
                let response = handler ? handler(method, path, body || {}, query || {}) : null;
                if (!response) response = { ok: false, status: 404, data: null, error: "Unhandled",
                    errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: false };
                if (typeof callback === "function") callback(response);
                return calls.length;
            }

            function get(path, callback) { return perform("GET", path, {}, {}, callback); }
            function getWithQuery(path, query, callback) { return perform("GET", path, {}, query, callback); }
            function post(path, body, callback) { return perform("POST", path, body, {}, callback); }
            function postWithQuery(path, body, query, callback) { return perform("POST", path, body, query, callback); }
            function put(path, body, callback) { return perform("PUT", path, body, {}, callback); }
            function putWithQuery(path, body, query, callback) { return perform("PUT", path, body, query, callback); }
            function patch(path, body, callback) { return perform("PATCH", path, body, {}, callback); }
            function patchWithQuery(path, body, query, callback) { return perform("PATCH", path, body, query, callback); }
            function remove(path, body, callback) { return perform("DELETE", path, body, {}, callback); }
            function del(path, body, callback) { return perform("DELETE", path, body, {}, callback); }
            function removeWithQuery(path, body, query, callback) { return perform("DELETE", path, body, query, callback); }
            function request(method, path, body, query, callback) { return perform(String(method).toUpperCase(), path, body, query, callback); }
        }
    }

    Component { id: clientComponent; ScriptedClient {} }
    Component {
        id: pageComponent
        AdminLibraryPage {}
    }


    function ok(data) {
        return { ok: true, status: 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: false };
    }

    function fail(status, message, reason) {
        return { ok: false, status: status, data: null, error: message || "Request failed",
            errorCode: "", errorReason: reason || "", retryAfterSeconds: 0, networkError: false };
    }

    function createAuth(superAdmin) {
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        auth.isSuperAdmin = superAdmin;
        auth.roles = superAdmin ? ["ROLE_ADMIN", "ROLE_SUPER_ADMIN"] : ["ROLE_ADMIN"];
        return auth;
    }

    function createPage(api, auth) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        return createTemporaryObject(pageComponent, testCase.Window.window.contentItem, { api: api, client: client, auth: auth });
    }

    function openMetadata(page) {
        page.selectTab("metadata");
        const tab = page.contentLoader.item;
        verify(tab !== null);
        return tab;
    }

    function lastCall(api, method, path) {
        for (let i = api.calls.length - 1; i >= 0; --i) {
            if (api.calls[i].method === method && api.calls[i].path === path) return api.calls[i];
        }
        return null;
    }

    function matchCandidatesResponse() {
        return ok({ data: {
            type: "album", publicId: "album-1", title: "Gold", artist: "ABBA",
            candidates: [{
                id: "rel-1", score: 98, title: "Gold", artistCredit: "ABBA", date: "1992",
                country: "GB", status: "Official", disambiguation: null, barcode: "123",
                labels: ["Polydor"], catalogNumbers: ["519"], formats: ["CD"], trackCount: 9,
                mediumCount: 1, releaseGroupId: "rg-1", releaseGroupType: "Album", hasFrontCover: true
            }]
        } });
    }

    function matchComparisonResponse() {
        return ok({ data: {
            type: "album", publicId: "album-1", candidateId: "rel-1",
            fields: [
                { key: "title", field: "title", songPublicId: null, current: "Gold", proposed: "Gold",
                  ticked: true, locked: false, changes: false },
                { key: "year", field: "year", songPublicId: null, current: null, proposed: 1992,
                  ticked: true, locked: false, changes: true },
                { key: "mbid", field: "mbid", songPublicId: null, current: null, proposed: "rg-1",
                  ticked: true, locked: false, changes: true }
            ],
            credits: {
                key: "credits", songPublicId: null,
                current: [{ artistPublicId: "artist-1", artistName: "ABBA", role: "primary", creditedName: "ABBA" }],
                proposed: [{ role: "primary", creditedName: "ABBA", musicbrainzArtistId: "mbid-a",
                    artist: { publicId: "artist-1", name: "ABBA", takesId: true } }],
                ticked: true, changes: false
            },
            tracks: [], artistActions: []
        } });
    }

    function test_metadata_sync_providers_and_role_actions() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createAuth(true);
        let providers = [
            { id: "musicbrainz", name: "MusicBrainz", enabled: true, configured: true,
              attributionText: "", attributionUrl: "" },
            { id: "tmdb", name: "TMDB", enabled: false, configured: false,
              attributionText: "", attributionUrl: "" }
        ];
        api.handler = function(method, path, body) {
            if (method === "GET" && path === "/api/admin/metadata/sync-status") {
                return ok({ data: { lastSyncAt: "2026-12-18T10:00:00Z", totalTracks: 100, syncedTracks: 80,
                    pendingTracks: 15, failedTracks: 5,
                    sources: [{ name: "musicbrainz", synced: 70, failed: 2 }] } });
            }
            if (method === "GET" && path === "/api/admin/metadata/providers") return ok({ data: providers });
            if (method === "GET" && path === "/api/genres/") return ok({ data: [{ publicId: "g1" }, { publicId: "g2" }] });
            if (method === "GET" && path === "/api/admin/metadata/match/reviews") {
                return ok({ data: { items: [], next_cursor: null, has_next_page: false, per_page: 50 } });
            }
            if (method === "GET" && path === "/api/admin/video-matches/reviews") {
                return ok({ data: { items: [], nextCursor: null, hasNextPage: false, perPage: 50, pausedProviders: [] } });
            }
            if (method === "GET" && path === "/api/libraries") return ok({ data: [] });
            if (method === "PATCH" && path === "/api/admin/metadata/providers/musicbrainz") {
                providers = providers.map(function(entry) {
                    return entry.id === "musicbrainz" ? Object.assign({}, entry, { enabled: body.enabled }) : entry;
                });
                return ok({ data: providers[0] });
            }
            if (method === "POST" && path === "/api/admin/metadata/trigger-sync") {
                return ok({ data: { jobsDispatched: body.source === "genres" ? 5 : 2 } });
            }
            return fail(404, "Unhandled " + method + " " + path);
        };
        const page = createPage(api, auth);
        const tab = openMetadata(page);
        tryCompare(tab, "syncLoading", false);
        tryCompare(tab, "providersLoading", false);
        tryCompare(tab, "reviewsLoading", false);
        compare(tab.syncStatus.totalTracks, 100);
        compare(tab.providers.length, 2);
        tryCompare(tab, "genresCount", 2);
        verify(tab.triggerSyncButton.visible);
        verify(tab.triggerGenreSyncButton.visible);
        compare(tab.syncStatus.coverageText, "80.0% coverage");

        tab.triggerSync();
        tryVerify(() => tab.actionNotice.indexOf("2 metadata sync jobs") >= 0);
        const syncCall = lastCall(api, "POST", "/api/admin/metadata/trigger-sync");
        compare(Object.keys(syncCall.body).length, 0);
        tab.triggerGenreSync();
        tryVerify(() => tab.actionNotice.indexOf("5 genre sync jobs") >= 0);
        const genreCall = lastCall(api, "POST", "/api/admin/metadata/trigger-sync");
        compare(genreCall.body.source, "genres");

        tab.toggleProvider("musicbrainz", false);
        tryVerify(() => tab.providers[0].enabled === false);
        const patchCall = lastCall(api, "PATCH", "/api/admin/metadata/providers/musicbrainz");
        compare(patchCall.body.enabled, false);

        const adminPage = createPage(api, createAuth(false));
        const adminTab = openMetadata(adminPage);
        verify(adminTab.triggerSyncButton.visible === false);
        verify(adminTab.triggerGenreSyncButton.visible === false);
    }

    function test_metadata_error_states_and_retry() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createAuth(true);
        let failing = true;
        api.handler = function(method, path) {
            if (method === "GET" && path === "/api/admin/metadata/sync-status") {
                if (failing) return fail(500, "Sync down");
                return ok({ data: { lastSyncAt: null, totalTracks: 1, syncedTracks: 1, pendingTracks: 0,
                    failedTracks: 0, sources: [] } });
            }
            if (method === "GET" && path === "/api/admin/metadata/providers") {
                if (failing) return fail(500, "Providers down");
                return ok({ data: [] });
            }
            if (method === "GET" && path === "/api/genres/") return ok({ data: [] });
            if (method === "GET" && path === "/api/admin/metadata/match/reviews") {
                if (failing) return fail(500, "Reviews down");
                return ok({ data: { items: [], next_cursor: null, has_next_page: false, per_page: 50 } });
            }
            if (method === "GET" && path === "/api/admin/video-matches/reviews") {
                return ok({ data: { items: [], nextCursor: null, hasNextPage: false, perPage: 50, pausedProviders: [] } });
            }
            if (method === "GET" && path === "/api/libraries") return ok({ data: [] });
            return fail(404, "Unhandled " + method + " " + path);
        };
        const page = createPage(api, auth);
        const tab = openMetadata(page);
        tryCompare(tab, "syncLoading", false);
        tryCompare(tab, "providersLoading", false);
        tryCompare(tab, "reviewsLoading", false);
        compare(tab.syncError, "Sync down");
        compare(tab.providersError, "Providers down");
        compare(tab.reviewsError, "Reviews down");
        failing = false;
        tab.loadSyncStatus();
        tab.loadProviders();
        tab.reloadReviews();
        tryCompare(tab, "syncLoading", false);
        tryCompare(tab, "providersLoading", false);
        tryCompare(tab, "reviewsLoading", false);
        compare(tab.syncError, "");
        compare(tab.providersError, "");
        compare(tab.reviewsError, "");
        compare(tab.syncStatus.totalTracks, 1);
    }

    function test_album_review_musicbrainz_candidates_comparison_apply_and_stale() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createAuth(true);
        let applyShouldFail = false;
        let comparisonShouldFail = true;
        const reviews = [{ albumPublicId: "album-1", title: "Gold", reason: "low_score",
            checkedAt: "2026-12-18T10:00:00Z", bestScore: 72 }];
        api.handler = function(method, path, body, query) {
            if (method === "GET" && path === "/api/admin/metadata/sync-status") {
                return ok({ data: { lastSyncAt: null, totalTracks: 0, syncedTracks: 0, pendingTracks: 0,
                    failedTracks: 0, sources: [] } });
            }
            if (method === "GET" && path === "/api/admin/metadata/providers") return ok({ data: [] });
            if (method === "GET" && path === "/api/genres/") return ok({ data: [] });
            if (method === "GET" && path === "/api/admin/metadata/match/reviews") {
                return ok({ data: { items: reviews, next_cursor: "cursor-2", has_next_page: true, per_page: 50 } });
            }
            if (method === "GET" && path === "/api/admin/metadata/match/album/album-1/candidates") {
                return matchCandidatesResponse();
            }
            if (method === "GET" && path === "/api/admin/metadata/match/album/album-1/comparison") {
                if (comparisonShouldFail) return fail(503, "MusicBrainz is unavailable");
                return matchComparisonResponse();
            }
            if (method === "POST" && path === "/api/admin/metadata/match/album/album-1/apply") {
                if (applyShouldFail) return fail(409, "Conflict", "match_stale");
                return ok({ data: { type: "album", publicId: "album-1", candidateId: "rel-1",
                    fields: ["year", "mbid"], creditsChanged: false, songsChanged: 0,
                    mergedArtists: [], removedArtists: [] } });
            }
            if (method === "GET" && path === "/api/admin/video-matches/reviews") {
                return ok({ data: { items: [], nextCursor: null, hasNextPage: false, perPage: 50, pausedProviders: [] } });
            }
            if (method === "GET" && path === "/api/libraries") return ok({ data: [] });
            return fail(404, "Unhandled " + method + " " + path);
        };
        const page = createPage(api, auth);
        const tab = openMetadata(page);
        tryCompare(tab, "reviewsLoading", false);
        compare(tab.reviews.length, 1);
        compare(tab.reviewsHasNext, true);
        compare(tab.reviews[0].detailText, "Best score too low · Score 72");
        tab.loadMoreReviewsButton.activate();
        tryVerify(() => (lastCall(api, "GET", "/api/admin/metadata/match/reviews").query.cursor || "") === "cursor-2");

        tab.openAlbumMatch(tab.reviews[0]);
        wait(0);
        const dialog = tab.musicBrainzMatchDialog;
        verify(dialog.opened);
        tryCompare(dialog, "candidatesLoading", false);
        compare(dialog.candidateEntries.length, 1);
        compare(dialog.candidateEntries[0].text, "Gold");
        verify(dialog.candidateEntries[0].details.indexOf("ABBA") >= 0);
        verify(dialog.candidateEntries[0].details.indexOf("CD") >= 0);

        // Edited search passes title and artist query parameters.
        dialog.searchTitle = "Gold ABBA";
        dialog.searchArtist = "";
        const searchPath = "/api/admin/metadata/match/album/album-1/candidates";
        dialog.search();
        tryVerify(() => lastCall(api, "GET", searchPath).query.title !== undefined);
        const searchCall = lastCall(api, "GET", searchPath);
        compare(searchCall.query.title, "Gold ABBA");
        compare(searchCall.query.artist, "");

        dialog.pickCandidate("rel-1");
        const retry = findChild(dialog.contentItem, "mbRetryComparisonButton");
        tryVerify(() => retry.visible);
        comparisonShouldFail = false;
        retry.activate();
        tryCompare(dialog, "compared", true);
        const rows = findChild(dialog.contentItem, "mbComparisonList").entries.filter(entry => entry.kind === "change");
        compare(rows.map(row => row.key), ["title", "year", "mbid", "credits"]);
        compare(dialog.ticks["year"], true);

        // Stale apply keeps the dialog open and names the reload action.
        applyShouldFail = true;
        dialog.applyMatch();
        tryCompare(dialog, "applying", false);
        verify(dialog.applyError.indexOf("changed since you opened the comparison") >= 0);
        verify(dialog.comparisonStale);
        verify(dialog.opened);

        applyShouldFail = false;
        dialog.loadComparison();
        tryCompare(dialog, "comparisonLoading", false);
        verify(!dialog.comparisonStale);
        compare(dialog.ticks["year"], true);
        dialog.applyMatch();
        tryCompare(dialog, "opened", false);
        const applyCall = lastCall(api, "POST", "/api/admin/metadata/match/album/album-1/apply");
        compare(applyCall.body.candidate, "rel-1");
        compare(applyCall.body.fields.length, 2);
        compare(applyCall.body.fields[0].key, "year");
        compare(applyCall.body.fields[1].key, "mbid");
        compare(applyCall.body.credits.length, 0);
        compare(applyCall.body.artistActions.length, 0);
    }

    function test_video_match_review_filters_and_dialog_search_ordering_files() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createAuth(true);
        const review = {
            kind: "series", publicId: "series-1", ownerKind: "series", ownerPublicId: "series-1",
            title: "The Show", path: null, libraryPublicId: "lib-tv", libraryName: "TV",
            reason: "no_candidates", checkedAt: "2026-12-18T10:00:00Z", bestScore: null
        };
        api.handler = function(method, path, body, query) {
            if (method === "GET" && path === "/api/admin/metadata/sync-status") {
                return ok({ data: { lastSyncAt: null, totalTracks: 0, syncedTracks: 0, pendingTracks: 0,
                    failedTracks: 0, sources: [] } });
            }
            if (method === "GET" && path === "/api/admin/metadata/providers") return ok({ data: [] });
            if (method === "GET" && path === "/api/genres/") return ok({ data: [] });
            if (method === "GET" && path === "/api/admin/metadata/match/reviews") {
                return ok({ data: { items: [], next_cursor: null, has_next_page: false, per_page: 50 } });
            }
            if (method === "GET" && path === "/api/libraries") {
                return ok({ data: [{ publicId: "lib-tv", name: "TV", type: "tv_show", slug: "tv", sortOrder: 1 }] });
            }
            if (method === "GET" && path === "/api/admin/video-matches/reviews") {
                return ok({ data: { items: [review], nextCursor: null, hasNextPage: false, perPage: 50,
                    pausedProviders: [{ provider: "tvdb", retryAt: "2026-12-19T12:00:00Z", failureKind: "unavailable" }] } });
            }
            if (method === "GET" && path === "/api/admin/video-matches/series/series-1/candidates") {
                if (query.view === "search") {
                    return ok({ data: { kind: "series", publicId: "series-1", providers: [
                        { provider: "tvdb", problem: null, candidates: [
                            { id: "tv-1", title: "The Show", year: 2020, externalIds: { tvdb: "tv-1" } }
                        ] },
                        { provider: "tmdb", problem: "not_configured", candidates: [] }
                    ] } });
                }
                if (query.view === "choices" && query.collection === "orderings") {
                    return ok({ data: { kind: "series", publicId: "series-1", view: "choices", collection: "orderings",
                        provider: "tvdb", currentOrdering: "aired", orderingProblem: null,
                        orderings: [{ id: "aired", label: "Aired", kind: "aired" },
                            { id: "dvd", label: "DVD order", kind: "dvd" }],
                        episodes: null, files: null } });
                }
                if (query.view === "choices" && query.collection === "files") {
                    return ok({ data: { kind: "series", publicId: "series-1", view: "choices", collection: "files",
                        provider: "tvdb", currentOrdering: "aired", orderingProblem: null, orderings: [],
                        episodes: null, files: {
                            items: [{ publicId: "file-1", path: "The Show/S01E01.mkv", assigned: false,
                                episodePublicIds: [], extraKind: null }],
                            total: 1, page: 1, perPage: 50, hasNextPage: false
                        } } });
                }
                if (query.view === "choices" && query.collection === "episodes") {
                    return ok({ data: { kind: "series", publicId: "series-1", view: "choices", collection: "episodes",
                        provider: "tvdb", currentOrdering: "aired", orderingProblem: null, orderings: [],
                        episodes: {
                            items: [{ publicId: "ep-1", seasonNumber: 1, episodeNumber: 1, title: "Pilot",
                                absoluteNumber: 1, airDate: null }],
                            total: 1, page: 1, perPage: 50, hasNextPage: false
                        }, files: null } });
                }
            }
            if (method === "POST" && path === "/api/admin/video-matches/series/series-1/apply") {
                return ok({ data: { kind: "series", publicId: "series-1", provider: body.provider,
                    providerId: body.candidateId, ordering: "aired" } });
            }
            if (method === "PUT" && path === "/api/admin/video-matches/series/series-1/ordering") {
                return ok({ data: { publicId: "series-1", ordering: body.ordering } });
            }
            if (method === "PUT" && path === "/api/admin/video-matches/files/file-1/assignment") {
                return ok({ data: { publicId: "file-1", episodes: body.episodePublicIds || [],
                    extraKind: body.extraKind !== undefined ? body.extraKind : null } });
            }
            return fail(404, "Unhandled " + method + " " + path);
        };
        const page = createPage(api, auth);
        const tab = openMetadata(page);
        const section = tab.videoMatchSection;
        tryCompare(section, "loading", false);
        compare(section.reviews.length, 1);
        compare(section.pausedProviders.length, 1);
        compare(section.reviews[0].kindLabel, "Series");
        const reasons = Array.from(section.reasonCombo.options);
        compare(reasons.find(reason => reason.value === "login_failed").label, "Provider login failed");
        compare(Array.from(section.libraryCombo.options, library => library.value), ["", "lib-tv"]);

        const query = () => lastCall(api, "GET", "/api/admin/video-matches/reviews").query;
        section.setKind("series");
        tryVerify(() => query().kind === "series");
        section.setReason("low_score");
        tryVerify(() => query().reason === "low_score");
        section.setLibrary("lib-tv");
        tryVerify(() => query().library === "lib-tv");
        tryVerify(() => section.reviews.length === 1);

        section.openReview(section.reviews[0]);
        wait(0);
        const dialog = section.videoMatchDialog;
        verify(dialog.opened);
        compare(dialog.step, "search");
        dialog.query = "The Show";
        dialog.searchCandidates();
        tryVerify(() => dialog.candidates !== null);
        const searchCall = lastCall(api, "GET", "/api/admin/video-matches/series/series-1/candidates");
        compare(searchCall.query.view, "search");
        compare(searchCall.query.q, "The Show");
        compare(dialog.candidates.providers.length, 2);
        compare(dialog.candidates.providers.map(provider => provider.problem), [null, "This provider has no configured key."]);

        dialog.applyCandidate("tvdb", "tv-1");
        tryCompare(dialog, "applyBusy", false);
        const applyCall = lastCall(api, "POST", "/api/admin/video-matches/series/series-1/apply");
        compare(applyCall.body.provider, "tvdb");
        compare(applyCall.body.candidateId, "tv-1");
        compare(dialog.step, "ordering");
        tryCompare(dialog, "orderingLoading", false);
        compare(dialog.orderedSelection, "aired");
        dialog.orderedSelection = "dvd";
        dialog.saveOrdering();
        tryCompare(dialog, "orderingBusy", false);
        compare(lastCall(api, "PUT", "/api/admin/video-matches/series/series-1/ordering").body.ordering, "dvd");
        compare(dialog.notice, "Ordering saved.");

        dialog.changeStep("files");
        tryVerify(() => dialog.fileChoices !== null);
        compare(dialog.filesLoading, false);
        compare(dialog.fileChoices.files.items.length, 1);
        const file = dialog.fileChoices.files.items[0];
        dialog.selectFile(file);
        compare(dialog.assignmentKind, "episodes");
        tryCompare(dialog, "episodesShown", true);
        compare(dialog.episodeChoices.episodes.items.length, 1);
        verify(!dialog.episodeSelected("ep-1"));
        dialog.toggleEpisode("ep-1", true);
        verify(dialog.episodeSelected("ep-1"));
        dialog.saveAssignment();
        tryCompare(dialog, "assignmentBusy", false);
        const assignmentCall = lastCall(api, "PUT", "/api/admin/video-matches/files/file-1/assignment");
        compare(assignmentCall.body.episodePublicIds.length, 1);
        compare(assignmentCall.body.episodePublicIds[0], "ep-1");
        compare(dialog.notice, "File assignment saved.");
        verify(dialog.selectedFile === null);

        // Extra-kind assignment.
        dialog.selectFile(file);
        dialog.assignmentKind = "trailer";
        dialog.saveAssignment();
        tryCompare(dialog, "assignmentBusy", false);
        const extraCall = lastCall(api, "PUT", "/api/admin/video-matches/files/file-1/assignment");
        compare(extraCall.body.extraKind, "trailer");
    }
}
