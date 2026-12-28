import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc';
import ts from 'typescript';
import * as Vue from 'vue';

const filename = new URL(
    '../../resources/js/components/dashboard/DashboardPager.vue',
    import.meta.url,
).pathname;
const source = readFileSync(filename, 'utf8');
const { descriptor } = parse(source, { filename });
const script = compileScript(descriptor, { id: 'pager', inlineTemplate: true });
const exports = {};
new Function(
    'require',
    'exports',
    ts.transpile(script.content, {
        module: ts.ModuleKind.CommonJS,
        target: ts.ScriptTarget.ES2022,
    }),
)((name) => {
    if (name === 'vue') {
        return Vue;
    }

    if (name === 'vue-i18n') {
        return {
            useI18n: () => ({
                t: (key, params) =>
                    params ? `${params.page}/${params.total}` : key,
            }),
        };
    }

    if (name === 'lucide-vue-next') {
        return {
            ChevronLeft: () => Vue.h('svg'),
            ChevronRight: () => Vue.h('svg'),
        };
    }

    throw new Error(name);
}, exports);
const Pager = exports.default;

const frames = new Map();
let nextFrame = 0;
async function settle() {
    for (let pass = 0; pass < 12; pass += 1) {
        await Vue.nextTick();
        const callbacks = [...frames.values()];
        frames.clear();
        callbacks.forEach((callback) => callback());

        if (!callbacks.length) {
            await Vue.nextTick();

            if (!frames.size) {
                return;
            }
        }
    }

    assert.fail('Layout did not settle');
}

function mount(items, reducedMotion = false, geometry = {}) {
    const observers = [];
    globalThis.ResizeObserver = class {
        constructor(callback) {
            this.callback = callback;
            observers.push(this);
        }
        observe() {}
        unobserve() {}
        disconnect() {
            this.disconnected = true;
        }
    };
    globalThis.window = {
        innerHeight: geometry.screenHeight ?? 400,
        matchMedia: (query) => ({
            matches: query.includes('reduced-motion')
                ? reducedMotion
                : geometry.desktop !== false,
        }),
        getComputedStyle: () => ({
            rowGap: '8',
            paddingTop: '4',
            paddingBottom: '4',
            marginTop: '12',
        }),
        requestAnimationFrame(callback) {
            frames.set(++nextFrame, callback);

            return nextFrame;
        },
        cancelAnimationFrame(id) {
            frames.delete(id);
        },
        addEventListener() {},
        removeEventListener() {},
    };
    const makeNode = (type, text = '') => ({
        type,
        text,
        props: {},
        children: [],
        parent: null,
        clientWidth: 400,
        scrollLeft: 0,
        clientHeight: geometry.rootHeight ?? 400,
        get dataset() {
            return { pagerItem: String(this.props['data-pager-item']) };
        },
        getBoundingClientRect() {
            const index = this.props['data-pager-item'];

            return {
                height:
                    index !== undefined
                        ? (geometry.heights?.[index] ?? 100)
                        : this.type === 'nav'
                          ? 32
                          : this.clientHeight,
            };
        },
        querySelectorAll(selector) {
            const nodes = this.children.flatMap(function walk(node) {
                return [node, ...node.children.flatMap(walk)];
            });

            return nodes.filter((node) =>
                selector.includes('data-pager-item')
                    ? node.props['data-pager-item'] !== undefined
                    : node.props['data-pager-page'] !== undefined,
            );
        },
        querySelector(selector) {
            return this.querySelectorAll(selector)[0];
        },
        closest() {
            return {
                getBoundingClientRect: () => ({
                    height: this.clientHeight + (geometry.chrome ?? 0),
                }),
            };
        },
        scrollTo(options) {
            this.lastScroll = options;
            this.scrollLeft = options.left;
        },
    });
    const renderer = Vue.createRenderer({
        createElement: makeNode,
        createText: (text) => makeNode('text', text),
        createComment: (text) => makeNode('comment', text),
        setText: (node, text) => {
            node.text = text;
        },
        setElementText: (node, text) => {
            node.text = text;
        },
        patchProp: (node, key, _previous, value) => {
            node.props[key] = value;
        },
        insert(node, parent, anchor) {
            if (node.parent) {
                node.parent.children.splice(
                    node.parent.children.indexOf(node),
                    1,
                );
            }

            node.parent = parent;
            const index = anchor ? parent.children.indexOf(anchor) : -1;
            parent.children.splice(
                index < 0 ? parent.children.length : index,
                0,
                node,
            );
        },
        remove(node) {
            node.parent.children.splice(node.parent.children.indexOf(node), 1);
        },
        parentNode: (node) => node.parent,
        nextSibling: (node) =>
            node.parent?.children[node.parent.children.indexOf(node) + 1],
    });
    const state = Vue.reactive({ items });
    const app = renderer.createApp({
        setup: () => () =>
            Vue.h(
                Pager,
                {
                    items: state.items,
                    label: 'Agenda',
                    fill: geometry.fill,
                    compactMobile: geometry.compactMobile,
                    compactControls: geometry.compactControls,
                    stableLayout: geometry.stableLayout,
                    naturalMobile: geometry.naturalMobile,
                },
                {
                    default: ({ item }) =>
                        Vue.h('article', { 'data-item': item }, item),
                },
            ),
    });
    const root = makeNode('root');
    app.mount(root);
    const all = (node = root) => [
        node,
        ...node.children.flatMap((child) => all(child)),
    ];
    const viewport = () => all().find((node) => node.props.role === 'region');
    const buttons = () => all().filter((node) => node.type === 'button');
    const groups = () => all().filter((node) => node.props.role === 'group');

    return { state, app, all, viewport, buttons, groups, observers };
}

