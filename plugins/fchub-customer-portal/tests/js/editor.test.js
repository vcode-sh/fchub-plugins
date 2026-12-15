import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

// This harness checks component actions and effects, not Gutenberg DOM or persistence.
function harness({apiFetch = () => new Promise(() => {}), ssr = 'named', insertion = {clientIds: []}} = {}) {
    const blocks = new Map();
    const effects = [];
    const instances = new Map();
    const insertionChecks = [];
    let slots = [];
    let cursor = 0;
    const wp = {
        element: {
            createElement: (type, props, ...children) => ({type, props: props || {}, children: children.flat().filter(value => value !== false && value != null)}),
            Fragment: 'Fragment',
            useState(initial) {
                const index = cursor++;
                const state = slots[index] ??= {value: typeof initial === 'function' ? initial() : initial};
                return [state.value, value => { state.value = value; }];
            },
            useRef(initial) {
                const index = cursor++;
                slots[index] ??= {current: initial};
                return slots[index];
            },
            useEffect(callback, deps) {
                const index = cursor++;
                const instance = slots;
                const previous = instance[index];
                if (!previous || !deps || deps.some((value, i) => value !== previous.deps[i])) {
                    effects.push(() => {
                        previous?.cleanup?.();
                        instance[index] = {deps, cleanup: callback()};
                    });
                }
            }
        },
        blockEditor: {InnerBlocks: Object.assign(() => {}, {Content: 'InnerBlocks.Content'}), InspectorControls: 'InspectorControls', useBlockProps: () => ({className: 'native-block'})},
        components: Object.fromEntries(['PanelBody', 'SelectControl', 'ToggleControl', 'TextControl', 'Button', 'Disabled', 'RangeControl'].map(name => [name, name])),
        i18n: {
            __: text => text,
            sprintf: (text, ...values) => {
                let next = 0;
                return text.replace(/%(?:(\d+)\$)?[sd]/g, (_, index) => values[index ? Number(index) - 1 : next++]);
            }
        },
        blocks: {registerBlockType: (name, settings) => blocks.set(name, settings)},
        data: {select: store => {
            assert.equal(store, 'core/block-editor');
            return {wasBlockJustInserted: (clientId, source) => {
                insertionChecks.push([clientId, source]);
                return insertion.clientIds?.includes(clientId) && insertion.source === source;
            }};
        }},
        apiFetch,
        a11y: {speak: (...args) => announcements.push(args)}
    };
    const announcements = [];
    const component = () => {};
    wp.serverSideRender = ssr === 'named' ? {ServerSideRender: component} : ssr === 'default' ? {default: component} : component;
    const context = vm.createContext({window: {wp}, AbortController});
    for (const file of ['dashboard/sections.js', 'dashboard/editor.js', 'widgets/editor.js']) {
        vm.runInContext(readFileSync(new URL('../../blocks/' + file, import.meta.url), 'utf8'), context);
    }
    return {
        wp, blocks, announcements, component, insertion, insertionChecks,
        render: (edit, props) => {
            if (!instances.has(edit)) instances.set(edit, []);
            slots = instances.get(edit);
            cursor = 0;
            return edit(props);
        },
        flush: () => { while (effects.length) effects.shift()(); },
        cleanup: () => { for (const instance of instances.values()) for (const slot of instance) slot?.cleanup?.(); }
    };
}
function nodes(tree, type) {
    if (!tree || typeof tree !== 'object') return [];
    return [...(tree.type === type ? [tree] : []), ...tree.children.flatMap(child => nodes(child, type))];
}
const plain = value => JSON.parse(JSON.stringify(value));
const tick = () => new Promise(resolve => setImmediate(resolve));
const dashboard = 'fchub-customer-portal/dashboard';
function sectionComponent(h, attributes, changes) {
    const tree = h.render(h.blocks.get(dashboard).edit, {clientId: 'saved-dashboard', attributes, setAttributes: change => changes.push(change)});
    return nodes(tree, 'InspectorControls')[0].children.find(child => typeof child.type === 'function');
}

