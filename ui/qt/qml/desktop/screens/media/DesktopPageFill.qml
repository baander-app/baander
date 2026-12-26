import QtQuick

/**
 * How many cards a page of a numbered list asks for, so that whole rows of them fill `area`. A page opens with the size
 * that fits. When the window grows, `limit` does too, and the list goes to the page with the first card that was shown;
 * a window that shrinks keeps its page. The number of a page in the route counts only together with its size, which is
 * therefore kept with the entry of the history.
 */
Item {
    id: root
    /** The `ClientRead` of the list, whose parameters take `limit`. */
    required property var read
    /** The scroll area that the page fills. */
    required property Item area
    property var router: null
    /** The size of a card, without its text, which can be larger. */
    property real cellWidth: 168
    property real cellHeight: 252
    property real spacing: 16
    property int least: 24
    /** The largest page that the server gives. */
    readonly property int most: 100
    property int limit: root.least
    /** The size that the number in the route counts in. `open` can show another page without changing the route. */
    property int routeSize: 0

    visible: false

    function fitting() {
        const columns = Math.max(1, Math.floor((root.area.width - 48 + root.spacing) / (root.cellWidth + root.spacing)));
        const rows = Math.ceil(Math.max(root.least / columns, root.area.height / (root.cellHeight + root.spacing)));
        return Math.min(rows, Math.floor(root.most / columns)) * columns;
    }

    /** The page that has the first item of page `number` of `size` items. */
    function pageOf(number, size) { return Math.floor((number - 1) * size / root.limit) + 1; }

    /** Fits the size to the window. The page to show for `number` of the route. */
    function open(number) {
        const size = root.router && typeof root.router.recall === "function" ? root.router.recall("pageSize") : undefined;
        root.limit = root.fitting();
        root.routeSize = size || root.limit;
        return size ? root.pageOf(number, size) : number;
    }

    function grow() {
        // How many pages there are is known after the first answer.
        if (root.read.loading) return settled.restart();
        const before = root.limit;
        const fitting = root.fitting();
        if (fitting <= before || root.read.pages <= 1) return;
        root.limit = fitting;
        const number = root.pageOf(root.read.page, before);
        if (root.router && root.routeOf(number) !== root.router.route) return root.router.navigate(root.routeOf(number), true);
        root.read.page = number;
        root.routeSize = fitting;
    }

    /** The present route with another page. */
    function routeOf(number) {
        const [path, query] = root.router.route.split("?");
        const parts = (query || "").split("&").filter(part => part.length > 0 && !part.startsWith("page="));
        if (number > 1) parts.push("page=" + number);
        return path + (parts.length > 0 ? "?" + parts.join("&") : "");
    }

    // A window that is dragged larger asks once, at the end.
    Timer {
        id: settled
        interval: 300
        onTriggered: root.grow()
    }

    Connections {
        target: root.area
        function onWidthChanged() { settled.restart(); }
        function onHeightChanged() { settled.restart(); }
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        function onLeaving() {
            if (typeof root.router.remember === "function") root.router.remember("pageSize", root.routeSize);
            // The page writes the next number itself.
            root.routeSize = root.limit;
        }
    }
}
