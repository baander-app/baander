pragma Singleton
import QtQuick

/** Finds again in a list that was read anew what had the focus. */
QtObject {
    id: root

    /** What names an item of a list or what its tile was made of. Empty for one that nothing names. */
    function keyOf(item): string {
        const source = item?.source ?? item;
        return String(item?.publicId ?? item?.id ?? source?.publicId ?? source?.videoId ?? source?.slug ?? "");
    }

    /** Where `items` has what stood at `index` of `before`. When that is gone, or nobody knows, it is the same place. */
    function placeOf(before: var, index: int, items: var): int {
        const key = root.keyOf(before?.[index]);
        if (key.length === 0 || root.keyOf(items?.[index]) === key) return index;
        const place = Array.from(items ?? []).findIndex(item => root.keyOf(item) === key);
        return place < 0 ? index : place;
    }
}
