import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The songs of the library as a table that is sorted by its header and reads on near its end. */
FocusScope {
    id: root
    property var client: null
    property var controller: null
    property var router: null
    property var auth: null

    property string sortField: "title"
    property string sortOrder: "asc"

    readonly property alias read: songsRead
    readonly property alias sortCombo: sortCombo
    readonly property alias orderCombo: orderCombo
    readonly property alias header: header
    readonly property alias columns: columns
    readonly property alias list: list
    readonly property alias selection: selection

    readonly property int rowHeight: DesktopTheme.scaled(32)
    /** Fewer than ten rows are left below the shown ones. */
    readonly property bool wantsMore: !songsRead.complete && !songsRead.loading && !songsRead.loadingMore
        && songsRead.moreError.length === 0
        && list.contentY - list.originY + list.height > (songsRead.rows.length - 10) * root.rowHeight
    onWantsMoreChanged: if (root.wantsMore) Qt.callLater(root.readOn)

    function readOn() {
        if (root.wantsMore) songsRead.more();
    }

    function sortBy(field, order) {
        root.sortField = field;
        root.sortOrder = order;
        list.positionViewAtBeginning();
    }

    /** Ascending, then descending, then the order of the titles again. */
    function cycleSort(field) {
        if (root.sortField !== field) root.sortBy(field, "asc");
        else if (root.sortOrder === "asc") root.sortBy(field, "desc");
        else root.sortBy("title", "asc");
    }

    function playSong(index) {
        player.play({ kind: "songs", songs: songsRead.rows, index: index, sourceId: "songs", name: "Songs" });
    }

    MusicPlayer {
        id: player
        client: root.client
        controller: root.controller
    }

    DesktopViewMemory {
        id: views
        auth: root.auth
    }

    MusicListColumns {
        id: columns
        memory: views
        availableWidth: list.width - 16
    }

    MusicSongSelection {
        id: selection
        items: songsRead.rows
        client: root.client
        controller: root.controller
        auth: root.auth
        rowAt: index => {
            list.positionViewAtIndex(index, ListView.Contain);
            return list.itemAtIndex(index);
        }
    }

    ClientRead {
        id: songsRead
        client: root.client
        name: "library.songs"
        parameters: ({ sort: root.sortField, order: root.sortOrder })
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind) { if (kind === "song") songsRead.refresh(); }
    }

    Row {
        id: controls
        width: parent.width
        spacing: 8

        DesktopComboBox {
            id: sortCombo
            objectName: "musicBrowseListSort"
            accessibleName: "Sort by"
            width: 160
            options: columns.all.filter(column => column.sortField)
                .map(column => ({ label: column.label, value: column.sortField }))
            value: root.sortField
            onOptionSelected: value => root.sortBy(value, root.sortOrder)
        }

        DesktopComboBox {
            id: orderCombo
            objectName: "musicBrowseListOrder"
            accessibleName: "Order"
            width: 150
            options: [{ label: "Ascending", value: "asc" }, { label: "Descending", value: "desc" }]
            value: root.sortOrder
            onOptionSelected: value => root.sortBy(root.sortField, value)
        }

        DesktopText {
            objectName: "musicBrowseListCount"
            anchors.verticalCenter: parent.verticalCenter
            visible: !songsRead.loading && songsRead.total > 0
            text: songsRead.total + (songsRead.total === 1 ? " song" : " songs")
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }
    }

    MusicListHeader {
        id: header
        objectName: "musicBrowseListHeader"
        anchors.top: controls.bottom
        anchors.topMargin: 12
        width: parent.width
        layout: columns
        sortField: root.sortField
        sortDirection: root.sortOrder
        onSortRequested: field => root.cycleSort(field)
    }

    MusicReadState {
        id: stateView
        anchors.fill: list
        read: songsRead
        loadingText: "Loading songs…"
        emptyTitle: "No songs"
    }

    ListView {
        id: list
        objectName: "musicBrowseSongList"
        anchors.top: header.bottom
        anchors.bottom: parent.bottom
        anchors.bottomMargin: selectionBar.room
        width: parent.width
        visible: !stateView.visible
        focus: true
        clip: true
        boundsBehavior: Flickable.StopAtBounds
        Accessible.role: Accessible.List
        Accessible.name: "Songs"
        model: DesktopRowModel { items: songsRead.rows }
        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

        ArrowGroup {}
        FocusReveal { view: list }

        delegate: MusicListRow {
            id: row
            required property var model
            required property int index
            objectName: "musicBrowseSongRow-" + row.index
            width: ListView.view.width
            height: root.rowHeight
            song: JSON.parse(row.model.json)
            songIndex: row.index
            layout: columns
            selection: root.selection
            client: root.client
            controller: root.controller
            router: root.router
            auth: root.auth
            onActivated: root.playSong(row.index)
        }

        footer: MusicLoadMore {
            width: ListView.view.width
            topPadding: 8
            bottomPadding: 8
            automatic: true
            read: songsRead
        }
    }

    MusicSelectionBar {
        id: selectionBar
        selection: selection
        anchors.bottom: parent.bottom
        width: parent.width
    }
}
