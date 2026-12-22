import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Movies home: discovery (featured, recently added, genres, franchises), continue watching and
 * up next rows, recent movie history and the member's personal collections.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "movies.home"
    property string title: "Movies"

    readonly property alias loading: discoveryRead.loading
    readonly property alias errorMessage: discoveryRead.errorMessage
    readonly property var discovery: discoveryRead.value || ({})
    readonly property alias collectionsLoading: collectionsRead.loading
    readonly property alias collectionsError: collectionsRead.errorMessage
    readonly property alias collections: collectionsRead.rows
    readonly property alias recentLoading: recentRead.loading
    readonly property alias recentError: recentRead.errorMessage
    readonly property alias recentlyWatched: recentRead.rows

    readonly property var featured: root.discovery.featured || null
    readonly property var recentlyAdded: root.discovery.recentlyAdded || []
    readonly property var genres: root.discovery.genres || []
    readonly property var franchises: root.discovery.franchises || []
    readonly property bool discoveryEmpty: !root.loading && root.errorMessage.length === 0
        && root.recentlyAdded.length === 0

    readonly property alias stateView: stateViewItem
    readonly property alias featuredCard: featuredCardItem
    readonly property alias continueRow: continueRowItem
    readonly property alias upNextRow: upNextRowItem
    readonly property alias recentlyAddedRepeater: recentlyAddedRepeaterItem
    readonly property alias recentRepeater: recentRepeaterItem
    readonly property alias genreRepeater: genreRepeaterItem
    readonly property alias franchiseRepeater: franchiseRepeaterItem
    readonly property alias collectionRepeater: collectionRepeaterItem
    readonly property alias addDialog: addDialogItem

    focus: false
    activeFocusOnTab: true
    anchors.fill: parent

    function param(name) {
        if (!root.params || root.params[name] === undefined) return "";
        return String(root.params[name]);
    }

    function focusInitial() { root.forceActiveFocus(); }

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

    function navigate(path) {
        if (root.router && typeof root.router.navigate === "function") root.router.navigate(path);
    }

    function reload() {
        discoveryRead.load();
        collectionsRead.load();
        recentRead.load();
        continueRowItem.load();
        upNextRowItem.load();
    }

    function load() { root.reload(); }

    Component.onCompleted: root.reload()

    DesktopLiveRead {
        id: discoveryRead
        api: root.api
        path: "/api/movies/discovery"
        failure: "Could not load the movie library. Try again."
        families: ["catalog"]
    }

    DesktopLiveRead {
        id: collectionsRead
        api: root.api
        path: "/api/movies/collections"
        query: ({ limit: 6 })
        failure: "Could not load your collections."
        families: ["catalog"]
    }

    DesktopLiveRead {
        id: recentRead
        api: root.api
        path: "/api/user/movies/recent"
        query: ({ limit: 6 })
        failure: "Could not load recently watched movies."
        families: ["activity"]
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !root.loading && !root.collectionsLoading && !root.recentLoading
            && !continueRowItem.loading && !upNextRowItem.loading

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 22

            Item {
                id: moviesHomeHeader
                width: parent.width
                readonly property real actionSpacing: 10
                readonly property real actionsNaturalWidth: moviesFavoritesLink.implicitWidth
                    + moviesRecentLink.implicitWidth + moviesBrowseLink.implicitWidth
                    + actionSpacing * 2
                readonly property bool inlineActions: width >= actionsNaturalWidth + 12 + moviesTitleText.implicitWidth + 12
                height: inlineActions ? Math.max(titleRow.height, actionsFlow.height)
                    : titleRow.height + 10 + actionsFlow.height

                RowLayout {
                    id: titleRow
                    width: moviesHomeHeader.inlineActions
                        ? Math.max(120, moviesHomeHeader.width - moviesHomeHeader.actionsNaturalWidth - 12)
                        : moviesHomeHeader.width
                    spacing: 10

                    DesktopText {
                        id: moviesTitleText
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: "Movies"
                        typeRole: DesktopTheme.text.hero
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }
                }

                Flow {
                    id: actionsFlow
                    x: moviesHomeHeader.inlineActions ? moviesHomeHeader.width - actionsFlow.width : 0
                    y: moviesHomeHeader.inlineActions ? 0 : titleRow.height + 10
                    width: moviesHomeHeader.inlineActions
                        ? moviesHomeHeader.actionsNaturalWidth : moviesHomeHeader.width
                    spacing: moviesHomeHeader.actionSpacing

                    DesktopButton {
                        id: moviesFavoritesLink
                        objectName: "moviesFavoritesLink"
                        text: "Favorites"
                        iconName: "favorites"
                        variant: "ghost"
                        size: "sm"
                        onClicked: root.navigate("/movies/favorites")
                    }

                    DesktopButton {
                        id: moviesRecentLink
                        objectName: "moviesRecentLink"
                        text: "Recently Watched"
                        iconName: "clock"
                        variant: "ghost"
                        size: "sm"
                        onClicked: root.navigate("/movies/recent")
                    }

                    DesktopButton {
                        id: moviesBrowseLink
                        objectName: "moviesBrowseLink"
                        text: "Browse all movies"
                        iconName: "browse"
                        variant: "secondary"
                        size: "sm"
                        onClicked: root.navigate("/movies/browse")
                    }
                }
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.discoveryEmpty
                emptyTitle: "Your movie library is empty."
                emptyDescription: "Movies will appear here after a library scan."
                loadingText: "Loading movies…"
                onRetryRequested: root.reload()
            }

            Rectangle {
                id: featuredCardItem
                objectName: "moviesFeaturedCard"
                visible: root.featured !== null && !root.loading && root.errorMessage.length === 0
                width: parent.width
                height: stacked ? featuredArtwork.height + featuredCopy.implicitHeight + 48
                                : Math.max(300, featuredCopy.implicitHeight + 48)
                radius: DesktopTheme.radius.lg
                color: DesktopTheme.color.card
                border.color: DesktopTheme.color.border
                border.width: 1
                clip: true

                /** The artwork stands above the copy where both side by side leave too little width. */
                readonly property bool stacked: width < 700

                MouseArea {
                    anchors.fill: parent
                    acceptedButtons: Qt.RightButton
                    onPressed: function(mouse) { featuredMenu.openAt(featuredCardItem, mouse.x, mouse.y); }
                }

                DesktopArtwork {
                    id: featuredArtwork
                    width: featuredCardItem.stacked ? parent.width : Math.min(parent.width * 0.55, parent.height * 1.4)
                    height: featuredCardItem.stacked ? 200 : parent.height
                    source: root.featured && (root.featured.backdropUrl || root.featured.posterUrl)
                        ? String(root.featured.backdropUrl || root.featured.posterUrl) : ""
                    iconName: "movies"
                    iconSize: 36
                }

                Column {
                    id: featuredCopy
                    x: (featuredCardItem.stacked ? 0 : featuredArtwork.width) + 24
                    y: featuredCardItem.stacked ? featuredArtwork.height + 24 : (parent.height - height) / 2
                    width: Math.max(0, parent.width - x - 24)
                    spacing: 10

                    DesktopText {
                        width: parent.width
                        text: root.featured && root.featured.title ? String(root.featured.title) : "Featured movie"
                        typeRole: DesktopTheme.text.title
                        color: DesktopTheme.color.foreground
                        fit: "wrap"
                        maxLines: 3
                    }

                    DesktopText {
                        width: parent.width
                        visible: text.length > 0
                        text: root.featuredMeta(root.featured)
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        elide: Text.ElideRight
                    }

                    DesktopText {
                        width: parent.width
                        visible: text.length > 0
                        text: root.featured
                            ? String(root.featured.overview || root.featured.summary || "") : ""
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        fit: "wrap"
                        maxLines: 4
                    }

                    Flow {
                        width: parent.width
                        spacing: 8

                        DesktopButton {
                            objectName: "moviesFeaturedView"
                            text: "View movie"
                            variant: "primary"
                            size: "sm"
                            onClicked: featuredMenu.openDetails()
                        }

                        DesktopButton {
                            objectName: "moviesFeaturedPlay"
                            text: featuredMenu.resumable ? "Resume" : "Play"
                            iconName: "play"
                            variant: "secondary"
                            size: "sm"
                            enabled: featuredMenu.playable
                            onClicked: featuredMenu.play()
                        }

                        DesktopIconButton {
                            id: featuredMenuButton
                            objectName: "moviesFeaturedMore"
                            iconName: "more"
                            tooltip: "Options for " + featuredMenu.title
                            size: "iconSm"
                            variant: "ghost"
                            enabled: !featuredMenu.busy
                            onClicked: featuredMenu.openAt(featuredMenuButton, 0, featuredMenuButton.height + 4)
                        }
                    }
                }

                DesktopVideoMenu {
                    id: featuredMenu
                    objectName: "moviesFeaturedMenu"
                    api: root.api
                    controller: root.controller
                    router: root.router
                    auth: root.auth
                    item: root.featured
                    onChanged: discoveryRead.refresh()
                    onAddToCollectionRequested: function(movie) { root.addToCollection(movie); }
                }
            }

            DesktopViewingRow {
                id: continueRowItem
                width: parent.width
                kind: "movie"
                api: root.api
                controller: root.controller
                auth: root.auth
                router: root.router
                onAddToCollectionRequested: function(movie) { root.addToCollection(movie); }
            }

            DesktopViewingRow {
                id: upNextRowItem
                width: parent.width
                upNext: true
                // The movie library lists episodes only when there are some to go on with.
                visible: items.length > 0 || failed
                api: root.api
                controller: root.controller
                auth: root.auth
                router: root.router
            }

            Column {
                width: parent.width
                spacing: 10
                visible: root.recentlyAdded.length > 0 || root.loading || root.errorMessage.length > 0

                RowLayout {
                    width: parent.width
                    spacing: 8

                    DesktopText {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: "Recently Added"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    DesktopButton {
                        Layout.alignment: Qt.AlignVCenter
                        text: "View all"
                        variant: "link"
                        size: "sm"
                        onClicked: root.navigate("/movies/browse?sort=added_desc")
                    }
                }

                Flow {
                    width: parent.width
                    spacing: 16
                    visible: !root.loading && root.errorMessage.length === 0

                    Repeater {
                        id: recentlyAddedRepeaterItem
                        model: DesktopRowModel { items: root.recentlyAdded }
                        delegate: DesktopMovieCard {
                            movie: JSON.parse(model.json)
                            api: root.api
                            controller: root.controller
                            router: root.router
                            auth: root.auth
                            positionKey: "recentlyAdded:" + movieId
                            onChanged: discoveryRead.refresh()
                            onAddToCollectionRequested: function(movie) { root.addToCollection(movie); }
                        }
                    }
                }
            }

            Column {
                width: parent.width
                spacing: 10
                visible: root.recentlyWatched.length > 0 || root.recentLoading
                    || root.recentError.length > 0

                RowLayout {
                    width: parent.width
                    spacing: 8

                    DesktopText {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: "Recently Watched"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    DesktopButton {
                        Layout.alignment: Qt.AlignVCenter
                        text: "View history"
                        variant: "link"
                        size: "sm"
                        onClicked: root.navigate("/movies/recent")
                    }
                }

                Row {
                    spacing: 8
                    visible: root.recentLoading

                    DesktopSpinner { width: 18; height: 18; running: root.recentLoading }
                    DesktopText {
                        anchors.verticalCenter: parent.verticalCenter
                        text: "Loading recently watched…"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                }

                RowLayout {
                    width: parent.width
                    spacing: 8
                    visible: root.recentError.length > 0

                    DesktopText {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: root.recentError
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        Layout.alignment: Qt.AlignVCenter
                        text: "Retry Recently Watched"
                        size: "sm"
                        variant: "ghost"
                        onClicked: recentRead.load()
                    }
                }

                Flow {
                    width: parent.width
                    spacing: 16

                    Repeater {
                        id: recentRepeaterItem
                        model: DesktopRowModel { items: root.recentlyWatched }
                        delegate: DesktopMovieCard {
                            movie: JSON.parse(model.json)
                            api: root.api
                            controller: root.controller
                            router: root.router
                            auth: root.auth
                            positionKey: "recentlyWatched:" + movieId
                            onChanged: recentRead.refresh()
                            onAddToCollectionRequested: function(movie) { root.addToCollection(movie); }
                        }
                    }
                }
            }

            Column {
                width: parent.width
                spacing: 10
                visible: root.genres.length > 0

                RowLayout {
                    width: parent.width
                    spacing: 8

                    DesktopText {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: "Explore genres"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    DesktopButton {
                        Layout.alignment: Qt.AlignVCenter
                        text: "All genres"
                        variant: "link"
                        size: "sm"
                        onClicked: root.navigate("/movies/genres")
                    }
                }

                Flow {
                    width: parent.width
                    spacing: 10

                    Repeater {
                        id: genreRepeaterItem
                        model: DesktopRowModel { items: root.genres; keyField: "slug" }
                        delegate: DesktopButton {
                            readonly property var genre: JSON.parse(model.json)
                            readonly property string positionKey: "genre:" + genre.slug
                            text: genre.name + (genre.count !== undefined ? " (" + genre.count + ")" : "")
                            variant: "secondary"
                            size: "sm"
                            onClicked: root.navigate("/movies/browse?genre=" + root.encode(genre.slug))
                        }
                    }
                }
            }

            Column {
                width: parent.width
                spacing: 10
                visible: root.franchises.length > 0

                RowLayout {
                    width: parent.width
                    spacing: 8

                    DesktopText {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: "Franchises"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    DesktopButton {
                        Layout.alignment: Qt.AlignVCenter
                        text: "All collections"
                        variant: "link"
                        size: "sm"
                        onClicked: root.navigate("/movies/collections")
                    }
                }

                Flow {
                    width: parent.width
                    spacing: 12

                    Repeater {
                        id: franchiseRepeaterItem
                        model: DesktopRowModel { items: root.franchises; keyField: "collectionId" }
                        delegate: DesktopMovieGroupTile {
                            width: 230
                            group: JSON.parse(model.json)
                            positionKey: "franchise:" + group.collectionId
                            onActivated: root.navigate("/movies/franchises/" + root.encode(group.collectionId))
                        }
                    }
                }
            }

            Column {
                width: parent.width
                spacing: 10
                visible: root.collections.length > 0 || root.collectionsLoading
                    || root.collectionsError.length > 0

                RowLayout {
                    width: parent.width
                    spacing: 8

                    DesktopText {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: "Your collections"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    DesktopButton {
                        Layout.alignment: Qt.AlignVCenter
                        text: "All collections"
                        variant: "link"
                        size: "sm"
                        onClicked: root.navigate("/movies/collections")
                    }
                }

                Row {
                    spacing: 8
                    visible: root.collectionsLoading

                    DesktopSpinner { width: 18; height: 18; running: root.collectionsLoading }
                    DesktopText {
                        anchors.verticalCenter: parent.verticalCenter
                        text: "Loading collections…"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                }

                RowLayout {
                    width: parent.width
                    spacing: 8
                    visible: root.collectionsError.length > 0

                    DesktopText {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: root.collectionsError
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        Layout.alignment: Qt.AlignVCenter
                        text: "Retry collections"
                        size: "sm"
                        variant: "ghost"
                        onClicked: collectionsRead.load()
                    }
                }

                Flow {
                    width: parent.width
                    spacing: 12

                    Repeater {
                        id: collectionRepeaterItem
                        model: DesktopRowModel { items: root.collections }
                        delegate: DesktopMovieGroupTile {
                            width: 230
                            group: JSON.parse(model.json)
                            iconName: "playlists"
                            positionKey: "collection:" + group.publicId
                            onActivated: root.navigate("/movies/collections/" + root.encode(group.publicId))
                        }
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    DesktopAddToCollectionDialog {
        id: addDialogItem
        api: root.api
        onCreateCollectionRequested: root.navigate("/movies/collections")
    }

    function featuredMeta(movie) {
        if (!movie) return "";
        const parts = [];
        if (movie.year !== undefined && movie.year !== null) parts.push(String(movie.year));
        if (movie.runtime !== undefined && movie.runtime !== null) parts.push(String(movie.runtime) + " min");
        if (typeof movie.rating === "number") parts.push(movie.rating.toFixed(1) + " rating");
        return parts.join(" · ");
    }

    function addToCollection(movie) { addDialogItem.openFor(movie.publicId, movie.title); }
}
