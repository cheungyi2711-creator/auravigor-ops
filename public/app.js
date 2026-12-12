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

const reimbursementBatch = document.getElementById('reimbursement-batch');
if (reimbursementBatch) {
    const controls = Array.from(reimbursementBatch.elements);
    const rows = controls.filter(control => control.hasAttribute('data-reimbursement-select-row'));
    const selectAll = controls.find(control => control.hasAttribute('data-reimbursement-select-all'));
    const clear = reimbursementBatch.querySelector('[data-reimbursement-clear]');
    const status = reimbursementBatch.querySelector('[data-reimbursement-count]');
    const submit = reimbursementBatch.querySelector('button[type="submit"]');
    const updateSelection = () => {
        const selected = rows.filter(row => row.checked).length;
        submit.disabled = selected === 0;
        clear.hidden = selected === 0;
        selectAll.checked = selected === rows.length;
        selectAll.indeterminate = selected > 0 && selected < rows.length;
        status.textContent = status.dataset.reimbursementCount.replace('{count}', String(selected));
    };
    const markSelection = checked => {
        for (const row of rows) row.checked = checked;
        updateSelection();
    };
    selectAll.hidden = false;
    status.hidden = false;
    selectAll.addEventListener('change', () => markSelection(selectAll.checked));
    clear.addEventListener('click', () => {
        markSelection(false);
        selectAll.focus();
    });
    for (const row of rows) row.addEventListener('change', updateSelection);
    updateSelection();
}

for (const form of document.querySelectorAll('[data-tiktok-daily-form]')) {
    const submit = form.querySelector('button[type="submit"]');
    const status = form.querySelector('[data-daily-validation]');
    const refundChoice = form.elements.namedItem('has_refunds');
    const refunds = form.querySelector('[data-daily-refunds]');
    const refundRows = refunds?.querySelector('[data-daily-refund-rows]');
    const addRefund = refunds?.querySelector('[data-daily-refund-add]');
    const refundTemplate = refunds?.querySelector('template[data-daily-refund-template]');
    const limit = Number(refunds?.dataset.limit ?? 0);
    const update = () => {
        if (refunds && refundRows && addRefund) {
            const showRefunds = refundChoice?.value === '1';
            refunds.hidden = !showRefunds;
            refunds.disabled = !showRefunds;
            if (showRefunds) {
                const choices = refundRows.querySelectorAll('select');
                const selected = new Set();
                for (const choice of choices) {
                    const duplicate = choice.value && selected.has(choice.value);
                    choice.setCustomValidity(duplicate ? refunds.dataset.duplicateLabel : '');
                    selected.add(choice.value);
                }
                addRefund.hidden = limit < 2;
                addRefund.disabled = choices.length >= limit;
                for (const remove of refundRows.querySelectorAll('[data-daily-refund-remove]')) {
                    remove.hidden = choices.length < 2;
                }
            }
        }
        const fields = [...form.querySelectorAll('input[required],select[required]')];
        const invalid = fields.find(field => field.willValidate && !field.validity.valid);
        submit.disabled = Boolean(invalid);
        const label = invalid?.labels[0]?.querySelector('span')?.textContent ?? invalid?.labels[0]?.textContent;
        const message = !invalid ? '' : invalid.validity.customError
            ? invalid.validationMessage : status.dataset.invalidLabel + (label?.trim() ?? '');
        if (status.textContent !== message) status.textContent = message;
    };
    refunds?.addEventListener('click', event => {
        const remove = event.target.closest('[data-daily-refund-remove]');
        if (!refundRows || !refundTemplate) return;
        if (event.target.closest('[data-daily-refund-add]') && refundRows.children.length < limit) {
            refundRows.append(refundTemplate.content.cloneNode(true));
            refundRows.lastElementChild?.querySelector('select')?.focus();
        } else if (remove && refundRows.children.length > 1) {
            const row = remove.closest('[data-daily-refund-row]');
            const nearby = row.nextElementSibling ?? row.previousElementSibling;
            row.remove();
            nearby?.querySelector('select')?.focus();
        }
        update();
    });
    form.addEventListener('input', update);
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
