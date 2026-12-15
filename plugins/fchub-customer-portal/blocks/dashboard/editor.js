(function (wp) {
    const {createElement: el, Fragment, useEffect, useRef, useState} = wp.element;
    const {InnerBlocks, InspectorControls, useBlockProps} = wp.blockEditor;
    const {PanelBody, SelectControl, ToggleControl, TextControl, Button} = wp.components;
    const {__, sprintf} = wp.i18n;
    const domain = 'fchub-customer-portal';
    const {merge, update, move} = globalThis.fchubCustomerPortalSections;
    const widgets = ['greeting', 'active-subscriptions', 'recent-orders', 'downloads']
        .map(name => 'fchub-customer-portal/' + name);
    const allowedBlocks = ['core/heading', 'core/paragraph', 'core/buttons', 'core/group', 'core/columns', 'core/image', ...widgets];

    function useCatalogue() {
        const [catalogue, setCatalogue] = useState([]);
        const [status, setStatus] = useState('loading');
        useEffect(() => {
            const controller = new AbortController();
            let cancelled = false;
            wp.apiFetch({path: '/fchub-customer-portal/v1/nav-items', signal: controller.signal})
                .then(items => {
                    if (cancelled) return;
                    if (!Array.isArray(items)) throw new Error('Invalid navigation catalogue.');
                    setCatalogue(items);
                    setStatus('ready');
                })
                .catch(() => { if (!cancelled) setStatus('error'); });
            return () => { cancelled = true; controller.abort(); };
        }, []);
        return {catalogue, status};
    }

    function Sections({saved, onChange}) {
        const {catalogue, status} = useCatalogue();
        const dragging = useRef(null);
        const controls = useRef(new Map());
        const pendingFocus = useRef(null);
        const rows = merge(saved, catalogue);
        useEffect(() => {
            if (pendingFocus.current) {
                controls.current.get(pendingFocus.current)?.focus();
                pendingFocus.current = null;
            }
        });
        function labelFor(row) {
            return row.label || catalogue.find(item => item.key === row.key)?.label || row.key;
        }
        function reorder(from, to, direction) {
            const next = move(rows, from, to);
            if (next === rows) return;
            const row = next[to];
            const focusDirection = to === 0 ? 'down' : to === next.length - 1 ? 'up' : direction;
            pendingFocus.current = row.key + ':' + focusDirection;
            onChange(next);
            wp.a11y.speak(sprintf(__('%1$s moved to position %2$d of %3$d.', domain), labelFor(row), to + 1, next.length), 'polite');
        }
        function drop(event, to) {
            if (dragging.current === null) return;
            event.preventDefault();
            const from = rows.findIndex(row => row.key === dragging.current);
            dragging.current = null;
            reorder(from, to, 'up');
        }
        return el(PanelBody, {title: __('Sections', domain), initialOpen: true},
            status === 'loading' && el('p', {role: 'status'}, __('Loading navigation sections…', domain)),
            status === 'error' && el('p', {role: 'alert'}, __('Navigation sections could not be loaded. Saved sections are still available.', domain)),
            el('ul', {style: {listStyle: 'none', padding: 0}}, rows.map((row, index) => {
                const item = catalogue.find(candidate => candidate.key === row.key);
                const label = labelFor(row);
                return el('li', {
                    key: row.key,
                    'data-fcp-section-key': row.key,
                    draggable: true,
                    onDragStart: event => {
                        dragging.current = row.key;
                        event.stopPropagation();
                        event.dataTransfer.effectAllowed = 'move';
                        event.dataTransfer.setData('text/plain', row.key);
                    },
                    onDragEnd: () => { dragging.current = null; },
                    onDragOver: event => { if (dragging.current !== null) event.preventDefault(); },
                    onDrop: event => drop(event, index)
                },
                el(ToggleControl, {
                    label: sprintf(__('Show %s', domain), label), checked: row.visible !== false,
                    onChange: visible => onChange(update(rows, row.key, {visible}))
                }),
                el(TextControl, {
                    label: sprintf(__('%s label', domain), item?.label || row.key),
                    value: row.label || '', placeholder: item?.label || row.key,
                    help: !item && status === 'ready' ? __('Currently unavailable. Its saved settings are retained.', domain) : undefined,
                    onChange: value => onChange(update(rows, row.key, {label: value}))
                }),
                ...['up', 'down'].map(direction => el(Button, {
                    key: direction, variant: 'secondary',
                    'aria-label': sprintf(direction === 'up' ? __('Move %s up', domain) : __('Move %s down', domain), label),
                    disabled: direction === 'up' ? index === 0 : index === rows.length - 1,
                    ref: node => {
                        const key = row.key + ':' + direction;
                        if (node) controls.current.set(key, node);
                        else controls.current.delete(key);
                    },
                    onClick: () => reorder(index, index + (direction === 'up' ? -1 : 1), direction)
                }, direction === 'up' ? __('Move up', domain) : __('Move down', domain))));
            }))
        );
    }

    function Edit({attributes, setAttributes, clientId}) {
        const [isNewInsertion] = useState(() => {
            const {wasBlockJustInserted} = wp.data.select('core/block-editor');
            return wasBlockJustInserted(clientId, 'inserter_menu') || wasBlockJustInserted(clientId);
        });
        return el(Fragment, {},
            el(InspectorControls, {},
                el(PanelBody, {title: __('Layout', domain), initialOpen: true},
                    el(SelectControl, {
                        label: __('Navigation', domain), value: attributes.navigation || 'sidebar',
                        options: [{label: __('Sidebar', domain), value: 'sidebar'}, {label: __('Tabs', domain), value: 'tabs'}],
                        onChange: navigation => setAttributes({navigation})
                    }),
                    el(SelectControl, {
                        label: __('Density', domain), value: attributes.density || 'comfortable',
                        options: [{label: __('Comfortable', domain), value: 'comfortable'}, {label: __('Compact', domain), value: 'compact'}],
                        onChange: density => setAttributes({density})
                    })
                ),
                el(Sections, {saved: attributes.sections || [], onChange: sections => setAttributes({sections})})
            ),
            el('div', useBlockProps(),
                el('p', {}, __('Place this block on the FluentCart customer account page. Inner blocks form its home view.', domain)),
                el(InnerBlocks, {allowedBlocks, template: isNewInsertion ? widgets.map(name => [name]) : undefined})
            )
        );
    }

    wp.blocks.registerBlockType('fchub-customer-portal/dashboard', {
        edit: Edit,
        save() { return el(InnerBlocks.Content); }
    });
})(window.wp);