test('pages fit measured card heights and retain every item with accessible controls', async () => {
    const view = mount(['a', 'b', 'c', 'd', 'e', 'f', 'g']);
    await settle();
    assert.deepEqual(
        view
            .groups()
            .map(
                (group) =>
                    group.children.filter(
                        (child) => child.props['data-pager-item'] !== undefined,
                    ).length,
            ),
        [3, 3, 1],
    );
    assert.deepEqual(
        view
            .all()
            .filter((node) => node.type === 'article')
            .map((node) => node.props['data-item']),
        ['a', 'b', 'c', 'd', 'e', 'f', 'g'],
    );
    assert.equal(view.buttons().length, 5);
    assert.equal(view.buttons()[0].props.disabled, true);
    assert.equal(view.buttons()[1].props['aria-current'], 'page');
    assert.ok(
        view
            .buttons()
            .every(
                (button) =>
                    button.props['aria-label'] && button.props['aria-controls'],
            ),
    );
    view.buttons()[3].props.onClick();
    await settle();
    assert.equal(view.viewport().lastScroll.left, 800);
    assert.equal(view.viewport().lastScroll.behavior, 'smooth');
    assert.equal(view.buttons()[3].props['aria-current'], 'page');
    assert.equal(view.buttons().at(-1).props.disabled, true);
    assert.equal(view.groups()[0].props.inert, true);
    assert.equal(view.groups()[2].props.inert, false);
    assert.ok(
        view
            .buttons()[3]
            .children.some((child) =>
                child.props.class?.includes('bg-primary'),
            ),
    );
    view.app.unmount();
    assert.equal(view.observers[0].disconnected, true);
});

