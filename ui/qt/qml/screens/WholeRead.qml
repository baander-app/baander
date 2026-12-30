import Baander.Desktop.Components

/** A list of the server's, read part by part to its end. What is there shows while the rest arrives. */
ClientRead {
    id: root
    function goOn() {
        if (!root.loading && !root.complete && !root.loadingMore && root.moreError.length === 0) root.more();
    }

    onProgressChanged: root.goOn()
    onLoadingChanged: root.goOn()
}
