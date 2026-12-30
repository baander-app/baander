import QtQuick
import Baander.Theme
import Baander.Components

/** The names of the genres, each of which leads to its movies. */
FocusScope {
    id: root
    /** The core's genres: `slug`, `name` and `countText`. */
    property var genres: []
    property bool loading: false
    property bool serverUnreachable: false
    property string errorMessage: ""
    property int currentIndex: 0

    readonly property bool showsState: root.genres.length === 0

    readonly property alias list: list
    readonly property alias stateView: stateView

    signal activated(var genre)
    signal refreshRequested()

    function focusInitial() {
        if (root.showsState) stateView.focusInitial();
        else list.focusRow(root.currentIndex);
    }

    function saveState() {
        return { currentIndex: root.currentIndex, contentY: list.flickable.contentY };
    }

    function restoreState(state) {
        root.currentIndex = state?.currentIndex ?? 0;
        if (state) list.scrollTo(state.contentY);
        root.focusInitial();
    }

    function keepFocus() {
        if (root.visible && root.activeFocus) root.focusInitial();
    }

    onShowsStateChanged: Qt.callLater(root.keepFocus)

    TypeText {
        id: heading
        x: Theme.space.md
        width: root.width - 2 * Theme.space.md
        text: "Genres"
        typeRole: Theme.text.titleLg
        Accessible.role: Accessible.Heading
        Accessible.name: text
    }

    ListState {
        id: stateView
        y: heading.height
        width: root.width
        height: root.height - y
        visible: root.showsState
        state: root.loading ? "loading" : root.serverUnreachable ? "serverUnreachable" : root.errorMessage.length > 0 ? "rowError" : "emptyHome"
        heading: state === "emptyHome" ? "There are no genres yet" : ""
        message: state === "rowError" ? root.errorMessage
            : state === "emptyHome" ? "The server finds the genres of a movie when it looks up its details." : ""
        onRetryRequested: root.refreshRequested()
    }

    FocusList {
        id: list
        objectName: "movieGenres"
        x: Theme.space.md - ringSpace
        y: heading.height + Theme.space.sm
        width: root.width - 2 * x
        height: root.height - y + ringSpace
        visible: !root.showsState
        rowHeight: 108
        model: root.genres

        delegate: Focusable {
            id: row
            required property int index
            required property var modelData
            objectName: "movieGenre-" + modelData.slug
            width: ListView.view.width
            height: list.rowHeight
            radius: Theme.radius.md
            grows: false
            Accessible.role: Accessible.Button
            Accessible.name: modelData.name + ", " + modelData.countText
            Accessible.onPressAction: row.activated()
            onActivated: root.activated(modelData)
            onActiveFocusChanged: if (activeFocus) root.currentIndex = index

            Column {
                x: Theme.space.sm
                width: parent.width - 2 * x
                anchors.verticalCenter: parent.verticalCenter

                TypeText {
                    width: parent.width
                    text: row.modelData.name
                    typeRole: Theme.text.body
                }

                TypeText {
                    width: parent.width
                    text: row.modelData.countText
                    typeRole: Theme.text.bodySm
                    color: Theme.color.mutedForeground
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        if (root.showsState || (event.key !== Qt.Key_Up && event.key !== Qt.Key_Down)) return;
        list.focusRow(root.currentIndex + (event.key === Qt.Key_Down ? 1 : -1));
        event.accepted = true;
    }
}
