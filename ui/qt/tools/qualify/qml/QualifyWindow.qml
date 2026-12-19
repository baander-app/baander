import QtQuick
import Baander.Theme
import Baander.Qualify

Window {
    id: window
    objectName: "qualifyWindow"
    width: Theme.canvas.width
    height: Theme.canvas.height
    visible: true
    visibility: Window.FullScreen
    title: "Bånder TV qualification"
    color: Theme.color.background

    property var results: []
    property string overallStatus: "PASS"
    property string summaryText: ""

    QualifyScreen {
        anchors.fill: parent
        results: window.results
        overallStatus: window.overallStatus
        summaryText: window.summaryText
        onDismissed: Qt.quit()
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            Qt.quit();
            event.accepted = true;
        }
    }
}
