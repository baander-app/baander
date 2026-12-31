import QtQuick
import QtWebChannel
import QtWebEngine

/**
 * The browser view with the engine for books. Its page runs the engine and nothing else, the files of a book stand in frames
 * that run nothing, and every request but those for both is refused.
 */
WebEngineView {
    id: root
    /** Carries the messages between the engine and the app. */
    required property QtObject bridge
    /** When its process has ended before, in milliseconds. */
    property var ends: []

    function send(command: string) { root.bridge.command(command); }

    url: "baander-book://view/host.html"
    settings {
        allowRunningInsecureContent: false
        autoLoadIconsForPage: false
        dnsPrefetchEnabled: false
        errorPageEnabled: false
        focusOnNavigationEnabled: false
        fullScreenSupportEnabled: false
        hyperlinkAuditingEnabled: false
        javascriptCanAccessClipboard: false
        javascriptCanOpenWindows: false
        localContentCanAccessFileUrls: false
        localContentCanAccessRemoteUrls: false
        localStorageEnabled: false
        navigateOnDropEnabled: false
        pdfViewerEnabled: false
        pluginsEnabled: false
        screenCaptureEnabled: false
        webGLEnabled: false
    }
    webChannel: WebChannel { id: channel }
    userScripts.collection: [
        { name: "channel", sourceUrl: "qrc:///qtwebchannel/qwebchannel.js", injectionPoint: WebEngineScript.DocumentCreation, worldId: WebEngineScript.MainWorld },
        { name: "engine", sourceUrl: "qrc:/baander/books/connect.js", injectionPoint: WebEngineScript.DocumentReady, worldId: WebEngineScript.MainWorld }
    ]

    Component.onCompleted: channel.registerObjects({ app: root.bridge })

    // A press reaches the page only while the view takes the focus with it. The keys stay with the app, which gives them on.
    onActiveFocusChanged: if (root.activeFocus) root.bridge.giveKeysBack()

    onContextMenuRequested: request => { request.accepted = true; }
    onJavaScriptDialogRequested: request => {
        request.accepted = true;
        request.dialogReject();
    }
    onFileDialogRequested: request => {
        request.accepted = true;
        request.dialogReject();
    }
    onPermissionRequested: permission => permission.deny()
    onNavigationRequested: request => { if (request.isMainFrame && String(request.url) !== "baander-book://view/host.html") request.reject(); }
    onJavaScriptConsoleMessage: (level, message, line, source) => {
        if (level === WebEngineView.ErrorMessageLevel) console.warn("The view of a book says:", message, source + ":" + line);
    }
    onLoadingChanged: info => { if (info.status === WebEngineView.LoadSucceededStatus) root.bridge.loaded(); }
    // The engine reports that it is ready again, and the app opens the book where it was.
    onRenderProcessTerminated: (status, code) => {
        console.warn("The process of the book view has ended:", status, code);
        const now = Date.now();
        root.ends = root.ends.filter(time => now - time < 60000).concat([now]);
        if (root.ends.length > 3) root.bridge.giveUp();
        else restart.start();
    }

    Timer {
        id: restart
        interval: 0
        onTriggered: root.reload()
    }
}
