import QtQuick
import Baander.Desktop.Components

/**
 * Subscribing to a podcast by its address, in a dialog that a button of the page opens. It stays open until the server has
 * read the feed: a refusal stands at the field, and otherwise the page of the show opens.
 */
Item {
    id: root
    property var client: null
    property var auth: null
    property var router: null

    readonly property var subscriptions: subscriptionsRead.value || ({})
    /** The member may subscribe, and there is a library that takes podcasts from their feeds. */
    readonly property bool offered: root.subscriptions.canSubscribe === true
    /** What a page without podcasts says, and the button that leads on from there. */
    readonly property string emptyText: root.subscriptions.emptyText || ""
    readonly property string emptyActionText: root.offered ? "Subscribe" : root.subscriptions.canCreateLibrary === true ? "Create a library" : ""
    readonly property var libraries: root.subscriptions.libraries || []
    readonly property var library: root.libraries.find(library => library.publicId === root.libraryId) || root.libraries[0] || ({})

    property string libraryId: ""
    property string address: ""
    property string refusal: ""
    property bool saving: false

    readonly property alias dialog: dialog
    readonly property Item addressField: dialog.formItem ? dialog.formItem.addressField : null
    readonly property Item libraryBox: dialog.formItem ? dialog.formItem.libraryBox : null

    function start() {
        root.libraryId = "";
        root.address = "";
        root.refusal = "";
        dialog.open();
    }

    /** What the button of a page without podcasts does. */
    function leadOn() {
        if (root.offered) root.start();
        else root.router.navigate("/admin/library");
    }

    function subscribe() {
        root.saving = true;
        root.refusal = "";
        actions.call("podcasts.subscribe", { address: root.address, library: root.library.publicId }, answer => {
            root.saving = false;
            root.refusal = answer.error;
            if (!answer.ok) return root.addressField.focusInput();
            dialog.close();
            root.router.navigate(PodcastRoutes.show(answer.value.show));
        });
    }

    ClientActions { id: actions; client: root.client }

    ClientRead {
        id: subscriptionsRead
        client: root.client
        name: "podcasts.subscriptions"
        parameters: ({ administrator: root.auth !== null && root.auth.isAdmin === true })
    }

    CorrectionDialog {
        id: dialog
        objectName: "subscribeDialog"
        title: "Subscribe to a podcast"
        text: String(root.library.sharedText || "")
        saveText: "Subscribe"
        savingText: "Subscribing…"
        ready: root.address.trim().length > 0
        saving: root.saving
        form: fields
        onSaveRequested: root.subscribe()
        onCancelRequested: dialog.close()
    }

    Component {
        id: fields

        Column {
            readonly property alias addressField: addressField
            readonly property alias libraryBox: libraryBox
            spacing: 16

            DesktopTextField {
                id: addressField
                objectName: "subscribeAddress"
                width: parent.width
                label: "Address of the podcast"
                placeholderText: "https://"
                inputMethodHints: Qt.ImhUrlCharactersOnly | Qt.ImhNoAutoUppercase | Qt.ImhNoPredictiveText
                // It keeps the focus while the server reads the feed.
                readOnly: root.saving
                errorText: root.refusal
                onTextChanged: {
                    root.address = addressField.text;
                    root.refusal = "";
                }
            }

            DesktopComboBox {
                id: libraryBox
                objectName: "subscribeLibrary"
                width: parent.width
                visible: root.libraries.length > 1
                enabled: !root.saving
                label: "Library"
                options: root.libraries.map(library => ({ value: library.publicId, label: library.name }))
                value: String(root.library.publicId || "")
                onOptionSelected: value => root.libraryId = value
            }
        }
    }
}
