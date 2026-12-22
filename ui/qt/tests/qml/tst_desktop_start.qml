import QtQuick
import QtTest
import Baander.Desktop.Shell

TestCase {
    id: testCase
    name: "DesktopStart"
    when: windowShown
    width: 1280
    height: 900

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool authenticated: false
            property bool hasServerUrl: true
        }
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var probes: []
            function probeServer(callback) { probes = probes.concat([callback]); }
            function answer(data) {
                return { ok: false, status: 0, data: null, error: "No connection.", errorCode: "", errorReason: "",
                         retryAfterSeconds: 0, networkError: 1 };
            }
            function get(path, callback) { if (callback) callback(answer()); }
            function getWithQuery(path, query, callback) { if (callback) callback(answer()); }
        }
    }

    Component {
        id: fakeDownloadsComponent
        QtObject {
            property bool online: false
            property var account: ({})
            property var accounts: []
            property var downloads: []
            property string folder: "/home/member/Videos/Bånder"
            property double totalBytes: 0
            property double freeBytes: 0
            signal actionFailed(string message)
            function refresh() {}
        }
    }

    Component {
        id: fakeAuthScreenComponent
        Item {
            objectName: "fakeDesktopAuthScreen"
            signal downloadsRequested()
        }
    }

    Component {
        id: rootComponent
        DesktopRoot {
            anchors.fill: parent
            authComponent: fakeAuthScreenComponent
        }
    }

    function start(authProperties) {
        const window = testCase.Window.window.contentItem;
        return createTemporaryObject(rootComponent, window, {
            auth: createTemporaryObject(fakeAuthComponent, window, authProperties || {}),
            api: createTemporaryObject(fakeApiComponent, window)
        });
    }

    function downloadsOf(root) { return findChild(root, "desktopSignedOutDownloads").item; }

    function test_a_reachable_server_opens_the_usual_page_data() {
        return [{ tag: "signed out", authenticated: false }, { tag: "signed in", authenticated: true }];
    }

    function test_a_reachable_server_opens_the_usual_page(data) {
        const root = start({ authenticated: data.authenticated });
        const route = root.shell.router.route;
        compare(root.api.probes.length, 1);
        root.api.probes[0](true);
        compare(root.shell.router.route, route);
        verify(route !== "/downloads");
        compare(downloadsOf(root), null);
        compare(root.authLoader.visible, !data.authenticated);
    }

    function test_signed_in_an_unreachable_server_opens_the_downloads() {
        const root = start({ authenticated: true });
        root.api.probes[0](false);
        compare(root.shell.router.route, "/downloads");
        verify(!root.shell.router.canGoBack);
        compare(downloadsOf(root), null);
    }

    function test_signed_out_an_unreachable_server_opens_the_downloads_until_sign_in_is_chosen() {
        const root = start();
        verify(root.authLoader.visible);
        root.api.probes[0](false);
        const page = findChild(downloadsOf(root), "signedOutDownloadsPage");
        verify(page !== null && page.visible);
        verify(!root.authLoader.visible);

        const form = root.authLoader.item;
        page.signInRequested();
        tryVerify(() => downloadsOf(root) === null);
        verify(root.authLoader.visible);
        // What was typed into the form is still there.
        compare(root.authLoader.item, form);

        form.downloadsRequested();
        verify(downloadsOf(root) !== null);
        root.auth.authenticated = true;
        tryVerify(() => downloadsOf(root) === null);
        verify(root.shell.visible);
        verify(root.shell.router.route !== "/downloads");
        // Signing out leads to the sign-in, as after any session.
        root.auth.authenticated = false;
        verify(root.authLoader.visible);
        compare(downloadsOf(root), null);
        compare(root.api.probes.length, 1);
    }

    function test_signed_out_a_failed_action_is_still_reported() {
        const root = start();
        root.api.probes[0](false);
        const page = findChild(downloadsOf(root), "signedOutDownloadsPage");
        page.downloads = createTemporaryObject(fakeDownloadsComponent, testCase);
        page.downloads.actionFailed("Could not delete the file.");
        const toast = findChild(downloadsOf(root), "desktopToast");
        verify(toast !== null && toast.visible);
    }

    function test_without_a_server_there_is_nothing_to_probe() {
        const root = start({ hasServerUrl: false });
        compare(root.api.probes.length, 0);
        verify(root.authLoader.visible);
    }
}
