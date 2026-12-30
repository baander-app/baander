pragma Singleton
import QtQuick

/** Finds where an arrow key leads on a page whose controls stand in no grid. */
QtObject {
    id: root

    function isSideways(key: int): bool {
        return key === Qt.Key_Left || key === Qt.Key_Right;
    }

    /** The one of `items` with the focus. One that has gone out of sight keeps it, and is none. */
    function focused(items: var): Item {
        return items.find(item => item && item.visible && item.activeFocus) ?? null;
    }

    function boxOf(item: Item): rect {
        return item.mapToItem(null, 0, 0, item.width, item.height);
    }

    /** How far two spans are apart, 0 where they overlap. */
    function gap(from1: real, to1: real, from2: real, to2: real): real {
        return Math.max(0, from1 - to2, from2 - to1);
    }

    /**
     * The one of `items` that the arrow leads to from `from`, or null. What stands in the same line wins over what is
     * nearer but beside it. With `inLine` an arrow to the side leaves the line for nothing.
     */
    function next(from: Item, items: var, key: int, inLine = false): Item {
        const sideways = root.isSideways(key);
        if (from === null || !sideways && key !== Qt.Key_Up && key !== Qt.Key_Down) return null;
        const forward = key === Qt.Key_Right || key === Qt.Key_Down;
        const start = root.boxOf(from);
        let best = null, least = Infinity;
        for (const item of items) {
            if (item === from || !item || !item.visible || !item.enabled) continue;
            const box = root.boxOf(item);
            const [low, high, startLow, startHigh] = sideways ? [box.left, box.right, start.left, start.right] : [box.top, box.bottom, start.top, start.bottom];
            const middle = (low + high) / 2;
            if (forward ? middle <= startHigh : middle >= startLow) continue;
            const ahead = Math.max(0, forward ? low - startHigh : startLow - high);
            const beside = sideways ? root.gap(box.top, box.bottom, start.top, start.bottom) : root.gap(box.left, box.right, start.left, start.right);
            if (sideways && beside > 0 && (inLine || ahead === 0)) continue;
            const aside = sideways ? Math.abs(box.top + box.bottom - start.top - start.bottom) : Math.abs(box.left + box.right - start.left - start.right);
            // The last term only decides between two that are equally near.
            const distance = (sideways && beside > 0 ? 10000 : 0) + 3 * ahead + 2 * beside + aside / 1000;
            if (distance < least) [best, least] = [item, distance];
        }
        return best;
    }
}
