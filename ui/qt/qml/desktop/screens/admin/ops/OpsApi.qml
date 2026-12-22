import QtQuick
import Baander.DesktopTheme

/**
 * Thin request layer over DesktopApi. Uses the injected bridge or the desktopApi context
 * property, and answers a failed response map when no bridge is available.
 */
QtObject {
    id: root

    property var api: null
    readonly property var lifetime: ({ alive: true })

    Component.onDestruction: root.lifetime.alive = false

    // The answer to a tab that was closed meanwhile would run in a context that is gone.
    function _guarded(callback) {
        const lifetime = root.lifetime
        return response => { if (lifetime.alive && typeof callback === "function") callback(response) }
    }

    function _target() {
        if (root.api !== null && root.api !== undefined) return root.api
        if (typeof desktopApi !== "undefined" && desktopApi !== null) return desktopApi
        return null
    }

    function _respond(callback, response) {
        Qt.callLater(function() { callback(response) })
    }

    function _hasKeys(object) {
        if (object === null || object === undefined) return false
        return Object.keys(object).length > 0
    }

    function call(method, path, body, query, done) {
        const callback = root._guarded(done)
        const target = root._target()
        const verb = String(method || "GET").toUpperCase()
        const requestBody = body || {}
        const requestQuery = query || {}
        if (target === null) {
            root._respond(callback, {
                ok: false, status: 0, data: null,
                error: "API bridge is unavailable.", errorCode: "no_api", errorReason: "",
                retryAfterSeconds: 0, networkError: true
            })
            return -1
        }
        if (typeof target.request === "function") {
            return target.request(verb, path, requestBody, requestQuery, callback)
        }
        const lower = verb.toLowerCase()
        if (lower === "get") {
            if (root._hasKeys(requestQuery) && typeof target.getWithQuery === "function")
                return target.getWithQuery(path, requestQuery, callback)
            if (typeof target.get === "function") return target.get(path, callback)
        } else if (lower === "post") {
            if (root._hasKeys(requestQuery) && typeof target.postWithQuery === "function")
                return target.postWithQuery(path, requestBody, requestQuery, callback)
            if (typeof target.post === "function") return target.post(path, requestBody, callback)
        } else if (lower === "put") {
            if (root._hasKeys(requestQuery) && typeof target.putWithQuery === "function")
                return target.putWithQuery(path, requestBody, requestQuery, callback)
            if (typeof target.put === "function") return target.put(path, requestBody, callback)
        } else if (lower === "patch") {
            if (root._hasKeys(requestQuery) && typeof target.patchWithQuery === "function")
                return target.patchWithQuery(path, requestBody, requestQuery, callback)
            if (typeof target.patch === "function") return target.patch(path, requestBody, callback)
        } else if (lower === "delete") {
            if (root._hasKeys(requestQuery) && typeof target.removeWithQuery === "function")
                return target.removeWithQuery(path, {}, requestQuery, callback)
            if (typeof target.del === "function") return target.del(path, {}, callback)
            if (typeof target.remove === "function") return target.remove(path, {}, callback)
        }
        root._respond(callback, {
            ok: false, status: 0, data: null,
            error: "The API bridge does not support " + verb + ".", errorCode: "unsupported_method",
            errorReason: "", retryAfterSeconds: 0, networkError: false
        })
        return -1
    }

    function get(path, query, callback) {
        return call("GET", path, {}, query || {}, callback)
    }

    function post(path, body, query, callback) {
        return call("POST", path, body || {}, query || {}, callback)
    }

    function put(path, body, query, callback) {
        return call("PUT", path, body || {}, query || {}, callback)
    }

    function patch(path, body, query, callback) {
        return call("PATCH", path, body || {}, query || {}, callback)
    }

    function remove(path, query, callback) {
        return call("DELETE", path, {}, query || {}, callback)
    }
}
