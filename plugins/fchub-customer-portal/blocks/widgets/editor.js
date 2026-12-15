(function (wp) {
    const {createElement: el, Fragment} = wp.element;
    const {InspectorControls, useBlockProps} = wp.blockEditor;
    const {Disabled, PanelBody, RangeControl} = wp.components;
    const {__} = wp.i18n;
    const domain = 'fchub-customer-portal';
    const ServerSideRender = wp.serverSideRender.ServerSideRender || wp.serverSideRender.default || wp.serverSideRender;
    const definitions = [
        {name: 'greeting'},
        {name: 'active-subscriptions'},
        {name: 'recent-orders', count: 3, label: __('Orders to show', domain)},
        {name: 'downloads', count: 5, label: __('Downloads to show', domain)}
    ];

    function Loading() {
        return el('p', {role: 'status'}, __('Loading sample preview…', domain));
    }

    for (const definition of definitions) {
        const name = 'fchub-customer-portal/' + definition.name;
        wp.blocks.registerBlockType(name, {
            edit({attributes, setAttributes}) {
                return el(Fragment, {},
                    definition.count && el(InspectorControls, {},
                        el(PanelBody, {title: __('Content', domain), initialOpen: true},
                            el(RangeControl, {
                                label: definition.label, value: attributes.count ?? definition.count, min: 1, max: 10,
                                onChange: value => {
                                    const count = Number.isFinite(value) ? Math.max(1, Math.min(10, Math.trunc(value))) : definition.count;
                                    setAttributes({count});
                                }
                            })
                        )
                    ),
                    el('div', useBlockProps(),
                        el('p', {}, __('Sample customer preview', domain)),
                        el(Disabled, {}, el(ServerSideRender, {block: name, attributes, LoadingResponsePlaceholder: Loading}))
                    )
                );
            },
            save() { return null; }
        });
    }
})(window.wp);
