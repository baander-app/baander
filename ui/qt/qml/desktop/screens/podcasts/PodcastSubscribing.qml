import QtQuick
import QtQuick.Dialogs
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Subscribing to a podcast by its address, in a dialog that a button of the page opens. It stays open until the server has
 * read the feed: a refusal stands at the field, and otherwise the page of the show opens. The dialog also takes the list of
 * another app, whose podcasts the server adds one after the other.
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
    /** What is left of the lists from other apps. */
    readonly property var list: root.subscriptions.list || ({})
    /** The member has subscriptions to take along. */
    readonly property bool canExport: root.subscriptions.canExport === true
    readonly property var library: root.libraries.find(library => library.publicId === root.libraryId) || root.libraries[0] || ({})

    property string libraryId: ""
    property string address: ""
    property string refusal: ""
    property bool saving: false
    /** A list is on its way to the server. */
    property bool bringing: false
    property string listRefusal: ""
    readonly property bool busy: root.saving || root.bringing

    readonly property alias dialog: dialog
    readonly property alias listDialog: listDialog
    readonly property Item addressField: dialog.formItem ? dialog.formItem.addressField : null
    readonly property Item libraryBox: dialog.formItem ? dialog.formItem.libraryBox : null
    readonly property Item bringButton: dialog.formItem ? dialog.formItem.bringButton : null
    readonly property Item listRefusalText: dialog.formItem ? dialog.formItem.listRefusalText : null

    /** The dialog has closed, and the focus is back where it was. */
    signal closed()

    function start() {
        root.libraryId = "";
        root.address = "";
        root.refusal = "";
        root.listRefusal = "";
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
        root.listRefusal = "";
        actions.call("podcasts.subscribe", { address: root.address, library: root.library.publicId }, answer => {
            root.saving = false;
            root.refusal = answer.error;
            if (!answer.ok) return root.addressField.focusInput();
            dialog.close();
            root.router.navigate(PodcastRoutes.show(answer.value.show));
        });
    }

    function bring(file) {
        if (root.busy) return;
        root.bringing = true;
        root.listRefusal = "";
        actions.uploadFile("podcasts.bringList", { library: root.library.publicId }, file, answer => {
            root.bringing = false;
            root.listRefusal = answer.error;
            if (!answer.ok) return root.bringButton.forceActiveFocus();
            dialog.close();
            DesktopToasts.show(answer.value.message, "info");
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
        savingText: root.bringing ? dialog.saveText : "Subscribing…"
        ready: root.address.trim().length > 0
        saving: root.busy
        form: fields
        onSaveRequested: root.subscribe()
        onCancelRequested: dialog.close()
        onClosed: root.closed()
    }

    FileDialog {
        id: listDialog
        title: "Bring a list"
        nameFilters: ["Podcast lists (*.opml *.xml)", "All files (*)"]
        onAccepted: root.bring(selectedFile)
    }

    Component {
        id: fields

        Column {
            readonly property alias addressField: addressField
            readonly property alias libraryBox: libraryBox
            readonly property alias bringButton: bringButton
            readonly property alias listRefusalText: listRefusalText
            spacing: 16

            DesktopTextField {
                id: addressField
                objectName: "subscribeAddress"
                width: parent.width
                label: "Address of the podcast"
                placeholderText: "https://"
                inputMethodHints: Qt.ImhUrlCharactersOnly | Qt.ImhNoAutoUppercase | Qt.ImhNoPredictiveText
                // It keeps the focus while the server reads the feed.
                readOnly: root.busy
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
                enabled: !root.busy
                label: "Library"
                options: root.libraries.map(library => ({ value: library.publicId, label: library.name }))
                value: String(root.library.publicId || "")
                onOptionSelected: value => root.libraryId = value
            }

            Column {
                width: parent.width
                spacing: 8

                DesktopText {
                    width: parent.width
                    text: "You have podcasts in another app? Save them there as an OPML file and bring the whole list."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    fit: "wrap"
                }

                DesktopButton {
                    id: bringButton
                    objectName: "subscribeBringList"
                    text: root.bringing ? "Bringing…" : "Bring a list"
                    variant: "outline"
                    enabled: !root.busy
                    onClicked: listDialog.open()

                    DesktopAnnouncement {
                        item: bringButton
                        text: root.bringing ? bringButton.text : ""
                        urgent: false
                    }
                }

                DesktopErrorText {
                    id: listRefusalText
                    objectName: "subscribeListRefusal"
                    width: parent.width
                    text: root.listRefusal
                }
            }
        }
    }
}
