import QtQuick

/**
 * Thin QML wrapper around the desktopApi bridge with the bridge's response map contract.
 * Screens pass an injectable `api`; when it is absent every request answers a local failure
 * so the screen shows its error state instead of crashing.
 */
QtObject {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var lifetime: ({ alive: true })

    readonly property bool available: root.api !== null && root.api !== undefined

    Component.onDestruction: root.lifetime.alive = false

    function failure(message, code) {
        return {
            ok: false,
            status: 0,
            data: null,
            error: message || "The request failed.",
            errorCode: code || "bridge_unavailable",
            errorReason: "",
            retryAfterSeconds: 0,
            networkError: true
        };
    }

    function cleanQuery(query) {
        const result = {};
        if (!query) return result;
        const keys = Object.keys(query);
        for (let i = 0; i < keys.length; ++i) {
            const value = query[keys[i]];
            if (value === undefined || value === null || value === "") continue;
            result[keys[i]] = value;
        }
        return result;
    }

    function guarded(callback) {
        const lifetime = root.lifetime;
        return function(response) {
            if (typeof callback !== "function" || !lifetime.alive) return;
            callback(response && typeof response === "object" ? response : root.failure("The request returned no response."));
        };
    }

    function invoke(method, path, body, query, callback) {
        const done = root.guarded(callback);
        if (!root.available) {
            done(root.failure("The music API is not available."));
            return;
        }
        const verb = String(method || "GET").toUpperCase();
        const payload = body && typeof body === "object" ? body : {};
        const params = root.cleanQuery(query);
        const hasQuery = Object.keys(params).length > 0;
        try {
            if (verb === "GET") {
                if (typeof root.api.getWithQuery === "function") root.api.getWithQuery(path, params, done);
                else if (typeof root.api.get === "function") root.api.get(path, done);
                else root.api.request("GET", path, {}, params, done);
            } else if (verb === "POST") {
                if (hasQuery && typeof root.api.postWithQuery === "function") root.api.postWithQuery(path, payload, params, done);
                else if (typeof root.api.post === "function") root.api.post(path, payload, done);
                else root.api.request("POST", path, payload, params, done);
            } else if (verb === "PUT") {
                if (hasQuery && typeof root.api.putWithQuery === "function") root.api.putWithQuery(path, payload, params, done);
                else if (typeof root.api.put === "function") root.api.put(path, payload, done);
                else root.api.request("PUT", path, payload, params, done);
            } else if (verb === "PATCH") {
                if (hasQuery && typeof root.api.patchWithQuery === "function") root.api.patchWithQuery(path, payload, params, done);
                else if (typeof root.api.patch === "function") root.api.patch(path, payload, done);
                else root.api.request("PATCH", path, payload, params, done);
            } else if (verb === "DELETE") {
                if (hasQuery && typeof root.api.removeWithQuery === "function") root.api.removeWithQuery(path, payload, params, done);
                else if (typeof root.api.remove === "function") root.api.remove(path, payload, done);
                else if (typeof root.api.del === "function") root.api.del(path, payload, done);
                else root.api.request("DELETE", path, payload, params, done);
            } else {
                root.api.request(verb, path, payload, params, done);
            }
        } catch (error) {
            done(root.failure(String(error), "request_failed"));
        }
    }

    function get(path, query, callback) { root.invoke("GET", path, {}, query, callback); }
    function post(path, body, callback) { root.invoke("POST", path, body, {}, callback); }
    function put(path, body, callback) { root.invoke("PUT", path, body, {}, callback); }
    function patch(path, body, callback) { root.invoke("PATCH", path, body, {}, callback); }
    function remove(path, callback) { root.invoke("DELETE", path, {}, {}, callback); }

    /** Posts one local image under `fieldName`; the bridge refuses a file the server would refuse. */
    function upload(path, fieldName, fileUrl, callback) {
        const done = root.guarded(callback);
        if (root.available) root.api.upload(path, fieldName, fileUrl, done);
        else done(root.failure("The music API is not available."));
    }

    function ok(response) {
        return !!response && response.ok === true;
    }

    /** The API envelope payload: response.data.data when the response is wrapped in data. */
    function payload(response) {
        if (!root.ok(response)) return null;
        const body = response.data;
        if (body && typeof body === "object" && body.data !== undefined) return body.data;
        return body;
    }

    function meta(response) {
        const body = response && response.data;
        if (body && typeof body === "object" && body.meta && typeof body.meta === "object") return body.meta;
        return {};
    }

    function errorMessage(response, fallback) {
        if (response && response.error) {
            const text = String(response.error);
            const retry = response.retryAfterSeconds ? Number(response.retryAfterSeconds) : 0;
            return retry > 0 ? text + " Try again in " + retry + " seconds." : text;
        }
        if (response && response.status) return (fallback || "The request failed.") + " (status " + response.status + ")";
        return fallback || "The request failed.";
    }

    function arrayOf(value) {
        return Array.isArray(value) ? value : [];
    }

    /** `rows` with the new values of `item`. */
    function withSaved(rows, item) {
        return rows.map(row => row && row.publicId === item.publicId ? Object.assign({}, row, item) : row);
    }

    /** Merges the new values of `item` into the list `target[name]`. A list without the item keeps its rows. */
    function updateSaved(target, name, item) {
        if (target[name].some(row => row && row.publicId === item.publicId)) target[name] = root.withSaved(target[name], item);
    }
}
