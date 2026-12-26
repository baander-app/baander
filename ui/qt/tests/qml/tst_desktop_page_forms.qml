import QtQuick
import QtQuick.Controls.Basic
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

/** What Return, Escape and a click outside do in the forms of the pages, in popups and on the page itself. */
TestCase {
    id: testCase
    name: "DesktopPageForms"
    when: windowShown
    width: 1200
    height: 900

    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component {
        id: authComponent
        QtObject {
            property string publicId: "me"
            property bool isAdmin: true
            property bool authenticated: true
            property bool hasPassword: true
            property bool totpEnabled: false
            property string email: "me@baander.app"
        }
    }
    Component { id: storeComponent; QtObject { property var client: null } }

    Component { id: editPlaylist; MusicEditPlaylistDialog {} }
    Component { id: addToPlaylist; MusicAddToPlaylistDialog {} }
    Component { id: sharePlaylist; MusicShareDialog {} }
    Component { id: addSong; MusicPlaylistAddSongDialog {} }
    Component { id: addToCollection; DesktopAddToCollectionDialog {} }
    Component { id: appKey; SettingsAppKeyDialog {} }
    Component { id: password; SettingsPasswordDialog {} }
    Component { id: email; SettingsEmailDialog {} }
    Component { id: passkey; SettingsPasskeyDialog {} }
    Component { id: devices; SettingsDevicesSection { width: 600 } }
    Component { id: companions; SettingsCompanions { width: 600 } }
    Component { id: genres; MusicGenresPage {} }
    Component { id: playlists; MusicPlaylistsPage {} }
    Component { id: rooms; PartyRoomsPage {} }
    Component { id: collection; MoviesCollectionDetailPage {} }
    Component { id: equalizer; EqualizerPage { anchors.fill: parent } }
    Component { id: routerComponent
        QtObject {
            property string path: ""
            property var query: ({})
            property var navigations: []
            function navigate(target) { navigations = navigations.concat([target]); }
        }
    }

    readonly property Item window: testCase.Window.window.contentItem

    function create(component, properties) {
        return createTemporaryObject(component, testCase.window, properties);
    }

    function connect(routes) {
        const server = createTemporaryObject(serverComponent, testCase);
        server.routes = routes;
        const client = createTemporaryObject(clientComponent, testCase, { server: server });
        tryCompare(client, "current", true);
        return { server: server, client: client, auth: createTemporaryObject(authComponent, testCase) };
    }

    function part(parent, name) {
        const item = findChild(parent, name);
        verify(item, name);
        return item;
    }

    /** Each opens its popup and gives `{ popup, first, field }`: what has the focus then, and where Return sends the form. */
    readonly property var popups: ({
        "edit playlist": f => {
            const dialog = create(editPlaylist, { client: f.client });
            dialog.openFor({ publicId: "p1", name: "Kitchen", description: "" });
            return { popup: dialog, first: () => dialog.nameField.input, field: () => dialog.nameField };
        },
        "new playlist for a song": f => {
            const dialog = create(addToPlaylist, { client: f.client, auth: f.auth });
            dialog.openFor("song-1", "Blue");
            return { popup: dialog, first: () => dialog.searchField.input, field: () => dialog.newNameField };
        },
        "collaborator": f => {
            const dialog = create(sharePlaylist, { client: f.client, playlist: { publicId: "p1", ownerPublicId: "me", collaborators: [] } });
            dialog.open();
            return { popup: dialog, first: () => dialog.collaboratorField.input, field: () => dialog.collaboratorField };
        },
        "genre": f => {
            const page = create(genres, { client: f.client, auth: f.auth });
            page.openCreate();
            return { popup: page.createDialog, first: () => part(page.createDialog.contentItem, "musicCreateGenreName").input,
                     field: () => part(page.createDialog.contentItem, "musicCreateGenreName") };
        },
        "password": f => {
            const dialog = create(password, { client: f.client, auth: f.auth });
            dialog.openDialog();
            dialog.confirmPasswordField.text = "Typed-in-full-1";
            dialog.currentPasswordField.text = "before";
            return { popup: dialog, first: () => dialog.newPasswordField.input, field: () => dialog.newPasswordField, text: "Typed-in-full-1" };
        },
        "email": f => {
            const dialog = create(email, { client: f.client, auth: f.auth });
            dialog.openDialog();
            dialog.passwordField.text = "before";
            return { popup: dialog, first: () => dialog.emailField.input, field: () => dialog.emailField, text: "new@baander.app" };
        },
        "passkey": f => {
            const dialog = create(passkey, { client: f.client, auth: f.auth });
            dialog.openFor({ publicId: "key-1", name: "Phone" }, false);
            return { popup: dialog, first: () => dialog.passwordField.input, field: () => dialog.passwordField };
        },
        "app key": f => {
            const dialog = create(appKey, { client: f.client, auth: f.auth });
            dialog.openDialog();
            dialog.passwordField.text = "before";
            return { popup: dialog, first: () => dialog.nameField.input, field: () => dialog.nameField };
        },
        "device": f => {
            const section = create(devices, { store: createTemporaryObject(storeComponent, testCase, { client: f.client }) });
            tryVerify(() => section.devices.length === 1);
            section.requestRename(section.devices[0]);
            return { popup: section.renameDialog, first: () => section.renameField.input, field: () => section.renameField };
        }
    })

    function test_a_form_in_a_popup_data() { return Object.keys(testCase.popups).map(name => ({ tag: name })); }

    function test_a_form_in_a_popup(data) {
        const f = connect({
            "/api/devices": [{ publicId: "dev-1", deviceId: "a", name: "Living room", lastUsedAt: null }],
            "/api/user/signed-in-devices": [], "/api/genres/": [], "/api/playlists/": []
        });
        f.server.routes["POST /api/user/app-keys"] = f.server.refusal(422, "Wrong password.");
        const form = testCase.popups[data.tag](f);
        const popup = form.popup;
        tryCompare(popup, "opened", true);
        tryVerify(() => form.first().activeFocus, 5000, "opens in its first control");

        const field = form.field();
        field.focusInput();
        field.text = form.text || "Typed";
        mouseClick(testCase.window, 4, 4);
        wait(20);
        compare(popup.opened, true);
        compare(field.text, form.text || "Typed");

        const sent = () => f.server.requests.filter(request => request.method !== "GET").length;
        f.server.hold = true;
        field.focusInput();
        keyClick(Qt.Key_Return);
        tryVerify(() => sent() === 1);
        keyClick(Qt.Key_Return);
        keyClick(Qt.Key_Escape);
        wait(20);
        compare(sent(), 1);
        compare(popup.opened, true);
        f.server.release();
        tryVerify(() => !popup.opened || popup.closePolicy !== Popup.NoAutoClose);
        if (popup.opened) keyClick(Qt.Key_Escape);
        tryCompare(popup, "opened", false);
    }

    function test_a_search_for_a_song_keeps_its_words_on_a_click_outside() {
        const f = connect({ "/api/songs/": [] });
        const dialog = create(addSong, { client: f.client });
        dialog.openFor("p1");
        tryCompare(dialog.searchField.input, "activeFocus", true);
        dialog.searchField.text = "Blue";
        mouseClick(testCase.window, 4, 4);
        wait(20);
        compare(dialog.opened, true);
        keyClick(Qt.Key_Return);
        compare(dialog.searched, "Blue");
        keyClick(Qt.Key_Escape);
        tryCompare(dialog, "opened", false);
    }

    function test_the_collections_get_the_focus_once_they_are_read() {
        const f = connect({ "/api/movie-collections": [] });
        f.server.hold = true;
        const dialog = create(addToCollection, { client: f.client });
        dialog.openFor("movie-1", "Night Signal");
        tryCompare(dialog.closeButton, "activeFocus", true);
        f.server.release();
        tryCompare(dialog, "loading", false);
        tryVerify(() => dialog.closeButton.activeFocus === false);
        verify(DesktopKeys.holds(dialog.contentItem, testCase.Window.window.activeFocusItem));
    }

    // Forms on a page

    function openPlaylistForm(routes) {
        const f = connect(Object.assign({ "GET /api/playlists/": [] }, routes || {}));
        f.page = create(playlists, { client: f.client, auth: f.auth });
        tryVerify(() => f.page.state !== "loading");
        f.page.createButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(f.page.nameField.input, "activeFocus", true);
        return f;
    }

    function test_the_playlist_form_is_used_from_the_keyboard() {
        const f = openPlaylistForm({ "POST /api/playlists/": (query, body) => ({ publicId: "p1", name: body.name, ownerPublicId: "me" }) });
        const page = f.page;
        keyClick(Qt.Key_Escape);
        compare(page.showCreate, false);
        compare(page.createButton.activeFocus, true);

        keyClick(Qt.Key_Return);
        tryCompare(page.nameField.input, "activeFocus", true);
        for (const letter of "Kitchen") keyClick(letter);
        f.server.hold = true;
        keyClick(Qt.Key_Return);
        tryCompare(page, "createBusy", true);
        keyClick(Qt.Key_Return);
        keyClick(Qt.Key_Escape);
        compare(page.showCreate, true);
        f.server.release();
        tryCompare(page, "showCreate", false);
        compare(f.server.calls("POST", "/api/playlists/").length, 1);
        compare(f.server.last("POST", "/api/playlists/").body.name.toLowerCase(), "kitchen");
        tryCompare(page.createButton, "activeFocus", true);
    }

    function test_return_in_a_rule_creates_the_smart_playlist() {
        const f = openPlaylistForm({ "POST /api/playlists/": (query, body) => ({ publicId: "p1", name: body.name, ownerPublicId: "me", isSmart: true }) });
        const page = f.page;
        page.newName = "Seventies";
        page.isSmart = true;
        page.smartEditor.addRule();
        const value = part(page.smartEditor, "musicSmartValue-0");
        value.focusInput();
        value.text = "Jazz";
        keyClick(Qt.Key_Return);
        tryCompare(page, "showCreate", false);
        compare(f.server.last("POST", "/api/playlists/").body.smartRules[0].value, "Jazz");
        tryCompare(page.createButton, "activeFocus", true);
    }

    function test_a_rule_keeps_the_focus_when_it_changes() {
        const page = openPlaylistForm().page;
        page.isSmart = true;
        page.smartEditor.addRule();
        page.smartEditor.addRule();
        page.smartEditor.updateValue(0, "Jazz");
        const box = part(page.smartEditor, "musicSmartField-1");
        box.forceActiveFocus();
        page.smartEditor.updateField(1, "year");
        verify(box.activeFocus);
        compare(box.value, "year");
        page.smartEditor.removeRule(0);
        compare(page.smartEditor.rulesRepeater.count, 1);
        compare(part(page.smartEditor, "musicSmartField-0").value, "year");
        compare(part(page.smartEditor, "musicSmartValue-0").text, "");

        // The row also follows another rule in its place after a choice in its boxes.
        const field = part(page.smartEditor, "musicSmartField-0");
        const operator = part(page.smartEditor, "musicSmartOperator-0");
        field.selectIndex(field.indexOfValue("artist"));
        operator.selectIndex(operator.indexOfValue("not_equals"));
        compare(page.smartEditor.currentRules()[0], { field: "artist", operator: "not_equals", value: "" });
        page.smartEditor.emitEdited([{ field: "genre", operator: "equals", value: "Jazz" }]);
        compare(field.value, "genre");
        compare(operator.value, "equals");
    }

    function test_a_room_is_renamed_from_the_keyboard() {
        let name = "Friday";
        const f = connect({
            "GET /api/party/rooms": () => [{ publicId: "room-1", name: name, ownerName: "Me", owned: true }],
            "PATCH /api/party/rooms/room-1": (query, body) => {
                name = body.name;
                return { publicId: "room-1", name: name };
            }
        });
        const page = create(rooms, { client: f.client });
        tryCompare(page.roomsRepeater, "count", 1);
        const card = page.roomsRepeater.itemAt(0);
        card.renameButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(card.renameInput.input, "activeFocus", true);
        compare(card.renameInput.text, "Friday");
        keyClick(Qt.Key_Escape);
        compare(page.renamingRoomId, "");
        compare(card.renameButton.activeFocus, true);

        keyClick(Qt.Key_Return);
        card.renameInput.text = "Saturday";
        keyClick(Qt.Key_Return);
        tryCompare(page, "renamingRoomId", "");
        compare(f.server.last("PATCH", "/api/party/rooms/room-1").body.name, "Saturday");
        tryVerify(() => page.rooms[0].name === "Saturday");
        wait(20);
        compare(page.roomsRepeater.itemAt(0).renameButton.activeFocus, true);
    }

    function test_a_pairing_code_closes_on_escape() {
        const f = connect({ "/api/companions": [], "POST /api/companions/pairing-codes": { code: "ABCD-1234" } });
        const card = create(companions, { client: f.client });
        card.createCodeButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryVerify(() => card.closeCodeButton.activeFocus);
        keyClick(Qt.Key_Escape);
        compare(card.pairingCode, "");
        compare(card.createCodeButton.activeFocus, true);
    }

    function test_a_profile_form_closes_on_escape() {
        const f = connect({});
        const page = create(equalizer, { client: f.client });
        const opener = part(page, "equalizerNewProfileButton");
        opener.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(part(page, "equalizerNewProfileNameField").input, "activeFocus", true);
        keyClick(Qt.Key_Escape);
        compare(page.showCreateProfileForm, false);
        compare(opener.activeFocus, true);
    }

    function test_a_profile_closed_while_it_is_saved_still_gets_its_new_name() {
        const profile = { publicId: "eq-1", name: "Studio", icon: "custom", deviceId: null, payload: [], isDefault: false, sortOrder: 0, version: 1 };
        const f = connect({
            "GET /api/user/eq-profiles/": { profiles: [profile] },
            "PUT /api/user/eq-profiles/eq-1": (query, body) => Object.assign({}, profile, { name: body.name, version: 2 })
        });
        const page = create(equalizer, { client: f.client });
        tryVerify(() => page.model.profiles.length === 1);
        part(page, "equalizerProfileEdit-0").forceActiveFocus();
        keyClick(Qt.Key_Return);
        part(page, "equalizerEditProfileNameField").text = "Attic";
        f.server.hold = true;
        keyClick(Qt.Key_Return);
        tryCompare(page.model, "profilesBusy", true);
        keyClick(Qt.Key_Escape);
        compare(page.editingProfileId, "eq-1");
        page.closeEditProfile();
        f.server.release();
        tryCompare(page.model, "profilesBusy", false);
        compare(page.model.profiles[0].name, "Attic");
    }
}