test('parent keeps live children, native enum controls, new-insertion template and original save', () => {
    const h = harness({insertion: {clientIds: ['new-dashboard'], source: 'inserter_menu'}});
    const changes = [];
    const block = h.blocks.get(dashboard);
    const tree = h.render(block.edit, {clientId: 'new-dashboard', attributes: {navigation: 'tabs', density: 'compact', sections: []}, setAttributes: change => changes.push(change)});
    const controls = nodes(tree, 'SelectControl');
    assert.deepEqual(controls.map(control => control.props.value), ['tabs', 'compact']);
    controls[0].props.onChange('sidebar');
    controls[1].props.onChange('comfortable');
    assert.deepEqual(plain(changes), [{navigation: 'sidebar'}, {density: 'comfortable'}]);
    const inner = nodes(tree, h.wp.blockEditor.InnerBlocks)[0];
    assert.deepEqual(plain(inner.props.template), ['greeting', 'active-subscriptions', 'recent-orders', 'downloads'].map(name => ['fchub-customer-portal/' + name]));
    for (const name of ['core/heading', 'core/paragraph', 'core/buttons', 'core/group', 'core/columns', 'core/image']) assert.ok(inner.props.allowedBlocks.includes(name));
    assert.equal(block.save().type, h.wp.blockEditor.InnerBlocks.Content);
    assert.equal(nodes(tree, h.component).length, 0);
});

test('saved empty dashboards never receive a default template, even after later insertion changes', () => {
    const h = harness();
    const edit = h.blocks.get(dashboard).edit;
    const props = {clientId: 'saved-empty', attributes: {sections: []}, setAttributes: () => assert.fail('Opening an empty Home must not write attributes')};
    let tree = h.render(edit, props);
    assert.equal(nodes(tree, h.wp.blockEditor.InnerBlocks)[0].props.template, undefined);
    h.insertion.clientIds = ['saved-empty'];
    h.insertion.source = 'inserter_menu';
    tree = h.render(edit, props);
    assert.equal(nodes(tree, h.wp.blockEditor.InnerBlocks)[0].props.template, undefined);
});

test('new insertion detection matches menu and undefined sources once per editor mount', () => {
    for (const source of ['inserter_menu', undefined]) {
        const h = harness({insertion: {clientIds: ['new-dashboard'], source}});
        const edit = h.blocks.get(dashboard).edit;
        const props = {clientId: 'new-dashboard', attributes: {}, setAttributes: () => {}};
        let tree = h.render(edit, props);
        const initialTemplate = nodes(tree, h.wp.blockEditor.InnerBlocks)[0].props.template;
        assert.equal(initialTemplate.length, 4);
        assert.equal(h.insertionChecks[0][1], 'inserter_menu');
        if (source === undefined) assert.equal(h.insertionChecks[1][1], undefined);
        const checks = h.insertionChecks.length;
        h.insertion.clientIds = ['child-widget'];
        h.insertion.source = undefined;
        tree = h.render(edit, props);
        assert.deepEqual(plain(nodes(tree, h.wp.blockEditor.InnerBlocks)[0].props.template), plain(initialTemplate));
        assert.equal(h.insertionChecks.length, checks);
    }
});

test('catalogue arrival never writes preferences; explicit edit retains absent records', async () => {
    let resolve;
    const requests = [];
    const h = harness({apiFetch: request => { requests.push(request); return new Promise(done => { resolve = done; }); }});
    const saved = [{key: 'addon', label: 'Keep', visible: false, extra: 7}];
    const changes = [];
    const section = sectionComponent(h, {sections: saved}, changes);
    let tree = h.render(section.type, section.props);
    assert.equal(nodes(tree, 'p')[0].props.role, 'status');
    h.flush();
    resolve([{key: 'dashboard', label: 'Dashboard'}]);
    await tick();
    tree = h.render(section.type, section.props);
    h.flush();
    assert.equal(requests[0].path, '/fchub-customer-portal/v1/nav-items');
    assert.equal(changes.length, 0);
    assert.deepEqual(nodes(tree, 'li').map(row => row.props['data-fcp-section-key']), ['addon', 'dashboard']);
    assert.match(nodes(tree, 'TextControl')[0].props.help, /unavailable/);
    assert.equal(nodes(tree, 'ToggleControl')[1].props.checked, true);
    nodes(tree, 'TextControl')[0].props.onChange('');
    assert.deepEqual(plain(changes), [{sections: [{...saved[0], label: ''}, {key: 'dashboard', visible: true}]}]);
    tree = h.render(section.type, {...section.props, saved: changes[0].sections});
    nodes(tree, 'ToggleControl')[0].props.onChange(true);
    assert.deepEqual(plain(changes[1].sections), [{...saved[0], label: '', visible: true}, {key: 'dashboard', visible: true}]);
    h.cleanup();
    assert.equal(requests[0].signal.aborted, true);
});