test('swiping updates the dots, arrows and keyboard navigation independently', async () => {
    const view = mount([1, 2, 3, 4, 5, 6, 7]);
    const other = mount([8, 9, 10, 11]);
    await settle();
    view.viewport().scrollLeft = 400;
    view.viewport().props.onScrollPassive();
    await settle();
    assert.equal(view.buttons()[2].props['aria-current'], 'page');
    assert.equal(other.buttons()[1].props['aria-current'], 'page');
    view.buttons().at(-1).props.onClick();
    await settle();
    assert.equal(view.viewport().lastScroll.left, 800);
    view.buttons()[0].props.onClick();
    await settle();
    assert.equal(view.viewport().lastScroll.left, 400);
    let prevented = false;
    const keyboard = (key, target = view.viewport()) =>
        view.viewport().props.onKeydown({
            key,
            target,
            currentTarget: view.viewport(),
            preventDefault() {
                prevented = true;
            },
        });
    keyboard('End');
    await settle();
    assert.equal(view.viewport().lastScroll.left, 800);
    assert.equal(prevented, true);
    keyboard('Home');
    await settle();
    assert.equal(view.viewport().lastScroll.left, 0);
    keyboard('ArrowRight', {});
    assert.equal(view.viewport().lastScroll.left, 0);
    keyboard('ArrowRight');
    await settle();
    assert.equal(view.viewport().lastScroll.left, 400);
    view.app.unmount();
    other.app.unmount();
});

test('resizing and shrinking the list keep the current page valid with reduced motion', async () => {
    const view = mount([1, 2, 3, 4, 5, 6, 7], true);
    await settle();
    view.buttons()[3].props.onClick();
    await settle();
    assert.equal(view.viewport().lastScroll.behavior, 'instant');
    view.viewport().clientWidth = 250;
    view.observers[0].callback();
    await settle();
    assert.equal(view.viewport().lastScroll.left, 500);
    view.state.items = [1, 2];
    await settle();
    await settle();
    await settle();
    assert.equal(view.viewport().lastScroll.left, 0);
    assert.equal(view.groups().length, 1);
    assert.equal(view.buttons().length, 0);
    assert.equal(
        view.all().some((node) => node.type === 'nav'),
        false,
    );
    view.app.unmount();
});

test('pager template compiles with native touch scrolling and mandatory page snapping', () => {
    const template = compileTemplate({
        source: descriptor.template.content,
        filename,
        id: 'pager',
    });
    assert.deepEqual(template.errors, []);
    assert.match(source, /snap-x snap-mandatory overflow-x-auto/);
    assert.match(source, /snap-start snap-always/);
    assert.doesNotMatch(source, /touch-action:\s*none|touchmove\.prevent/);
});

test('more than three compact cards fit while controls stay absent for a single page', async () => {
    const view = mount([1, 2, 3, 4, 5, 6, 7], false, {
        heights: Array(7).fill(40),
    });
    await settle();
    assert.equal(view.groups().length, 1);
    assert.equal(view.buttons().length, 0);
    assert.equal(
        view.all().some((node) => node.type === 'nav'),
        false,
    );
    assert.equal(view.viewport().props.style.height, '336px');
    view.app.unmount();
});

test('overflow packs variable card heights without dropping any item', async () => {
    const geometry = { heights: [40, 40, 40, 40, 40, 40, 40, 40, 40, 40] };
    const view = mount(
        Array.from({ length: 10 }, (_, index) => index),
        false,
        geometry,
    );
    await settle();
    const counts = () =>
        view
            .groups()
            .map(
                (group) =>
                    group.children.filter(
                        (child) => child.props['data-pager-item'] !== undefined,
                    ).length,
            );
    assert.deepEqual(counts(), [7, 3]);
    geometry.heights = [180, 180, 40, 40, 40, 40, 40, 40, 40, 40];
    view.observers[0].callback();
    await settle();
    assert.deepEqual(counts(), [1, 4, 5]);
    assert.equal(
        view.all().filter((node) => node.type === 'article').length,
        10,
    );
    view.app.unmount();
});

