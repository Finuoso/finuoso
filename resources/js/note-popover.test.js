import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { initNotePopovers } from './note-popover';

// A stand-in for bootstrap.Popover that does what the module relies on: keeps
// one instance per trigger, renders `content()` into a tip appended to <body>
// on show, and links it with aria-describedby the way Bootstrap does.
class FakePopover {
    static instances = new Map();

    static getOrCreateInstance(el, options) {
        if (!this.instances.has(el)) this.instances.set(el, new FakePopover(el, options));
        return this.instances.get(el);
    }

    static getInstance(el) {
        return this.instances.get(el) ?? null;
    }

    constructor(el, options) {
        this.el = el;
        this.options = options;
        this.tip = null;
    }

    show() {
        this.tip = document.createElement('div');
        this.tip.className = 'popover';
        this.tip.id = `popover${FakePopover.instances.size}`;
        this.tip.append(this.options.content());
        document.body.append(this.tip);
        this.el.setAttribute('aria-describedby', this.tip.id);
    }

    hide() {
        this.tip?.remove();
        this.tip = null;
        this.el.removeAttribute('aria-describedby');
    }
}

// Delegated from `document` in the capture phase, so wired once.
beforeAll(() => initNotePopovers());

let pageClick;

beforeEach(() => {
    FakePopover.instances.clear();
    window.bootstrap = { Popover: FakePopover };

    document.body.innerHTML = `
        <table><tbody id="grid">
            <tr data-note="Row note">
                <td><button id="rowBtn" data-note-popover aria-label="Note">n</button></td>
            </tr>
        </tbody></table>
        <button id="own" data-note-popover data-note="Own &lt;b&gt;note&lt;/b&gt;" title="old" data-note-edit="#editor">n</button>
        <button id="empty" data-note-popover data-note="">add</button>
        <button id="editor">Edit plan</button>
        <p id="elsewhere">text</p>`;

    // The page's own handler, delegated from something close to the button —
    // the shape the planner and the needs grid have.
    pageClick = vi.fn();
    document.getElementById('grid').addEventListener('click', pageClick);
    document.getElementById('empty').addEventListener('click', pageClick);
});

afterEach(() => {
    // Close anything left open so the module-level state starts clean.
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    delete window.bootstrap;
});

const $ = (id) => document.getElementById(id);
const tip = () => document.querySelector('.popover');

describe('note-popover', () => {
    it('shows a note before the page handler can open its editor', () => {
        $('rowBtn').click();

        expect(tip().querySelector('.note-popover-body').textContent).toBe('Row note');
        expect(pageClick).not.toHaveBeenCalled();
        expect($('rowBtn').getAttribute('aria-expanded')).toBe('true');
        expect(document.activeElement.textContent).toBe('Edit');
    });

    it('lets an icon with no note through, as the Add a note button it is', () => {
        $('empty').click();

        expect(tip()).toBeNull();
        expect(pageClick).toHaveBeenCalledTimes(1);
    });

    it('writes the note as text, and never leaves it in a title', () => {
        $('own').click();

        expect(tip().querySelector('.note-popover-body').textContent).toBe('Own <b>note</b>');
        expect(tip().querySelector('b')).toBeNull();
        expect($('own').hasAttribute('title')).toBe(false);
    });

    it('builds on the options the rule relies on', () => {
        $('own').click();

        const { options } = FakePopover.getInstance($('own'));
        expect(options).toMatchObject({ container: 'body', trigger: 'manual', html: true, sanitize: false });
        expect(typeof options.content).toBe('function');
    });

    it('rereads the note on every show, so an edited note is not stale', () => {
        $('rowBtn').click();
        $('rowBtn').click(); // toggles closed
        expect(tip()).toBeNull();

        $('rowBtn').closest('tr').dataset.note = 'Edited';
        $('rowBtn').click();

        expect(tip().querySelector('.note-popover-body').textContent).toBe('Edited');
    });

    it('Edit with no selector clicks the trigger again and lets the page handler run', () => {
        $('rowBtn').click();
        tip().querySelector('button').click();

        expect(tip()).toBeNull();
        expect(pageClick).toHaveBeenCalledTimes(1);
    });

    it('Edit with a selector clicks that element instead', () => {
        const editor = vi.fn();
        $('editor').addEventListener('click', editor);

        $('own').click();
        tip().querySelector('button').click();

        expect(editor).toHaveBeenCalledTimes(1);
        expect(tip()).toBeNull();
    });

    it('closes on a click elsewhere, on Escape, and when a modal opens', () => {
        $('rowBtn').click();
        $('elsewhere').click();
        expect(tip()).toBeNull();
        expect($('rowBtn').getAttribute('aria-expanded')).toBe('false');

        $('rowBtn').click();
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        expect(tip()).toBeNull();

        $('rowBtn').click();
        document.dispatchEvent(new Event('show.bs.modal'));
        expect(tip()).toBeNull();
    });

    it('keeps one popover open at a time', () => {
        $('rowBtn').click();
        $('own').click();

        expect(document.querySelectorAll('.popover')).toHaveLength(1);
        expect(tip().querySelector('.note-popover-body').textContent).toBe('Own <b>note</b>');
    });
});
