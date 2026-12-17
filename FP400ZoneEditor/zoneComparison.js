/* This view has no command transport. Selecting a zone never writes to the sensor. */
function createZoneComparison(element, text, redraw) {
    'use strict';

    const changes = {
        missing: 'Missing on sensor', sensor_only: 'Only on sensor', mask: 'Mask changed',
        enabled: 'Enabled state changed', label: 'Name changed'
    };
    const mounting = {
        mode: 'Mounting type', side: 'Wall position', height: 'Mounting height',
        editor_mode: 'Mounting in the editor', direction: 'Direction'
    };
    const legend = {
        both: ['•', 'In both masks'],
        added: ['+', 'Would be added'],
        removed: ['−', 'Would be removed'],
        kept: ['◆', 'Only on sensor, kept'],
        empty: ['', 'Outside both masks']
    };
    const zoneName = id => text('Zone') + ' ' + id;
    const date = value => new Date(value).toLocaleString(document.documentElement.lang);
    const fieldList = fields => fields.map(key => text(mounting[key])).join(', ');
    const positions = {wall: 'Wall mounting', ceiling: 'Ceiling mounting', left_corner: 'Left corner', right_corner: 'Right corner'};
    const describe = value => typeof value === 'number' ? value + ' mm' : text(positions[value]);
    let entries = [];
    let active = null;

    function display(entry, focus) {
        active = entry;
        for (const item of entries) item.button.setAttribute('aria-pressed', String(item === entry));
        const {zone_id, saved, current} = entry.row;
        const cells = FP400Grid.compareMasks(saved?.mask_hex, current?.mask_hex);
        const counts = {both: 0, added: 0, removed: 0, kept: 0, empty: 0};
        element('comparisonZone').textContent = [zoneName(zone_id), saved?.label || current?.label].filter(Boolean).join(' · ');
        element('comparisonGrid').replaceChildren(...cells.map(kind => {
            counts[kind]++;
            const cell = document.createElement('span');
            cell.dataset.cell = kind;
            cell.textContent = legend[kind][0];
            return cell;
        }));
        const kinds = saved ? ['both', 'added', 'removed', 'empty'] : ['kept', 'empty'];
        element('comparisonLegend').replaceChildren(...kinds.map(kind => {
            const item = document.createElement('li');
            const symbol = document.createElement('i');
            symbol.dataset.cell = kind;
            symbol.setAttribute('aria-hidden', 'true');
            symbol.textContent = legend[kind][0];
            item.append(symbol, text(legend[kind][1]) + ' · ' + counts[kind]);
            return item;
        }));
        if (focus) element('comparisonMap').focus();
    }

    function updateCount() {
        const count = entries.filter(entry => entry.check.checked).length;
        element('comparisonCount').textContent = text('Selected zones: {count}').replace('{count}', count);
        element('clearComparison').disabled = count === 0;
        redraw();
    }

    function select(filter) {
        for (const {row, check} of entries) check.checked = !check.disabled && filter(row);
        updateCount();
    }

    function zoneCell(zone, heading) {
        const cell = document.createElement('td');
        cell.dataset.heading = text(heading);
        cell.textContent = zone
            ? [zone.label || '—', text(zone.enabled ? 'Active' : 'Inactive'),
                text('{count} cells').replace('{count}', FP400Grid.decode(zone.mask_hex).size)].join('\n')
            : text('Missing');
        return cell;
    }

    function makeEntry(row) {
        const tr = document.createElement('tr');
        const th = document.createElement('th');
        th.scope = 'row';
        const label = document.createElement('label');
        const check = document.createElement('input');
        check.type = 'checkbox';
        check.disabled = !row.saved || !row.changes.length;
        check.addEventListener('change', updateCount);
        check.setAttribute('aria-label', zoneName(row.zone_id));
        label.append(check, String(row.zone_id));
        th.append(label);
        const result = document.createElement('td');
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = row.changes.map(key => text(changes[key])).join(' · ') || text('Identical');
        button.setAttribute('aria-label', [zoneName(row.zone_id), button.textContent, text('Show mask')].join(' · '));
        const entry = {row, tr, button, check};
        button.addEventListener('click', () => display(entry, true));
        result.append(button);
        tr.append(th, zoneCell(row.saved, 'Backup'), zoneCell(row.current, 'Sensor'), result);
        return entry;
    }

    function show(data) {
        element('comparisonMeta').textContent = [
            text('Backup') + ' · ' + date(data.created), data.comment,
            text('Read directly') + ' · ' + date(data.checked)
        ].filter(Boolean).join('\n');
        const warnings = [];
        if (data.foreign) warnings.push(text('This backup is from another FP400.'));
        if (data.mountingChanges.length) {
            warnings.push(text('Different mounting or direction') + ' · ' + text('Backup') + ' → ' + text('Sensor'));
            for (const key of data.mountingChanges) {
                const field = text(mounting[key]);
                warnings.push(key === 'direction' ? field : field + ' · ' + describe(data.savedMounting[key]) + ' → ' + describe(data.currentMounting[key]));
            }
        }
        element('comparisonWarning').textContent = warnings.join('\n');
        element('comparisonWarning').hidden = !warnings.length;
        element('comparisonUnknown').textContent = text('No comparable data') + ' · ' + fieldList(data.mountingUnknown);
        element('comparisonUnknown').hidden = !data.mountingUnknown.length;

        active = null;
        entries = data.rows.map(makeEntry);
        element('comparisonRows').replaceChildren(...entries.map(entry => entry.tr));
        const differences = entries.filter(entry => entry.row.changes.length);
        const missing = differences.filter(entry => !entry.row.current);
        const extra = differences.filter(entry => !entry.row.saved);
        element('comparisonLayout').hidden = !entries.length;
        element('comparisonSummary').textContent = !entries.length ? text('Both zone lists are empty.')
            : !differences.length ? text('All zones match.')
                : text('Differences: {count} · Missing: {missing} · Only on sensor: {extra}')
                    .replace('{count}', differences.length).replace('{missing}', missing.length).replace('{extra}', extra.length);
        element('selectMissing').disabled = !missing.length;
        element('selectChanged').disabled = !entries.some(entry => !entry.check.disabled);
        updateCount();
        // Inspect one mask initially. No checkbox is selected.
        if (entries.length) display(differences[0] || entries[0], false);
    }

    element('selectMissing').addEventListener('click', () => select(row => !row.current));
    element('selectChanged').addEventListener('click', () => select(() => true));
    element('clearComparison').addEventListener('click', () => select(() => false));
    element('backToZones').addEventListener('click', () => active?.button.focus());
    return {show, selected: () => entries.filter(entry => entry.check.checked && !entry.check.disabled).map(entry => entry.row)};
}
