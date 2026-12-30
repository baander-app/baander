import QtQuick
import Baander.Theme
import Baander.Components
import Baander.Desktop.Components

/** A book: what it is and Continue at the left, and its chapters at the right, of which a press plays one. */
FocusScope {
    id: root
    objectName: "audiobookScreen"
    /** The names of the client core for the member who listens. */
    property var client: null
    property string publicId: ""
    /** The members of the client core's PlayingItem. */
    property var nowPlaying: ({})

    readonly property var book: read.value
    readonly property bool ready: root.book !== null
    readonly property var chapters: root.book?.chapters || []
    /** One or two names lead to the books of their authors. More have no room for that. */
    readonly property var authors: root.book?.authors?.length <= 2 ? root.book.authors : []
    readonly property bool isOpen: root.nowPlaying.kind === "spoken" && root.nowPlaying.id === root.publicId
    readonly property bool isPlaying: root.isOpen && root.nowPlaying.playing === true
    readonly property var facts: root.book ? [
        root.authors.length === 0 ? root.book.authorsText : "",
        root.book.narratorsText ? "Read by " + root.book.narratorsText : "",
        [root.book.progressText, root.book.year, root.book.publisher].filter(Boolean).join(" · ")
    ].filter(line => line.length > 0) : []

    readonly property alias playButton: playButton
    readonly property alias markRepeater: markRepeater
    readonly property alias authorRepeater: authorRepeater
    readonly property alias seriesButton: seriesButton
    readonly property alias chapterList: chapterList
    readonly property alias stateView: stateView
    readonly property alias about: about
    readonly property alias refusalText: refusalLabel

    signal playingRequested()
    signal pauseRequested()
    signal authorOpened(string name)
    signal seriesOpened(string name)

    function controls() {
        const marks = Array.from({ length: markRepeater.count }, (_, index) => markRepeater.itemAt(index));
        const authors = Array.from({ length: authorRepeater.count }, (_, index) => authorRepeater.itemAt(index));
        return [...authors, seriesButton, playButton, ...marks];
    }

    function focusInitial() {
        if (root.ready) playButton.forceActiveFocus();
        else stateView.focusInitial();
    }

    /** A button can go with the news, such as the mark that was just pressed. */
    function keepFocus() {
        if (root.visible && root.activeFocus && root.ready && !chapterList.hasFocus && !root.controls().some(control => control?.activeFocus)) root.focusInitial();
    }

    function setFinished(mark) {
        marks.call("audiobooks.setFinished", { audiobookId: root.publicId, finished: mark.finished }, answer => { root.markRefusal = answer.ok ? "" : answer.error; });
    }
    property string markRefusal: ""

    onReadyChanged: {
        // The chapters come with the same answer, but maybe after this.
        if (root.ready) Qt.callLater(chapterList.showCurrent);
        if (root.visible) Qt.callLater(root.focusInitial);
    }
    onBookChanged: Qt.callLater(root.keepFocus)

    ClientRead {
        id: read
        client: root.client
        name: root.publicId.length > 0 ? "audiobooks.book" : ""
        parameters: ({ audiobookId: root.publicId })
    }

    ClientActions {
        id: marks
        client: root.client
    }

    SpokenStart {
        id: starts
        client: root.client
        onStarted: if (root.visible) root.playingRequested()
    }

    ListState {
        id: stateView
        objectName: "audiobookState"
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
        title: root.book?.title || ""
        coverUrl: root.book?.coverUrl || ""
        icon: ListeningTiles.bookIcon
        description: root.book?.description || ""

        Repeater {
            id: authorRepeater
            model: root.authors

            NameLink {
                required property string modelData
                width: Math.min(implicitWidth, about.width)
                text: modelData
                onActivated: root.authorOpened(modelData)
            }
        }

        NameLink {
            id: seriesButton
            objectName: "bookSeries"
            visible: text.length > 0
            width: Math.min(implicitWidth, about.width)
            name: "Series: " + text
            text: root.book?.seriesText || ""
            onActivated: root.seriesOpened(root.book.series)
        }

        Repeater {
            model: root.facts

            TypeText {
                required property string modelData
                width: about.width
                text: modelData
                color: Theme.color.mutedForeground
            }
        }

        Item { width: 1; height: Theme.space.sm }

        Row {
            spacing: Theme.space.sm

            FocusButton {
                id: playButton
                objectName: "bookPlay"
                text: starts.awaited.length > 0 ? "Loading…" : root.isPlaying ? "Pause" : root.book?.playText || "Play"
                icon: root.isPlaying ? "pause" : "play"
                variant: "primary"
                onActivated: {
                    if (root.isPlaying) root.pauseRequested();
                    else starts.start(root.publicId);
                }
            }

            Repeater {
                id: markRepeater
                model: root.book?.marks || []

                FocusButton {
                    required property int index
                    required property var modelData
                    objectName: "bookMark-" + index
                    width: Theme.row.listHeight
                    text: modelData.label
                    icon: modelData.finished ? "check" : "undo"
                    iconOnly: true
                    onActivated: root.setFinished(modelData)
                }
            }
        }

        ControlHint { controls: root.activeFocus ? root.controls().filter(control => control?.iconOnly) : [] }

        TypeText {
            id: refusalLabel
            objectName: "bookRefusal"
            width: about.width
            visible: text.length > 0
            text: starts.refusal || root.markRefusal
            typeRole: Theme.text.bodySm
            color: Theme.color.stateDestructive
            wrapMode: Text.Wrap
            maximumLineCount: 3
        }
    }

    ChapterList {
        id: chapterList
        objectName: "bookChapters"
        x: about.x + about.width + Theme.space.lg
        width: Math.max(0, root.width - x - Theme.space.md)
        height: root.height
        visible: root.ready && root.chapters.length > 0
        chapters: root.chapters
        current: root.isOpen ? root.nowPlaying.chapterIndex : root.book?.chapterIndex ?? -1
        playing: root.isOpen
        onChapterPressed: chapter => starts.start(root.publicId, chapter.start)
        onExited: key => { if (key === Qt.Key_Left) playButton.forceActiveFocus(); }
    }

    TypeText {
        x: chapterList.x
        width: chapterList.width
        visible: root.ready && root.chapters.length === 0
        text: "This audiobook has no chapters."
        color: Theme.color.mutedForeground
        wrapMode: Text.Wrap
    }

    Keys.onPressed: event => {
        const from = root.controls().find(control => control?.activeFocus);
        if (!from) return;
        const next = Arrows.next(from, root.controls(), event.key, true);
        if (next) next.forceActiveFocus();
        else if (event.key === Qt.Key_Right && chapterList.visible) chapterList.focusCurrent();
        else if (event.key !== Qt.Key_Up && event.key !== Qt.Key_Down) return;
        event.accepted = true;
    }
}
