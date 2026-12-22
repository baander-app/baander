pragma Singleton
import QtQuick

/** Random version 4 UUIDs, for the request IDs the server uses to recognise a repeated command. */
QtObject {
    function create() {
        return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, function(place) {
            const digit = Math.floor(Math.random() * 16);
            return (place === "x" ? digit : ((digit & 0x3) | 0x8)).toString(16);
        });
    }
}
