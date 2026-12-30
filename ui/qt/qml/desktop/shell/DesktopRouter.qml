import QtQuick

/**
 * Desktop navigation state: the current web-style route, query parameters, derived active
 * media mode, and a browser-like history stack with navigate/replace/back/forward.
 */
QtObject {
    id: root
    property string route: "/music"
    property string mediaMode: "music"
    property var entries: ["/music"]
    property int historyIndex: 0
    /** Per history entry, what its page remembered; see `remember()`. */
    property var memories: [({})]

    readonly property var mediaTypes: ["music", "movies", "tv", "podcasts", "audiobooks", "concerts", "ebooks"]
    readonly property var mediaRoots: ({
        music: "/music", movies: "/movies", tv: "/tv",
        podcasts: "/podcasts", audiobooks: "/audiobooks", concerts: "/concerts", ebooks: "/reading"
    })
    readonly property string path: {
        const question = route.indexOf("?");
        return question >= 0 ? route.slice(0, question) : route;
    }
    readonly property string queryString: {
        const question = route.indexOf("?");
        return question >= 0 ? route.slice(question + 1) : "";
    }
    readonly property var query: parseQuery(queryString)
    readonly property bool canGoBack: historyIndex > 0
    readonly property bool canGoForward: historyIndex < entries.length - 1
    readonly property int historyLength: entries.length
    readonly property var history: entries

    /** Emitted before the route changes, while the page that is left still has its items. */
    signal leaving()

    onRouteChanged: syncMediaMode()
    Component.onCompleted: syncMediaMode()

    function normalizePath(value) {
        let text = String(value === undefined || value === null ? "" : value).trim();
        if (text.length === 0) text = "/music";
        if (text.charAt(0) !== "/") text = "/" + text;
        const question = text.indexOf("?");
        let pathPart = question >= 0 ? text.slice(0, question) : text;
        const queryPart = question >= 0 ? text.slice(question) : "";
        pathPart = pathPart.replace(/\/+/g, "/");
        if (pathPart.length > 1 && pathPart.charAt(pathPart.length - 1) === "/") {
            pathPart = pathPart.slice(0, -1);
        }
        return pathPart + queryPart;
    }

    function decodeComponent(value) {
        try {
            return decodeURIComponent(String(value).replace(/\+/g, " "));
        } catch (error) {
            return String(value);
        }
    }

    function parseQuery(text) {
        const result = {};
        if (!text || text.length === 0) return result;
        const parts = String(text).split("&");
        for (let i = 0; i < parts.length; ++i) {
            if (parts[i].length === 0) continue;
            const equals = parts[i].indexOf("=");
            const key = decodeComponent(equals >= 0 ? parts[i].slice(0, equals) : parts[i]);
            const value = equals >= 0 ? decodeComponent(parts[i].slice(equals + 1)) : "";
            if (key.length > 0) result[key] = value;
        }
        return result;
    }

    function queryStringOf(values) {
        if (!values) return "";
        const parts = [];
        const keys = Object.keys(values);
        for (let i = 0; i < keys.length; ++i) {
            const value = values[keys[i]];
            if (value === undefined || value === null) continue;
            parts.push(encodeURIComponent(keys[i]) + "=" + encodeURIComponent(String(value)));
        }
        return parts.length > 0 ? "?" + parts.join("&") : "";
    }

    function searchPath(text, scope) {
        return "/search" + queryStringOf({
            q: String(text === undefined || text === null ? "" : text).trim(),
            scope: scope || root.mediaMode
        });
    }

    function pathOf(value) {
        const text = String(value || "/music");
        const question = text.indexOf("?");
        return question >= 0 ? text.slice(0, question) : text;
    }

    /** The media type whose pages have this path, or an empty text. */
    function mediaOf(path) {
        const first = "/" + (String(path).split("/")[1] || "");
        return root.mediaTypes.find(media => root.mediaRoots[media] === first) || "";
    }

    function syncMediaMode() {
        const media = root.mediaOf(pathOf(root.route));
        if (media.length > 0 && root.mediaMode !== media) root.mediaMode = media;
    }

    /** Keeps a value with the current history entry, for the page Back or Forward returns to. */
    function remember(name, value) {
        root.memories[root.historyIndex][name] = value;
    }

    function recall(name) {
        return root.memories[root.historyIndex][name];
    }

    function navigate(value, replace) {
        const next = normalizePath(value);
        if (root.route === next) return;
        root.leaving();
        if (replace === true) {
            const nextEntries = root.entries.slice();
            if (nextEntries.length === 0) nextEntries.push(next);
            else nextEntries[root.historyIndex] = next;
            root.memories[root.historyIndex] = {};
            root.entries = nextEntries;
            root.route = next;
            return;
        }
        const nextEntries = root.entries.slice(0, root.historyIndex + 1);
        nextEntries.push(next);
        root.memories = root.memories.slice(0, root.historyIndex + 1).concat([({})]);
        root.entries = nextEntries;
        root.historyIndex = nextEntries.length - 1;
        root.route = next;
    }

    function replace(value) {
        root.navigate(value, true);
    }

    /** Goes back one entry, or `steps` entries when a page knows the one it was opened from. */
    function back(steps = 1) {
        if (steps < 1 || root.historyIndex < steps) return false;
        root.leaving();
        root.historyIndex -= steps;
        root.route = root.entries[root.historyIndex];
        return true;
    }

    function forward() {
        if (!root.canGoForward) return false;
        root.leaving();
        root.historyIndex += 1;
        root.route = root.entries[root.historyIndex];
        return true;
    }

    function switchMedia(media) {
        if (root.mediaTypes.indexOf(media) < 0) return false;
        root.navigate(root.mediaRoots[media] || "/music");
        return true;
    }

    function routeForMedia(media) {
        return root.mediaRoots[media] || "/music";
    }
}