test('desktop fill follows available reference space and mobile stays bounded by its viewport share', async () => {
    const desktop = mount([1, 2, 3, 4, 5, 6], false, {
        heights: Array(6).fill(40),
        fill: true,
        rootHeight: 180,
    });
    await settle();
    assert.equal(desktop.groups().length, 3);
    assert.ok(parseFloat(desktop.viewport().props.style.height) <= 180);
    desktop.app.unmount();
    const mobile = mount([1, 2, 3, 4, 5, 6], false, {
        heights: Array(6).fill(40),
        screenHeight: 800,
        desktop: false,
        chrome: 100,
    });
    await settle();
    assert.equal(mobile.groups().length, 1);
    assert.equal(mobile.buttons().length, 0);
    mobile.app.unmount();
});

for (const heights of [[100], [100, 100], [100, 100, 100, 100, 100, 100]]) {
    test(`compact mobile pager fits active content for ${heights.length} movements`, async () => {
        const view = mount(
            heights.map((_, i) => i),
            false,
            {
                heights,
                desktop: false,
                screenHeight: 800,
                compactMobile: true,
            },
        );
        await settle();
        assert.equal(
            view.viewport().props.style.height,
            `${Math.min(heights.length, 3) * 108}px`,
        );

        if (heights.length > 3) {
            const last = view
                .buttons()
                .filter(
                    (node) =>
                        node.props['aria-current'] !== undefined ||
                        node.props['aria-label']?.includes('/'),
                )
                .at(-1);
            last.props.onClick();
            await settle();
            assert.equal(view.viewport().props.style.height, '324px');
        }

        view.app.unmount();
    });
}

test('compact mobile last page does not reserve space for fuller pages', async () => {
    const view = mount([1, 2, 3, 4], false, {
        heights: [100, 100, 100, 100],
        desktop: false,
        screenHeight: 800,
        compactMobile: true,
    });
    await settle();
    view.buttons().at(-1).props.onClick();
    await settle();
    assert.equal(view.viewport().props.style.height, '108px');
    assert.deepEqual(
        view
            .all()
            .filter((node) => node.type === 'article')
            .map((node) => node.props['data-item']),
        [1, 2, 3, 4],
    );
    view.app.unmount();
});

test('upcoming compact controls keep variable-height pages stable on every screen', async () => {
    for (const desktop of [false, true]) {
        const view = mount([1, 2, 3, 4], false, {
            heights: [180, 100, 160, 80],
            desktop,
            compactMobile: true,
            compactControls: true,
            stableLayout: true,
        });
        await settle();
        const height = view.viewport().props.style.height;
        assert.equal(view.buttons().length, 2);
        assert.match(view.buttons()[0].props.class, /touch-manipulation/);
        assert.match(view.buttons()[0].props.class, /size-11/);
        view.buttons().at(-1).props.onClick();
        await settle();
        assert.equal(view.viewport().props.style.height, height);
        assert.equal(view.viewport().lastScroll.left, 400);
        view.viewport().scrollLeft = 400;
        view.viewport().props.onScrollPassive();
        await settle();
        assert.equal(view.viewport().props.style.height, height);
        view.app.unmount();
    }
});

test('upcoming mobile pagination retains original grouping and controls without internal scrolling', async () => {
    const geometry = {
        heights: [100, 100, 100, 100],
        desktop: false,
        screenHeight: 800,
        stableLayout: true,
        compactControls: true,
    };
    const original = mount([1, 2, 3, 4], false, geometry);
    await settle();
    const view = mount([1, 2, 3, 4], false, {
        ...geometry,
        naturalMobile: true,
    });
    await settle();
    const counts = (instance) =>
        instance
            .groups()
            .map(
                (group) =>
                    group.children.filter(
                        (node) => node.props['data-pager-item'] !== undefined,
                    ).length,
            );
    assert.deepEqual(counts(view), counts(original));
    assert.deepEqual(counts(view), [3, 1]);
    assert.equal(view.buttons().length, original.buttons().length);
    assert.equal(view.buttons().length, 2);
    assert.equal(view.viewport().props.style.height, undefined);
    assert.match(view.viewport().props.class, /block overflow-visible/);
    assert.doesNotMatch(
        view.viewport().props.class,
        /(?<!lg:)\boverflow-[xy]-auto/,
    );
    assert.equal(view.groups()[0].props.inert, false);
    assert.match(view.groups()[1].props.class, /absolute/);
    assert.match(view.groups()[1].props.class, /h-0 overflow-clip/);
    view.buttons().at(-1).props.onClick();
    await settle();
    assert.equal(view.groups()[1].props.inert, false);
    assert.doesNotMatch(view.groups()[1].props.class, /invisible/);
    assert.match(view.groups()[0].props.class, /invisible/);
    assert.equal(view.viewport().props.style.height, undefined);
    assert.equal(view.buttons().at(-1).props.disabled, true);
    view.viewport().props.onScrollPassive();
    await settle();
    assert.equal(view.groups()[1].props.inert, false);
    view.buttons()[0].props.onClick();
    await settle();
    assert.equal(view.groups()[0].props.inert, false);
    assert.equal(view.buttons()[0].props.disabled, true);
    original.app.unmount();
    view.app.unmount();
});

