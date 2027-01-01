import QtQuick

/**
 * A server for page tests. `routes` maps "/path" or "METHOD /path" to the answer's `data`, to a function of the
 * query and the body that returns it, or to a `refusal`. Every request is recorded in `requests`.
 */
QtObject {
    id: root
    property var routes: ({})
    property var requests: []
    /** While true, answers wait until `release()`. */
    property bool hold: false
    /** The routes whose answers wait until `release()`, while all others come at once. */
    property var slow: []
    property var held: []

    /** The page's super-admin account. */
    readonly property QtObject superAdmin: QtObject {
        property bool isAdmin: true
        property bool isSuperAdmin: true
    }
    readonly property QtObject admin: QtObject {
        property bool isAdmin: true
        property bool isSuperAdmin: false
    }
    /** A live session that is current. Give it to a loaded page with `watch(page)`, then announce with `changed()`. */
    readonly property QtObject live: QtObject {
        id: session
        property string state: "current"
        property bool ready: true
        property var families: ["activity", "marks", "catalog", "libraries", "admin-runtime", "admin-jobs", "admin-metadata",
            "admin-media", "admin-security", "admin-users", "admin-alerts", "admin-settings", "radio"]
        signal changed(var families)
        function isFamily(name) { return session.families.indexOf(name) >= 0 }
    }

    function refusal(status, error) { return { ok: false, status: status, data: null, error: error } }

    /** Connects every live read below `item` to `live`. */
    function watch(item) {
        if (item.families !== undefined && item.live !== undefined) item.live = root.live
        for (const child of item.children) root.watch(child)
    }

    /** An answer that has `meta` beside its `data`. */
    function page(data, meta) { return { ok: true, status: 200, data: { data: data, meta: meta }, error: "" } }

    function send(method, path, body, query, callback) {
        const kept = JSON.parse(JSON.stringify({ method: method, path: path, body: body, query: query }))
        root.requests = root.requests.concat([kept])
        let route = root.routes[method + " " + path]
        if (route === undefined) route = root.routes[path]
        if (typeof route === "function") route = route(kept.query, kept.body)
        const answer = route && route.ok !== undefined ? route
            : { ok: true, status: 200, data: { data: route === undefined ? null : route }, error: "" }
        const copy = JSON.parse(JSON.stringify(answer))
        if (root.hold || root.slow.includes(path)) root.held.push(() => callback(copy))
        else callback(copy)
    }

    function release() {
        const answers = root.held
        root.held = []
        root.hold = false
        root.slow = []
        for (const answer of answers) answer()
    }

    function calls(method, path) {
        return root.requests.filter(request => request.method === method && request.path === path)
    }
    function reads(path) { return root.calls("GET", path).length }
    function last(method, path) {
        const calls = root.calls(method, path)
        return calls.length > 0 ? calls[calls.length - 1] : null
    }

    function request(method, path, body, query, callback) { root.send(method, path, body || {}, query || {}, callback) }
    function get(path, callback) { root.send("GET", path, {}, {}, callback) }
    function getWithQuery(path, query, callback) { root.send("GET", path, {}, query, callback) }
    function post(path, body, callback) { root.send("POST", path, body, {}, callback) }
    function postWithQuery(path, body, query, callback) { root.send("POST", path, body, query, callback) }
    function put(path, body, callback) { root.send("PUT", path, body, {}, callback) }
    function patch(path, body, callback) { root.send("PATCH", path, body, {}, callback) }
    function remove(path, body, callback) { root.send("DELETE", path, body, {}, callback) }
    function removeWithQuery(path, body, query, callback) { root.send("DELETE", path, body, query, callback) }
}
