import QtQuick

/** Cover card of an album, artist or song: a click selects it, a double click plays it and its title opens its page. */
MusicCoverCard {
    id: root
    /** `album`, `artist` or `song`. */
    property string kind: "album"
    property var item: ({})
    /** Names the card to `DesktopPageScrollArea`. */
    property string positionKey: facts.publicId

    width: 168
    height: implicitHeight
    contextKind: root.kind
    contextItem: root.item
    selectKind: root.kind
    title: facts.title
    subtitle: facts.subtitle
    artworkSource: facts.artworkUrl
    iconName: facts.iconName
    onActivated: facts.open()

    MusicCatalogItem {
        id: facts
        kind: root.kind
        item: root.item
        router: root.router
    }
}