test('cards taller than the mobile viewport remain unclipped on the active page', async () => {
    const view = mount([1, 2], false, {
        heights: [700, 600],
        desktop: false,
        naturalMobile: true,
        compactControls: true,
    });
    await settle();
    assert.equal(view.groups().length, 2);
    assert.equal(view.viewport().props.style.height, undefined);
    assert.doesNotMatch(view.groups()[0].props.class, /overflow-clip/);
    view.buttons().at(-1).props.onClick();
    await settle();
    assert.equal(view.viewport().props.style.height, undefined);
    assert.doesNotMatch(view.groups()[1].props.class, /overflow-clip/);
    view.app.unmount();
});

test('natural mobile pages preserve desktop pagination across breakpoint changes', async () => {
    const geometry = {
        heights: [180, 100, 160, 80],
        desktop: true,
        naturalMobile: true,
        stableLayout: true,
        compactControls: true,
    };
    const view = mount([1, 2, 3, 4], false, geometry);
    await settle();
    const desktopHeight = view.viewport().props.style.height;
    const desktopPages = view.groups().length;
    view.buttons().at(-1).props.onClick();
    await settle();
    assert.equal(view.viewport().lastScroll.left, 400);
    geometry.desktop = false;
    view.observers[0].callback();
    await settle();
    assert.ok(view.groups().length > 1);
    assert.equal(view.viewport().props.style.height, undefined);
    assert.equal(view.groups().filter((group) => !group.props.inert).length, 1);
    geometry.desktop = true;
    view.observers[0].callback();
    await settle();
    assert.equal(view.groups().length, desktopPages);
    assert.equal(view.viewport().props.style.height, desktopHeight);
    assert.ok(
        view.groups().every((group) => !group.props.class.includes('absolute')),
    );
    view.app.unmount();
});

test('natural mobile mode is enabled only for the upcoming events widget', () => {
    const page = readFileSync(
        new URL(
            '../../resources/js/pages/dashboard/Analysis.vue',
            import.meta.url,
        ),
        'utf8',
    );
    assert.equal((page.match(/natural-mobile/g) ?? []).length, 1);
    assert.match(
        page,
        /:items="dashboard\.upcoming_events\.items"[\s\S]*?natural-mobile/,
    );
});

function touchEvent(
    x,
    y,
    { touches = true, interactive = false, identifier = 1 } = {},
) {
    const point = { identifier, clientX: x, clientY: y };

    return {
        target: { closest: () => (interactive ? {} : null) },
        touches: touches ? [point] : [],
        changedTouches: [point],
        preventDefault() {
            assert.fail(
                'Swipe listeners must never prevent dashboard scrolling or button taps',
            );
        },
    };
}

function swipe(view, startX, startY, endX, endY, options = {}) {
    view.viewport().props.onTouchstartPassive(
        touchEvent(startX, startY, options),
    );
    view.viewport().props.onTouchmovePassive(touchEvent(endX, endY, options));
    view.viewport().props.onTouchendPassive(
        touchEvent(endX, endY, { ...options, touches: false }),
    );
}

