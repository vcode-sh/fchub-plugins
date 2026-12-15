(function () {
    // Catalogue discovery is presentation only; callers persist rows after an explicit edit.
    function merge(saved, catalogue) {
        const rows = saved.slice();
        const keys = new Set(rows.map(row => row.key));
        for (const item of catalogue) {
            if (!keys.has(item.key)) {
                rows.push({key: item.key, visible: true});
                keys.add(item.key);
            }
        }
        return rows;
    }

    function update(rows, key, patch) {
        return rows.map(row => row.key === key ? {...row, ...patch} : row);
    }

    function move(rows, from, to) {
        if (!Number.isInteger(from) || !Number.isInteger(to) || from < 0 || to < 0 ||
            from >= rows.length || to >= rows.length || from === to) return rows;
        const result = rows.slice();
        const [row] = result.splice(from, 1);
        result.splice(to, 0, row);
        return result;
    }

    globalThis.fchubCustomerPortalSections = Object.freeze({merge, update, move});
})();
