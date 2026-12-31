import QtQuick
import Baander.Desktop.Components

/** The media types that the member has, and what there is to read: issues, books or both. Until the libraries are known, and without any, it is issues alone. */
Item {
    id: root
    property var client: null
    readonly property var types: typesRead.value ? typesRead.value.types : []
    readonly property var kinds: typesRead.value && typesRead.value.reading ? typesRead.value.reading : ({ issues: true, books: false })
    readonly property bool issues: root.kinds.issues === true
    readonly property bool books: root.kinds.books === true

    ClientRead {
        id: typesRead
        client: root.client
        name: "library.mediaTypes"
        parameters: ({ reading: true })
    }
}