test('failed and cancelled catalogue requests preserve saved preferences', async () => {
    for (const outcome of ['error', 'cancelled-error', 'cancelled-success']) {
        const cancelled = outcome !== 'error';
        let resolve;
        let reject;
        let request;
        const h = harness({apiFetch: input => { request = input; return new Promise((done, fail) => { resolve = done; reject = fail; }); }});
        const changes = [];
        const section = sectionComponent(h, {sections: [{key: 'addon', extra: 9}]}, changes);
        h.render(section.type, section.props);
        h.flush();
        if (cancelled) h.cleanup();
        if (outcome === 'cancelled-success') resolve([{key: 'dashboard', label: 'Dashboard'}]);
        else reject(new Error('Unavailable'));
        await tick();
        const tree = h.render(section.type, section.props);
        assert.equal(changes.length, 0);
        assert.equal(nodes(tree, 'li').length, 1);
        assert.equal(nodes(tree, 'p')[0].props.role, cancelled ? 'status' : 'alert');
        assert.equal(request.signal.aborted, cancelled);
        h.cleanup();
    }
});

test('keyboard moves and local drag share complete-record ordering with focus and announcements', () => {
    const h = harness();
    const saved = [{key: 'orders', extra: 1}, {key: 'addon', label: 'Extra', visible: false, extra: 2}, {key: 'dashboard'}];
    const changes = [];
    const section = sectionComponent(h, {sections: saved}, changes);
    let tree = h.render(section.type, section.props);
    h.flush();
    const buttons = nodes(tree, 'Button');
    assert.equal(buttons[0].props.disabled, true);
    assert.equal(buttons.at(-1).props.disabled, true);
    assert.equal(buttons[2].props['aria-label'], 'Move Extra up');
    buttons[2].props.onClick();
    assert.deepEqual(plain(changes[0].sections), [saved[1], saved[0], saved[2]]);
    tree = h.render(section.type, {...section.props, saved: changes[0].sections});
    let focused;
    for (const button of nodes(tree, 'Button')) button.props.ref({focus: () => { focused = button.props['aria-label']; }});
    h.flush();
    assert.equal(focused, 'Move Extra down');
    assert.deepEqual(h.announcements[0], ['Extra moved to position 1 of 3.', 'polite']);
    let prevented = 0;
    const event = {preventDefault: () => { prevented++; }, stopPropagation() {}, dataTransfer: {setData() {}}};
    const rows = nodes(tree, 'li');
    rows[2].props.onDrop(event);
    assert.equal(changes.length, 1, 'foreign drag payloads cannot reorder sections');
    rows[0].props.onDragStart(event);
    rows[2].props.onDrop(event);
    assert.deepEqual(plain(changes[1].sections), [saved[0], saved[2], saved[1]]);
    assert.deepEqual(h.announcements[1], ['Extra moved to position 3 of 3.', 'polite']);
    assert.equal(prevented, 1);
    rows[0].props.onDragStart(event);
    rows[0].props.onDragEnd();
    rows[1].props.onDrop(event);
    assert.equal(changes.length, 2, 'a finished drag cannot be reused');
    h.cleanup();
});

test('four widget previews resolve public SSR exports, stay inert and expose only bounded counts', () => {
    for (const ssr of ['named', 'default', 'callable']) {
        const h = harness({ssr});
        for (const [name, defaultCount] of [['greeting', null], ['active-subscriptions', null], ['recent-orders', 3], ['downloads', 5]]) {
            const blockName = 'fchub-customer-portal/' + name;
            const block = h.blocks.get(blockName);
            const changes = [];
            const attributes = {style: {color: {text: '#fff'}}};
            const tree = block.edit({attributes, setAttributes: change => changes.push(change)});
            const disabled = nodes(tree, 'Disabled')[0];
            const preview = nodes(disabled, h.component)[0];
            assert.equal(preview.props.block, blockName);
            assert.equal(preview.props.attributes, attributes);
            assert.equal(preview.props.skipBlockSupportAttributes, undefined);
            const loading = preview.props.LoadingResponsePlaceholder();
            assert.equal(loading.props.role, 'status');
            assert.equal(typeof loading.children[0], 'string');
            const count = nodes(tree, 'RangeControl');
            assert.equal(count.length, defaultCount === null ? 0 : 1);
            if (defaultCount !== null) {
                assert.equal(count[0].props.value, defaultCount);
                assert.equal(count[0].props.min, 1);
                assert.equal(count[0].props.max, 10);
                for (const value of [-1, 20, 4.8, undefined]) count[0].props.onChange(value);
                assert.deepEqual(plain(changes), [{count: 1}, {count: 10}, {count: 4}, {count: defaultCount}]);
            }
            assert.equal(block.save(), null);
        }
    }
});
