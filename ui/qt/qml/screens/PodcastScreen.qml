import QtQuick
import Baander.Theme
import Baander.Components
import Baander.Desktop.Components

/** A show: what it is and the order of its episodes at the left, and the episodes under their seasons at the right. A press plays one. */
FocusScope {
    id: root
    objectName: "podcastScreen"
    /** The names of the client core for the member who listens. */
    property var client: null
    property string publicId: ""
    /** The members of the client core's PlayingItem. */
    property var nowPlaying: ({})

    readonly property var show: read.value
    readonly property bool ready: root.show !== null
    readonly property bool oldestFirst: root.show?.choice?.oldestFirst === true
    /** The episodes, and before those of a season its name. */
    readonly property var entries: [].concat(...episodesRead.rows.map(season => [
        ...(season.label ? [{ key: "season " + season.key, label: season.label }] : []),
        ...season.episodes.map(episode => ({ key: episode.publicId, episode: episode }))
    ]))
    /** The row that has the focus, or had it last. */
    property int currentIndex: 0
    property string orderRefusal: ""

    readonly property alias list: list
    readonly property alias orderButton: orderButton
    readonly property alias stateView: stateView
    readonly property alias episodesState: episodesState
    readonly property alias about: about
    readonly property alias refusalText: refusalLabel

    signal playingRequested()

    /** Gives the focus to an episode, over the name of a season to the next one in the direction. */
    function focusEntry(index, step): bool {
        while (root.entries[index]?.label) index += step;
        if (index < 0 || index >= root.entries.length) return false;
        return list.focusRow(index);
    }

    function focusEpisodes(): bool {
        return root.focusEntry(Math.min(root.currentIndex, root.entries.length - 1), 1) || root.focusEntry(0, 1);
    }

    function focusInitial() {
        if (!root.ready) stateView.focusInitial();
        else if (!root.focusEpisodes()) orderButton.forceActiveFocus();
    }

    function keepFocus() {
        if (!root.visible || !root.activeFocus) return;
        if (!list.hasFocus && !orderButton.activeFocus && !episodesState.activeFocus) root.focusInitial();
    }

    onReadyChanged: if (root.visible) Qt.callLater(root.focusInitial)
    onEntriesChanged: {
        // The first episodes come after the show, and take the focus from the button that had to wait with it.
        if (root.visible && root.waits && root.entries.length > 0 && !list.hasFocus) Qt.callLater(root.focusEpisodes);
        else Qt.callLater(root.keepFocus);
        root.waits = root.entries.length === 0;
    }
    property bool waits: true

    ClientRead {
        id: read
        client: root.client
        name: root.publicId.length > 0 ? "podcasts.show" : ""
        parameters: ({ showId: root.publicId })
    }

    ClientRead {
        id: episodesRead
        client: root.client
        name: root.publicId.length > 0 ? "podcasts.episodesBySeason" : ""
        parameters: ({ showId: root.publicId })
    }

    ClientActions {
        id: orders
        client: root.client
    }

    SpokenStart {
        id: starts
        client: root.client
        onStarted: if (root.visible) root.playingRequested()
    }

    ListState {
        id: stateView
        objectName: "podcastState"
        anchors.fill: parent
        visible: !root.ready
        state: read.errorMessage.length > 0 ? "rowError" : "loading"
        message: read.errorMessage
        onStateChanged: if (activeFocus) Qt.callLater(root.focusInitial)
        onRetryRequested: read.retry()
    }

    SpokenAbout {
        id: about
        x: Theme.space.md
        width: implicitWidth
        height: root.height
        visible: root.ready
        title: root.show?.title || ""
        coverUrl: root.show?.coverUrl || ""
        icon: ListeningTiles.podcastIcon
        description: root.show?.description || ""

        Repeater {
            model: [root.show?.author || "", root.show?.episodesText || ""].filter(line => line.length > 0)

            TypeText {
                required property string modelData
                width: about.width
                text: modelData
                color: Theme.color.mutedForeground
                wrapMode: Text.Wrap
                maximumLineCount: 2
            }
        }

        Item { width: 1; height: Theme.space.sm }

        FocusButton {
            id: orderButton
            objectName: "podcastOrder"
            text: root.oldestFirst ? "Oldest first" : "Newest first"
            icon: "arrows"
            Accessible.name: "Order: " + text
            onActivated: orders.call("podcasts.setOrder", { showId: root.publicId, oldestFirst: !root.oldestFirst },
                                     answer => { root.orderRefusal = answer.ok ? "" : answer.error; })
        }

        TypeText {
            id: refusalLabel
            objectName: "podcastRefusal"
            width: about.width
            visible: text.length > 0
            topPadding: Theme.space.sm
            text: starts.refusal || root.orderRefusal
            typeRole: Theme.text.bodySm
            color: Theme.color.stateDestructive
            wrapMode: Text.Wrap
            maximumLineCount: 3
        }
    }

    ListState {
        id: episodesState
        objectName: "podcastEpisodesState"
        x: list.x
        width: list.width
        height: root.height
        visible: root.ready && root.entries.length === 0
        state: episodesRead.errorMessage.length > 0 ? "rowError" : episodesRead.loading ? "loading" : "emptyHome"
        heading: episodesRead.errorMessage.length > 0 ? "" : "This podcast has no episodes"
        message: episodesRead.errorMessage || "They appear here after a library scan."
        onStateChanged: if (activeFocus && root.entries.length === 0) Qt.callLater(focusInitial)
        onRetryRequested: episodesRead.retry()
    }

    FocusList {
        id: list
        objectName: "podcastEpisodes"
        x: about.x + about.width + Theme.space.lg
        width: Math.max(0, root.width - x - Theme.space.md)
        height: root.height
        visible: root.ready && root.entries.length > 0
        rowHeight: 104
        model: DesktopRowModel {
            items: root.entries
            keyField: "key"
        }

        delegate: FocusScope {
            id: entry
            required property int index
            required property string json
            readonly property var value: JSON.parse(entry.json)
            readonly property var episode: entry.value.episode || ({})

            width: ListView.view.width
            height: list.rowHeight

            onActiveFocusChanged: {
                if (!entry.activeFocus) return;
                root.currentIndex = entry.index;
                if (root.entries.length - entry.index < 20 && !episodesRead.complete) episodesRead.more();
            }

            TypeText {
                x: Theme.space.sm
                anchors.bottom: parent.bottom
                width: parent.width - 2 * x
                visible: entry.value.label !== undefined
                text: entry.value.label || ""
                typeRole: Theme.text.title
                Accessible.role: Accessible.Heading
                Accessible.name: text
            }

            ListRow {
                objectName: "episode-" + (entry.episode.publicId || "")
                anchors.fill: parent
                focus: true
                visible: entry.value.episode !== undefined
                title: entry.episode.title || ""
                subtitle: starts.awaited === entry.episode.publicId ? "Loading…"
                    : [entry.episode.lineText, entry.episode.progressText].filter(Boolean).join(" · ")
                playing: root.nowPlaying.kind === "spoken" && root.nowPlaying.id === entry.episode.publicId
                onActivated: starts.start(entry.episode.publicId)
            }

            Keys.onPressed: event => {
                const step = event.key === Qt.Key_Down ? 1 : event.key === Qt.Key_Up ? -1 : 0;
                if (step !== 0) root.focusEntry(entry.index + step, step);
                else if (event.key === Qt.Key_Left) orderButton.forceActiveFocus();
                else return;
                event.accepted = true;
            }
        }
    }

    Keys.onPressed: event => {
        if (event.key === Qt.Key_Right && orderButton.activeFocus) {
            // While they load, there is nothing to go to.
            if (!root.focusEpisodes() && episodesState.showsRetry) episodesState.focusInitial();
        } else if (event.key === Qt.Key_Left && episodesState.activeFocus) {
            orderButton.forceActiveFocus();
        } else {
            return;
        }
        event.accepted = true;
    }
}