const swipeGeometry = {
    heights: [180, 180, 180],
    desktop: false,
    naturalMobile: true,
    stableLayout: true,
    compactControls: true,
};
const currentGroup = (view) =>
    view.groups().findIndex((group) => !group.props.inert);

test('mobile horizontal swipes change the existing page without moving cards or exceeding page limits', async () => {
    const view = mount([1, 2, 3], false, swipeGeometry);
    await settle();
    assert.equal(currentGroup(view), 0);
    swipe(view, 100, 100, 220, 105);
    await settle();
    assert.equal(currentGroup(view), 0);
    swipe(view, 220, 100, 100, 105);
    await settle();
    assert.equal(currentGroup(view), 1);
    assert.equal(view.viewport().props.style.height, undefined);
    assert.equal(view.viewport().lastScroll, undefined);
    swipe(view, 220, 100, 100, 105);
    await settle();
    assert.equal(currentGroup(view), 2);
    swipe(view, 220, 100, 100, 105);
    await settle();
    assert.equal(currentGroup(view), 2);
    assert.equal(view.buttons().at(-1).props.disabled, true);
    swipe(view, 100, 100, 220, 105);
    await settle();
    assert.equal(currentGroup(view), 1);
    view.buttons()[0].props.onClick();
    await settle();
    assert.equal(currentGroup(view), 0);
    view.app.unmount();
});

test('vertical diagonal short cancelled and multitouch gestures never paginate mobile cards', async () => {
    const view = mount([1, 2, 3], false, swipeGeometry);
    await settle();

    for (const end of [
        [195, 220],
        [120, 160],
        [170, 105],
    ]) {
        swipe(view, 200, 100, ...end);
        await settle();
        assert.equal(currentGroup(view), 0);
    }

    view.viewport().props.onTouchstartPassive(touchEvent(200, 100));
    view.viewport().props.onTouchmovePassive(touchEvent(198, 120));
    view.viewport().props.onTouchendPassive(
        touchEvent(80, 105, { touches: false }),
    );
    await settle();
    assert.equal(currentGroup(view), 0);
    view.viewport().props.onTouchstartPassive(touchEvent(200, 100));
    view.viewport().props.onTouchcancelPassive();
    view.viewport().props.onTouchendPassive(
        touchEvent(80, 100, { touches: false }),
    );
    await settle();
    assert.equal(currentGroup(view), 0);
    view.viewport().props.onTouchstartPassive(touchEvent(200, 100));
    const pinch = touchEvent(180, 100);
    pinch.touches.push({ identifier: 2, clientX: 50, clientY: 50 });
    view.viewport().props.onTouchmovePassive(pinch);
    view.viewport().props.onTouchendPassive(
        touchEvent(80, 100, { touches: false }),
    );
    await settle();
    assert.equal(currentGroup(view), 0);
    view.app.unmount();
});

test('gestures starting on actions and links are ignored and ordinary taps do not change page', async () => {
    const view = mount([1, 2, 3], false, swipeGeometry);
    await settle();
    swipe(view, 200, 100, 80, 105, { interactive: true });
    swipe(view, 200, 100, 200, 100);
    await settle();
    assert.equal(currentGroup(view), 0);
    assert.match(
        source,
        /closest\(\s*'button, a, input, select, textarea, \[role="button"\]/,
    );
    assert.doesNotMatch(source, /touch(?:start|move|end)\.prevent/);
    view.app.unmount();
});

test('custom swipe detection does not change desktop or other dashboard pagers', async () => {
    for (const geometry of [
        { ...swipeGeometry, desktop: true },
        { ...swipeGeometry, naturalMobile: false },
    ]) {
        const view = mount([1, 2, 3], false, geometry);
        await settle();
        swipe(view, 200, 100, 80, 105);
        await settle();
        assert.equal(currentGroup(view), 0);
        view.app.unmount();
    }
});
