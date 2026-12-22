import QtQuick
import Baander.Desktop.Components

/** Adds an album, artist or song to the member's favorites or removes it. Off until the server has told which. */
DesktopButton {
    id: root
    property var api: null
    /** `album`, `artist` or `song`. */
    property string kind: "song"
    property string publicId: ""

    readonly property bool known: stateRead.value !== null && stateRead.value[root.publicId] !== undefined
    readonly property bool loved: root.known && stateRead.value[root.publicId] === true

    text: root.loved ? "Unfavorite" : "Favorite"
    iconName: "star"
    size: "sm"
    variant: root.loved ? "primary" : "outline"
    enabled: root.known && !stateRead.held
    onClicked: root.toggle()
    onPublicIdChanged: stateRead.load()
    Component.onCompleted: stateRead.load()

    function toggle() {
        const loved = !root.loved;
        const publicId = root.publicId;
        const path = "/api/user/" + root.kind + "s/loved/" + encodeURIComponent(publicId);
        const finish = function(response) {
            stateRead.held = false;
            if (!helper.ok(response)) {
                DesktopToasts.failure(response, "Could not update Favorites. Try again.");
                return;
            }
            DesktopToasts.success(loved ? "Added to Favorites." : "Removed from Favorites.");
            if (publicId === root.publicId) stateRead.show({ [publicId]: loved }, {});
        };
        stateRead.held = true;
        if (loved) helper.put(path, {}, finish);
        else helper.remove(path, finish);
    }

    MusicApi {
        id: helper
        api: root.api
    }

    DesktopLiveRead {
        id: stateRead
        api: root.api
        path: root.publicId.length > 0 ? "/api/user/" + root.kind + "s/loved/state" : ""
        query: ({ [root.kind + "Ids"]: root.publicId })
        families: ["activity"]
    }
}
