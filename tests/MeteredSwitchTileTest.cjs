const assert = require("node:assert/strict");
const test = require("node:test");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const html = fs.readFileSync(path.join(__dirname, "../libs/Visualization/tiles/metered_switch_tile.html"), "utf8");
const script = html.match(/<script>([\s\S]*?)<\/script>/)[1];
const state = { label: "Global", commands: { ON: "On", OFF: "Off" }, value: null, writable: true };

function element() {
    const classes = new Set();
    return {
        children: [],
        classList: {
            toggle(name, active) { if (active) classes.add(name); else classes.delete(name); },
            contains(name) { return classes.has(name); }
        },
        appendChild(child) { this.children.push(child); },
        replaceChildren() { this.children = []; this.scrollTop = 0; },
        setAttribute(name, value) { this[name] = value; },
        addEventListener(name, handler) { this[name] = handler; },
        querySelector() { return this.control ??= element(); }
    };
}

function tile(switches, values = {}) {
    const nodes = new Map();
    const actions = [];
    function get(key) {
        if (!nodes.has(key)) nodes.set(key, element());
        return nodes.get(key);
    }
    const context = {
        __INITIAL_DATA__: { type: "meteredSwitch", switches, values },
        document: { getElementById: get, querySelector: get, querySelectorAll: () => [], createElement: element },
        requestAction: (...args) => actions.push(args)
    };
    vm.runInNewContext(script, context);
    return { get, actions, update: context.handleMessage };
}

test("initial render and updates without an archive never request data or issue a command", () => {
    const { get, actions, update } = tile({ state: { value: false } });
    update({ type: "meteredSwitch", switches: { state: { value: true } } });
    assert.deepEqual(actions, []);
    assert.equal(get("powerButton").classList.contains("off"), false);
    get("powerButton").click();
    assert.deepEqual(actions, [["MeteredSwitchTile.Toggle", '{"ident":"state"}']]);
});

test("archive navigation still loads the selected measurement and survives a state update", () => {
    const values = { power: { label: "Power", archived: true } };
    const { get, actions, update } = tile({ state }, values);
    get("meterList").children[0].control.click();
    assert.deepEqual(actions, [["MeteredSwitchTile.OpenArchive", '{"ident":"power","range":"day"}']]);
    update({ type: "meteredSwitch", view: "archive", values, archive: { ident: "power", message: "No samples" } });
    update({ type: "meteredSwitch", values, switches: { state } });
    assert.equal(get("chartTitle").textContent, "Power");
    assert.equal(get("chartEmpty").textContent, "No samples");
});

test("explicit global commands never use a cached value, even with no individual channels selected", () => {
    const { get, actions, update } = tile({ state });
    assert.equal(get(".power-wrap").classList.contains("hidden"), true);
    const buttons = get("switchList").children[0].children;
    assert.deepEqual(buttons.map(button => button.textContent), ["On", "Off"]);
    for (const button of buttons) button.click();
    update({ type: "meteredSwitch", switches: { state: { ...state, writable: false }, state_l3: { value: true } } });
    const [global, channel] = get("switchList").children;
    assert.ok(global.children.every(button => button.disabled));
    channel.children[0].click();
    assert.deepEqual(actions, [
        ["MeteredSwitchTile.SetGlobal", "ON"], ["MeteredSwitchTile.SetGlobal", "OFF"],
        ["MeteredSwitchTile.Toggle", '{"ident":"state_l3"}']
    ]);
});

test("a named endpoint keeps its own toggle when the global command disappears", () => {
    const channel = { label: "Relay", value: false };
    const { get, actions, update } = tile({ state, state_relay: channel });
    get("switchList").children[1].children[0].click();
    update({ type: "meteredSwitch", switches: { state_relay: channel } });
    assert.equal(get(".power-wrap").classList.contains("hidden"), false);
    assert.deepEqual(get("switchList").children, []);
    get("powerButton").click();
    assert.deepEqual(actions, [
        ["MeteredSwitchTile.Toggle", '{"ident":"state_relay"}'],
        ["MeteredSwitchTile.Toggle", '{"ident":"state_relay"}']
    ]);
});

test("incoming reports preserve the current channel list position", () => {
    const switches = { state, state_l1: { value: false }, state_l2: { value: true } };
    const { get, update, actions } = tile(switches);
    get("switchList").scrollTop = 70;
    update({ type: "meteredSwitch", switches: { ...switches, state_l2: { value: false } } });
    assert.equal(get("switchList").scrollTop, 70);
    assert.deepEqual(actions, []);
});

test("narrow channel lists give the global label its own row beside measurement navigation", () => {
    assert.match(html, /\.switch-list\s*\{[^}]*container-type:\s*inline-size/);
    assert.match(html, /@container\s*\(max-width:[^)]+\)\s*\{\s*\.switch-row\.global\s*\{[^}]*repeat\(2,/);
    assert.match(html, /\.switch-row\.global \.switch-state-label\s*\{[^}]*grid-column:\s*1 \/ -1/);
});

test("a 192 x 164 viewport fits stacked global commands and L1 including the focus outline", () => {
    const css = html.split("</style>")[0];
    const compact = css.slice(css.indexOf("@media (max-width: 340px)"));
    const list = compact.match(/\.switch-list\s*\{([^}]+)\}/)[1];
    const short = compact.match(/@media \(max-width: 280px\) and \(max-height: 200px\)\s*\{\s*\.switch-list\s*\{([^}]+)\}/);
    const pixels = (rules, property) => Number(rules.match(new RegExp("\\b" + property + ":\\s*(\\d+)px"))[1]);
    const available = 164 - pixels(short?.[1] ?? list, "top") - pixels(list, "bottom");
    const padding = pixels(css.match(/\.switch-list\s*\{([^}]+)\}/)[1], "padding");
    const command = pixels(css.match(/\.switch-command\s*\{([^}]+)\}/)[1], "min-height");
    const channel = pixels(compact.match(/\.switch-toggle\s*\{([^}]+)\}/)[1], "height");
    const globalGap = pixels(css.match(/\.switch-row\.global\s*\{([^}]+)\}/)[1], "gap");
    const labelHeight = 17;
    const focusMargin = 3;
    const required = padding + labelHeight + globalGap + command + pixels(list, "gap") + channel + focusMargin;
    assert.ok(available >= required, `Only ${available}px available for ${required}px of controls`);
});

test("short tiles keep overflowing channel rows reachable from both ends", () => {
    const css = html.match(/\.switch-list\s*\{([^}]+)\}/)[1];
    assert.match(css, /overflow-y:\s*auto/);
    assert.match(css, /align-content:\s*(safe center|start)/);
    assert.doesNotMatch(html, /\.tile\s*\{[^}]*min-height:\s*240px/);
});
