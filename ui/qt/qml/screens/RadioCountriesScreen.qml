import QtQuick
import Baander.Theme
import Baander.Components
import Baander.Desktop.Components

/** Where a member chooses the countries whose stations they want, with the keys for a name at the left. A real keyboard types too. */
FocusScope {
    id: root
    objectName: "radioCountriesScreen"
    /** The names of the client core for the member who listens. */
    property var client: null

    /** The codes in the order in which they stood when the page opened: the core puts the chosen ones first, and one that is pressed would move away. */
    property var order: []
    readonly property string words: keyboard.text.trim().toLowerCase()
    readonly property var shown: {
        const byCode = new Map(countriesRead.rows.map(country => [country.code, country]));
        return root.order.map(code => byCode.get(code)).filter(country => country && country.name.toLowerCase().includes(root.words));
    }
    readonly property bool ready: root.order.length > 0
    /** Why a choice was not saved, or why nobody knows what is chosen. */
    property string refusal: ""
    readonly property string problem: root.refusal || countriesRead.value?.subscriptionsFailure || ""

    readonly property alias keyboard: keyboard
    readonly property alias list: list
    readonly property alias stateView: stateView
    readonly property alias problemText: problemLabel

    function focusInitial() {
        if (root.ready) keyboard.focusInitial();
        else stateView.focusInitial();
    }

    function choose(country) {
        const parameters = country.subscribed ? { countryCode: country.code, sourceId: country.sourceId } : { countryCode: country.code };
        actions.call(country.subscribed ? "radio.unsubscribe" : "radio.subscribe", parameters, answer => { root.refusal = answer.ok ? "" : answer.error; });
    }

    /** Gives the focus to the row beside a key. */
    function focusBeside(key: Item): bool {
        const y = list.mapFromItem(key, 0, key.height / 2).y;
        return list.focusRow(Math.floor((y + list.flickable.contentY) / list.step));
    }

    /** The row that had the focus can go with the letters that were typed. */
    function keepFocus() {
        if (root.visible && root.activeFocus && root.ready && !keyboard.activeFocus && !list.hasFocus) keyboard.focusInitial();
    }

    onReadyChanged: if (root.visible) root.focusInitial()
    onShownChanged: Qt.callLater(root.keepFocus)

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: countriesRead
        client: root.client
        name: "radio.countries"
        onRowsChanged: if (!root.ready) root.order = countriesRead.rows.map(country => country.code)
    }

    TypeText {
        id: titleLabel
        x: Theme.space.md
        height: Math.max(Theme.row.listHeight, implicitHeight)
        text: "Countries"
        typeRole: Theme.text.titleLg
        Accessible.role: Accessible.Heading
        Accessible.name: titleLabel.text
    }

    ListState {
        id: stateView
        objectName: "countriesState"
        anchors.fill: parent
        anchors.topMargin: titleLabel.height
        visible: !root.ready
        state: countriesRead.errorMessage.length > 0 ? "rowError" : countriesRead.loading ? "loading" : "noResults"
        heading: countriesRead.empty ? "Your server knows no countries yet" : ""
        message: countriesRead.errorMessage || "They appear here once it has fetched them."
        onStateChanged: if (activeFocus) Qt.callLater(root.focusInitial)
        onRetryRequested: countriesRead.retry()
    }

    Column {
        id: typing
        x: Theme.space.md
        y: titleLabel.height
        width: 620
        visible: root.ready
        spacing: 24

        TypedText {
            width: parent.width
            text: keyboard.text
            placeholder: "Search countries"
            icon: "search"
        }

        OnScreenKeyboard {
            id: keyboard
            objectName: "countriesKeyboard"
            width: parent.width
            maxLength: 60
        }
    }

    TypeText {
        id: problemLabel
        objectName: "countriesProblem"
        x: list.x + list.ringSpace
        width: list.width - 2 * list.ringSpace
        visible: root.ready && text.length > 0
        text: root.problem
        typeRole: Theme.text.bodySm
        color: Theme.color.stateDestructive
        wrapMode: Text.Wrap
        maximumLineCount: 3
    }

    TypeText {
        x: list.x + list.ringSpace
        y: list.y + list.ringSpace
        width: list.width - 2 * list.ringSpace
        visible: root.ready && root.shown.length === 0
        text: "No country has this name."
        typeRole: Theme.text.body
        color: Theme.color.mutedForeground
        wrapMode: Text.Wrap
    }

    FocusList {
        id: list
        objectName: "countriesList"
        x: typing.x + typing.width + Theme.space.xl - list.ringSpace
        y: problemLabel.visible ? problemLabel.height + Theme.space.sm : 0
        width: Math.min(root.width - x - Theme.space.md + list.ringSpace, 900)
        height: root.height - y
        visible: root.ready
        rowHeight: 120
        model: DesktopRowModel {
            items: root.shown
            keyField: "code"
        }

        delegate: Focusable {
            id: row
            required property int index
            required property string json
            readonly property var country: JSON.parse(row.json)

            objectName: "country-" + row.country.code
            width: ListView.view.width
            height: list.rowHeight
            radius: Theme.radius.md
            grows: false

            Accessible.role: Accessible.CheckBox
            Accessible.name: row.country.name + ", " + row.country.stationsText
            Accessible.checkable: true
            Accessible.checked: row.country.subscribed
            Accessible.onPressAction: row.activated()
            Accessible.onToggleAction: row.activated()

            onActivated: root.choose(row.country)

            Rectangle {
                anchors.fill: parent
                radius: Theme.radius.md
                color: Theme.color.selected
                visible: row.country.subscribed
            }

            Column {
                anchors.left: parent.left
                anchors.leftMargin: 24
                anchors.right: mark.left
                anchors.rightMargin: Theme.space.sm
                anchors.verticalCenter: parent.verticalCenter

                TypeText {
                    width: parent.width
                    text: row.country.name
                }

                TypeText {
                    width: parent.width
                    text: row.country.stationsText
                    typeRole: Theme.text.bodySm
                    color: row.country.subscribed ? Theme.color.stateMutedForeground : Theme.color.mutedForeground
                }
            }

            Icon {
                id: mark
                anchors.right: parent.right
                anchors.rightMargin: 24
                anchors.verticalCenter: parent.verticalCenter
                opacity: row.country.subscribed ? 1 : 0
                name: "check"
                size: 40
            }

            Keys.onPressed: event => {
                const step = event.key === Qt.Key_Down ? 1 : event.key === Qt.Key_Up ? -1 : 0;
                if (step !== 0) list.focusRow(row.index + step);
                else if (event.key === Qt.Key_Left) keyboard.focusInitial();
                else return;
                event.accepted = true;
            }
        }
    }

    Keys.onPressed: event => {
        if (event.key === Qt.Key_Right && keyboard.activeFocus) event.accepted = root.focusBeside(root.Window.activeFocusItem);
        else event.accepted = root.ready && keyboard.type(event);
    }
}
