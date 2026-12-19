import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    property string title: "Movies"
    property string browseLabel: "Browse all A–Z"
    property var continueWatching: []
    property var upNext: []
    property bool loading: false
    property bool serverUnreachable: false
    property string errorMessage: ""

    readonly property bool hasContinueWatching: continueWatching !== null
        && continueWatching !== undefined && continueWatching.length > 0
    readonly property bool hasUpNext: upNext !== null && upNext !== undefined && upNext.length > 0
    readonly property bool hasContent: hasContinueWatching || hasUpNext
    readonly property bool showsState: loading || serverUnreachable || !hasContent
    readonly property string stateName: loading ? "loading"
        : serverUnreachable ? "serverUnreachable" : "emptyHome"
    readonly property var continueWatchingItems: mapItems(continueWatching, false)
    readonly property var upNextItems: mapItems(upNext, true)

    property alias titleText: titleLabel
    property alias stateView: stateView
    property alias continueWatchingRow: continueWatchingRow
    property alias upNextRow: upNextRow
    property alias browseButton: browseButton

    signal continueWatchingActivated(int index, var item)
    signal upNextActivated(int index, var item)
    signal browseRequested()
    signal refreshRequested()

    function padNumber(value) {
        return value < 10 ? "0" + value : String(value);
    }

    function formatDuration(seconds) {
        if (typeof seconds !== "number" || !isFinite(seconds) || seconds < 0) return "—";
        const total = Math.round(seconds);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        if (hours > 0) return padNumber(hours) + ":" + padNumber(minutes) + ":" + padNumber(secs);
        return padNumber(minutes) + ":" + padNumber(secs);
    }

    function episodeLabel(item) {
        if (!item || item.seasonNumber === null || item.seasonNumber === undefined) return "";
        if (item.episodeNumber === null || item.episodeNumber === undefined) return "";
        return "S" + padNumber(item.seasonNumber) + " E" + padNumber(item.episodeNumber);
    }

    function displaySubtitle(item, upNextRow) {
        const parts = [];
        const label = episodeLabel(item);
        if (label.length > 0) parts.push(label);
        if (item && item.seriesTitle) parts.push(item.seriesTitle);
        if (!upNextRow && item && typeof item.positionSeconds === "number" && item.positionSeconds > 0) {
            parts.push("Resume at " + formatDuration(item.positionSeconds));
        }
        if (upNextRow && item && item.title && item.title !== item.seriesTitle) parts.push(item.title);
        return parts.join(" · ");
    }

    function mapItems(source, isUpNext) {
        const out = [];
        if (!source) return out;
        for (let i = 0; i < source.length; i++) {
            const item = source[i];
            if (!item) continue;
            out.push({
                title: isUpNext && item.seriesTitle ? item.seriesTitle : (item.title || ""),
                subtitle: displaySubtitle(item, isUpNext),
                source: item
            });
        }
        return out;
    }

    function isDescendant(item, ancestor) {
        if (!item || !ancestor) return false;
        let node = item;
        while (node) {
            if (node === ancestor) return true;
            node = node.parent;
        }
        return false;
    }

    function focusableSections() {
        const sections = [];
        if (!root.showsState) {
            if (root.continueWatchingRow.visible && root.continueWatchingRow.count > 0) sections.push(root.continueWatchingRow);
            if (root.upNextRow.visible && root.upNextRow.count > 0) sections.push(root.upNextRow);
            if (root.browseButton.visible) sections.push(root.browseButton);
        }
        return sections;
    }

    function focusedSectionName() {
        const focused = root.Window.activeFocusItem;
        if (root.isDescendant(focused, root.continueWatchingRow)) return "continueWatching";
        if (root.isDescendant(focused, root.upNextRow)) return "upNext";
        if (root.isDescendant(focused, root.browseButton)) return "browse";
        return "";
    }

    function focusSection(section) {
        if (section === root.browseButton) {
            root.browseButton.forceActiveFocus();
            return;
        }
        if (section.focusItem) section.focusItem(section.currentIndex);
        else section.focusInitial();
    }

    function focusInitial() {
        if (root.showsState) {
            root.stateView.focusInitial();
            if (!root.isDescendant(root.Window.activeFocusItem, root.stateView)) {
                root.stateView.forceActiveFocus();
            }
            return;
        }
        const sections = root.focusableSections();
        if (sections.length === 0) {
            root.forceActiveFocus();
            return;
        }
        root.focusSection(sections[0]);
    }

    function saveState() {
        return {
            focusSection: root.focusedSectionName(),
            continueWatching: root.continueWatchingRow.saveState(),
            upNext: root.upNextRow.saveState()
        };
    }

    onShowsStateChanged: {
        if (!root.visible) return;
        Qt.callLater(function() {
            if (!root.visible) return;
            if (root.showsState) root.stateView.focusInitial();
            else root.focusInitial();
        });
    }

    function restoreState(state) {
        if (!state) return;
        if (state.focusSection === "continueWatching" && root.continueWatchingRow.visible) {
            root.continueWatchingRow.restoreState(state.continueWatching);
            return;
        }
        if (state.focusSection === "upNext" && root.upNextRow.visible) {
            root.upNextRow.restoreState(state.upNext);
            return;
        }
        if (state.focusSection === "browse" && root.browseButton.visible) {
            root.browseButton.forceActiveFocus();
            return;
        }
        root.focusInitial();
    }

    TypeText {
        id: titleLabel
        objectName: "homeTitle"
        x: Theme.space.sm
        y: 0
        width: Math.max(0, root.width - 2 * Theme.space.sm)
        text: root.title
        typeRole: Theme.text.title
        color: Theme.color.foreground
        horizontalAlignment: Text.AlignLeft
    }

    ListState {
        id: stateView
        objectName: "homeState"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: titleLabel.bottom
        anchors.bottom: parent.bottom
        anchors.topMargin: Theme.space.md
        visible: root.showsState
        state: root.stateName
        retryInterval: root.serverUnreachable ? 5000 : 0
        autoRetry: root.serverUnreachable
        onRetryRequested: root.refreshRequested()
        onActionTriggered: root.browseRequested()
    }

    Column {
        id: rowsColumn
        objectName: "homeRows"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: titleLabel.bottom
        anchors.topMargin: Theme.space.md
        visible: !root.showsState
        spacing: Theme.space.md

        MediaRow {
            id: continueWatchingRow
            objectName: "continueWatchingRow"
            width: rowsColumn.width
            title: "Continue Watching"
            tileKind: "wide"
            model: root.continueWatchingItems
            onActivated: function(index, item) {
                root.continueWatchingActivated(index, item.source);
            }
        }

        MediaRow {
            id: upNextRow
            objectName: "upNextRow"
            width: rowsColumn.width
            title: "Up Next"
            tileKind: "wide"
            model: root.upNextItems
            onActivated: function(index, item) {
                root.upNextActivated(index, item.source);
            }
        }

        FocusButton {
            id: browseButton
            objectName: "browseButton"
            x: Theme.space.md
            text: root.browseLabel
            variant: "secondary"
            onActivated: root.browseRequested()
        }
    }

    Keys.onPressed: function(event) {
        if (event.key !== Qt.Key_Up && event.key !== Qt.Key_Down) return;
        const sections = root.focusableSections();
        if (sections.length === 0) return;
        const focused = root.Window.activeFocusItem;
        let current = -1;
        for (let i = 0; i < sections.length; i++) {
            if (root.isDescendant(focused, sections[i])) {
                current = i;
                break;
            }
        }
        if (current < 0) return;
        const target = current + (event.key === Qt.Key_Down ? 1 : -1);
        if (target < 0 || target >= sections.length) {
            event.accepted = true;
            return;
        }
        root.focusSection(sections[target]);
        event.accepted = true;
    }
}
