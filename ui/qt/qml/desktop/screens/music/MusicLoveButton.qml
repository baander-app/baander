import QtQuick
import Baander.Desktop.Components

/** Adds an album, artist or song to the member's favorites or removes it. Off until the server has told which. */
DesktopButton {
    id: root
    property var client: null
    /** `album`, `artist` or `song`. */
    property string kind: "song"
    property string publicId: ""

    readonly property var item: stateRead.value
    readonly property bool known: root.item !== null && typeof root.item.favorite === "boolean"
    readonly property bool loved: root.known && root.item.favorite

    text: root.loved ? "Unfavorite" : "Favorite"
    iconName: "star"
    size: "sm"
    variant: root.loved ? "primary" : "outline"
    enabled: root.known && !actions.busy
    onClicked: root.toggle()

    function toggle() {
        actions.call("favorites.set", { kind: root.kind, publicId: root.publicId, favorite: !root.loved }, answer => {
            if (answer.ok) DesktopToasts.success(answer.value.message);
            else DesktopToasts.error(answer.error);
        });
    }

    ClientRead {
        id: stateRead
        client: root.client
        name: root.publicId.length > 0 ? "favorites.state" : ""
        parameters: ({ kind: root.kind, publicId: root.publicId })
    }

    ClientActions {
        id: actions
        client: root.client
    }
}
