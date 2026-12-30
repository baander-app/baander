pragma ComponentBehavior: Bound

import QtQuick
import Baander.Theme
import Baander.Components

/**
 * What can be chosen for a film, at the right edge of the screen over its whole height. A group is a map of `kind`, `title`
 * and `options`, which have a `key` and a `label` each.
 */
FocusScope {
    id: root
    property string heading: ""
    property var groups: []
    /** By the kind of a group, the key that is chosen in it. */
    property var chosenKeys: ({})
    /** By the kind of a group, what stands below its chosen option. */
    property var notes: ({})
    /** The player tells of its tracks anew with every choice. Rows of the same tracks stay, and with them the focus. */
    property var shownGroups: []
    /** Every option, from the top to the bottom. */
    readonly property var places: [].concat(...root.shownGroups.map((group, at) => group.options.map((option, index) => ({ group: at, index: index, kind: group.kind, key: option.key }))))
    property int current: 0

    signal chosen(string kind, string key)

    onGroupsChanged: root.showGroups()
    Component.onCompleted: root.showGroups()

    function showGroups() {
        if (JSON.stringify(root.groups) === JSON.stringify(root.shownGroups)) return;
        const hadFocus = root.activeFocus;
        root.shownGroups = root.groups;
        if (hadFocus) root.focusAt(root.current);
    }

    function rowAt(place: int): var {
        const at = root.places[place];
        return at === undefined ? null : groupRepeater.itemAt(at.group)?.options.itemAt(at.index) ?? null;
    }

    function focusAt(place: int) {
        const reached = Math.max(0, Math.min(root.places.length - 1, place));
        const row = root.rowAt(reached);
        if (row === null) return root.forceActiveFocus();
        root.current = reached;
        row.forceActiveFocus();
    }

    /** The first option that is chosen now. */
    function focusInitial() {
        list.contentY = 0;
        root.focusAt(Math.max(0, root.places.findIndex(place => place.key === root.chosenKeys[place.kind])));
    }

    /** True for a key that the list has used, whichever window it came from. */
    function handleKey(name: string): bool {
        if (name === "up") root.focusAt(root.current - 1);
        else if (name === "down") root.focusAt(root.current + 1);
        else if (name === "enter") root.rowAt(root.current)?.activated();
        else return name === "left" || name === "right";
        return true;
    }

    function reveal(row: Item) {
        const top = row.mapToItem(column, 0, 0).y;
        const place = root.places[root.current];
        // The first option of a group brings its heading along.
        const above = root.current === 0 ? 0 : place.index === 0 ? groupRepeater.itemAt(place.group).y : top - Theme.space.md;
        const below = top + row.height + Theme.space.md;
        if (above < list.contentY) list.contentY = Math.max(0, above);
        else if (below > list.contentY + list.height) list.contentY = Math.min(below, column.height) - list.height;
    }

    /** New rows have their places only after the focus has reached one of them. */
    function revealCurrent() {
        const row = root.rowAt(root.current);
        if (row?.activeFocus) root.reveal(row);
    }

    implicitWidth: 720 + Theme.safeArea.horizontal
    Accessible.role: Accessible.Dialog
    Accessible.name: root.heading

    // A press beside an option is not one on the film.
    MouseArea { anchors.fill: parent }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.card
    }

    Flickable {
        id: list
        anchors.fill: parent
        anchors.leftMargin: Theme.space.md
        anchors.rightMargin: Theme.safeArea.horizontal
        contentHeight: column.height
        interactive: contentHeight > height

        Column {
            id: column
            width: list.width
            onPositioningComplete: root.revealCurrent()
            topPadding: Theme.safeArea.vertical
            bottomPadding: Theme.safeArea.vertical

            TypeText {
                x: 24
                width: parent.width - 2 * x
                bottomPadding: Theme.space.sm
                text: root.heading
                typeRole: Theme.text.title
                Accessible.role: Accessible.Heading
                Accessible.name: text
            }

            Repeater {
                id: groupRepeater
                model: root.shownGroups

                delegate: Column {
                    id: group
                    required property var modelData
                    readonly property alias options: options

                    width: column.width
                    onPositioningComplete: root.revealCurrent()

                    TypeText {
                        visible: text.length > 0
                        x: 24
                        width: parent.width - 2 * x
                        topPadding: 24
                        bottomPadding: Theme.space.xs
                        text: group.modelData.title
                        typeRole: Theme.text.bodySm
                        fontWeight: Theme.font.weightSemiBold
                        color: Theme.color.mutedForeground
                        Accessible.role: Accessible.Heading
                        Accessible.name: text
                    }

                    Repeater {
                        id: options
                        model: group.modelData.options

                        delegate: Focusable {
                            id: row
                            required property var modelData
                            readonly property bool isChosen: row.modelData.key === root.chosenKeys[group?.modelData.kind]
                            readonly property string note: row.isChosen ? root.notes[group?.modelData.kind] ?? "" : ""

                            width: group.width
                            height: Math.max(Theme.row.listHeight, texts.height + 2 * Theme.space.sm)
                            radius: Theme.radius.md
                            grows: false
                            spaceActivates: false
                            onActivated: {
                                root.current = root.places.findIndex((place, at) => root.rowAt(at) === row);
                                if (!row.isChosen) root.chosen(group.modelData.kind, row.modelData.key);
                            }
                            onActiveFocusChanged: if (row.activeFocus) root.reveal(row)

                            Accessible.role: Accessible.RadioButton
                            Accessible.name: row.modelData.label
                            Accessible.description: row.note
                            Accessible.checkable: true
                            Accessible.checked: row.isChosen
                            Accessible.onPressAction: row.activated()

                            Rectangle {
                                anchors.fill: parent
                                radius: Theme.radius.md
                                color: row.isChosen ? Theme.color.selected : "transparent"
                            }

                            Column {
                                id: texts
                                anchors.verticalCenter: parent.verticalCenter
                                x: 24
                                width: check.x - x - Theme.space.sm

                                TypeText {
                                    width: parent.width
                                    text: row.modelData.label
                                    wrapMode: Text.Wrap
                                    maximumLineCount: 2
                                }

                                TypeText {
                                    visible: text.length > 0
                                    width: parent.width
                                    text: row.note
                                    typeRole: Theme.text.bodySm
                                    color: Theme.color.stateMutedForeground
                                    wrapMode: Text.Wrap
                                    maximumLineCount: 4
                                }
                            }

                            Icon {
                                id: check
                                anchors.verticalCenter: parent.verticalCenter
                                x: parent.width - width - 24
                                size: 40
                                name: "check"
                                visible: row.isChosen
                            }
                        }
                    }
                }
            }
        }
    }
}
