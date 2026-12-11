'use strict';
const toggle = document.querySelector('[data-nav-toggle]');
const side = document.getElementById('sidebar');
function setMenu(open) {
    document.body.classList.toggle('nav-open', open);
    toggle?.setAttribute('aria-expanded', String(open));
    if (open) side?.querySelector('a')?.focus();
    else toggle?.focus();
}
toggle?.addEventListener('click', () => setMenu(!document.body.classList.contains('nav-open')));
document.querySelector('[data-nav-close]')?.addEventListener('click', () => setMenu(false));
document.addEventListener('keydown', event => {
    if (!document.body.classList.contains('nav-open')) return;
    if (event.key === 'Escape') setMenu(false);
    if (event.key !== 'Tab' || !side) return;
    const items = [...side.querySelectorAll('a,button')];
    if (event.shiftKey && document.activeElement === items[0]) { event.preventDefault(); items.at(-1)?.focus(); }
    if (!event.shiftKey && document.activeElement === items.at(-1)) { event.preventDefault(); items[0]?.focus(); }
});
const eye = document.querySelector('[data-toggle-password]');
eye?.addEventListener('click', () => {
    const field = document.getElementById('login-password');
    const show = field.type === 'password';
    field.type = show ? 'text' : 'password';
    eye.setAttribute('aria-pressed', String(show));
    const en = document.documentElement.lang === 'en';
    eye.setAttribute('aria-label', show ? (en ? 'Hide password' : '隐藏密码') : (en ? 'Show password' : '显示密码'));
});
const vault = document.querySelector('[data-vault-open]');
if (vault) {
    const expiry = Date.now() + Number(vault.dataset.vaultTimeout) * 1000;
    function expireView() {
        vault.hidden = true;
        location.replace('?p=vault');
    }
    window.setTimeout(expireView, Math.max(0, expiry - Date.now()) + 150);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && Date.now() >= expiry) expireView();
    });
    window.addEventListener('pagehide', () => { vault.hidden = true; });
}
window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });

for (const form of document.querySelectorAll('[data-product-upload]')) {
    const file = form.elements.namedItem('media_file');
    const product = form.elements.namedItem('product_id');
    const submit = form.querySelector('button[type="submit"]');
    if (!file || !product || !submit) continue;
    const update = () => { submit.disabled = !file.files?.length || !product.value; };
    form.addEventListener('change', update);
    update();
}

for (const form of document.forms) {
    const sections = [...form.querySelectorAll('[data-visible-when]')];
    if (!sections.length) continue;
    const fields = new Set(sections.flatMap(section => [...section.querySelectorAll('input, select, textarea')]));
    const initiallyDisabled = new Set([...fields].filter(field => field.disabled));
    const update = () => {
        for (const section of sections) {
            const rule = section.dataset.visibleWhen.match(/^([a-z_][a-z0-9_]*)(!?=)(.*)$/);
            if (!rule) continue;
            const [, name, operator, expected] = rule;
            const control = form.elements.namedItem(name);
            const matches = (control?.value ?? '') === expected;
            section.hidden = operator === '=' ? !matches : matches;
        }
        for (const field of fields) {
            field.disabled = initiallyDisabled.has(field) || Boolean(field.closest('[data-visible-when][hidden]'));
            if (field.hasAttribute('data-required-when-visible')) field.required = !field.disabled;
        }
    };
    form.addEventListener('change', update);
    update();
}

const shipmentForm = document.querySelector('[data-shipment-form]');
if (shipmentForm) {
    const rows = shipmentForm.querySelector('[data-shipment-rows]');
    const template = shipmentForm.querySelector('template[data-shipment-template]');
    shipmentForm.addEventListener('click', event => {
        const add = event.target.closest('[data-shipment-add]');
        const remove = event.target.closest('[data-shipment-remove]');
        if (!rows || !template || (!add && !remove)) return;
        event.preventDefault();
        const lines = rows.querySelectorAll('[data-shipment-row]');
        if (add && lines.length < 50) {
            rows.append(template.content.cloneNode(true));
            rows.lastElementChild?.querySelector('input,select')?.focus();
        } else if (remove) {
            const line = remove.closest('[data-shipment-row]');
            if (!line) return;
            if (lines.length > 1) {
                line.remove();
                shipmentForm.querySelector('[data-shipment-add]')?.focus();
            } else {
                for (const field of line.querySelectorAll('input,select')) field.value = '';
                line.querySelector('input,select')?.focus();
            }
        }
    });
}
