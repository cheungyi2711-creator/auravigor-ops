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

for (const filter of document.querySelectorAll('[data-media-filter]')) {
    filter.addEventListener('change', () => filter.form.requestSubmit());
}

for (const form of document.querySelectorAll('[data-product-upload]')) {
    const file = form.elements.namedItem('media_file');
    const product = form.elements.namedItem('product_id');
    const submit = form.querySelector('button[type="submit"]');
    if (!file || !product || !submit) continue;
    const hint = form.querySelector('[data-upload-hint]');
    const update = () => {
        submit.disabled = !file.files?.length || !product.value;
        if (hint) hint.hidden = !submit.disabled;
    };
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

function updateCreatorPayment(hasFee, paid, method) {
    paid.closest('label').hidden = paid.disabled = !hasFee;
    paid.required = hasFee;
    if (!hasFee) paid.value = 'no';
    const confirmed = hasFee && paid.value === 'yes';
    method.closest('label').hidden = method.disabled = !confirmed;
    method.required = confirmed;
    if (!confirmed) method.value = '';
}

for (const paid of document.querySelectorAll('select[name="creator_paid"]')) {
    const form = paid.form;
    const update = () => updateCreatorPayment(form.elements.namedItem('paid').value === 'yes',
        paid, form.elements.namedItem('payment_method'));
    form.addEventListener('change', update);
    update();
}

for (const box of document.querySelectorAll('[data-contact-count]')) {
    const form = box.closest('form');
    const count = form.elements.namedItem(box.dataset.contactCount);
    const list = box.querySelector('[data-contact-list]');
    const history = box.querySelector('[data-contact-history]');
    const warning = box.querySelector('[data-contact-warning]');
    const template = box.querySelector('template');
    const en = document.documentElement.lang === 'en';
    const field = (row, key) => row.querySelector('[name$="[' + key + ']"]');
    const rows = [...list.children];
    const saved = rows.filter(row => Number(field(row, 'id').value) > 0);
    let historical = history && Number(count.value) === Number(box.dataset.historical);
    const updateRow = row => {
        const paid = field(row, 'paid').value;
        updateCreatorPayment(paid === 'yes', field(row, 'creator_paid'), field(row, 'payment_method'));
        row.querySelector('[data-contact-fee-note]').hidden = paid !== 'yes';
        for (const key of ['fee_currency', 'fee_cents']) {
            const input = field(row, key);
            input.closest('label').hidden = input.disabled = paid !== 'yes';
            input.required = paid === 'yes';
        }
        const samples = row.querySelector('.contact-samples');
        samples.hidden = samples.disabled = paid === '';
        const first = samples.querySelector('input');
        if (first) {
            first.required = Boolean(paid) && !samples.querySelector(':checked');
            first.setCustomValidity(first.required ? (en ? 'Select at least one sample product.' : '请至少选择一款寄样产品。') : '');
        }
        field(row, 'paid').setCustomValidity(paid && !first ? (en ? 'Add a product first.' : '请先添加商品。') : '');
    };
    const validateNames = () => {
        const used = new Set();
        for (const row of list.children) {
            const input = field(row, 'handle');
            const name = input.value.trim().replace(/^@/, '').toLowerCase();
            input.setCustomValidity(name && used.has(name) ? (en ? 'Duplicate creator username.' : '达人用户名重复了。') : '');
            used.add(name);
        }
    };
    const resize = () => {
        const size = Number(count.value);
        const tooMany = !historical && size > 100;
        count.setCustomValidity(tooMany ? (en ? 'Enter at most 100 creators per day.' : '每天最多登记 100 位达人。') : '');
        if (history) history.hidden = !historical;
        if (historical || tooMany || !Number.isInteger(size) || size < 0) return;
        // Keep detached rows so temporarily clearing the number doesn't erase any details.
        while (list.children.length > size) list.lastElementChild.remove();
        for (let i = 0; i < size; i++) {
            const row = rows[i] ??= template.content.firstElementChild.cloneNode(true);
            if (!list.contains(row)) list.append(row);
            row.querySelector('[data-contact-index]').textContent = String(i + 1);
            for (const control of row.querySelectorAll('[name]')) {
                control.name = control.name.replace(/^contacts\[\d+\]/, 'contacts[' + i + ']');
            }
            updateRow(row);
        }
        warning.hidden = !saved.some(row => !list.contains(row));
        validateNames();
    };
    count.addEventListener('input', () => {
        historical = false;
        resize();
    });
    history?.querySelector('button').addEventListener('click', () => {
        count.dispatchEvent(new Event('input', {bubbles: true}));
        list.querySelector('[name$="[handle]"]')?.focus();
    });
    list.addEventListener('click', event => {
        const button = event.target.closest('[data-contact-remove]');
        if (!button) return;
        const row = button.closest('.contact-card');
        const index = rows.indexOf(row);
        rows.splice(index, 1);
        row.remove();
        count.value = String(list.children.length);
        count.dispatchEvent(new Event('input', {bubbles: true}));
        const next = list.children[index] ?? list.lastElementChild;
        (next ? field(next, 'handle') : count).focus();
    });
    const refresh = event => {
        const row = event.target.closest('.contact-card');
        if (!row) return;
        if (event.target === field(row, 'handle')) validateNames();
        else {
            if (event.target === field(row, 'origin')) {
                field(row, 'fee_currency').value = event.target.value === 'domestic' ? 'CNY' : 'USD';
            }
            updateRow(row);
        }
    };
    list.addEventListener('input', refresh);
    list.addEventListener('change', refresh);
    form.addEventListener('submit', event => {
        if (!warning.hidden && !window.confirm(warning.textContent.trim())) event.preventDefault();
    });
    // Pack the contact rows on large forms to avoid PHP truncating multi-product submissions.
    form.addEventListener('formdata', ({formData}) => {
        const entries = [...formData];
        if (entries.length <= 800 || !list.children.length) return;
        const contacts = [];
        for (const [name, value] of entries) {
            const match = name.match(/^contacts\[(\d+)\]\[(\w+)\](\[\])?$/);
            if (!match) continue;
            const [, index, key, multiple] = match;
            const row = contacts[index] ??= {};
            if (multiple) (row[key] ??= []).push(value);
            else row[key] = value;
            formData.delete(name);
        }
        formData.set('contacts_json', JSON.stringify(contacts));
    });
    resize();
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
            const rule = section.dataset.visibleWhen.match(/^([a-z_][a-z0-9_]*(?:\[\])?)(!?=)(.*)$/);
            if (!rule) continue;
            const [, name, operator, expected] = rule;
            let matches;
            if (name.endsWith('[]')) {
                const checked = [...form.elements].filter(field => field.name === name && field.checked);
                matches = expected === '' ? checked.length === 0 : checked.some(field => field.value === expected);
            } else {
                matches = (form.elements.namedItem(name)?.value ?? '') === expected;
            }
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

for (const form of document.querySelectorAll('[data-publications]')) {
    const editor = form.querySelector('.publication-editor');
    const list = editor.querySelector('[data-post-list]');
    const warning = form.querySelector('[data-post-warning]');
    const status = form.elements.namedItem('recovered');
    const update = () => {
        editor.hidden = editor.disabled = status.value !== 'yes';
        warning.hidden = !editor.disabled || form.dataset.wasPublished !== '1';
        for (const button of list.querySelectorAll('[data-remove-post]')) {
            button.hidden = list.children.length === 1;
        }
    };
    status.addEventListener('change', update);
    editor.querySelector('[data-add-post]').addEventListener('click', () => {
        list.append(editor.querySelector('template').content.cloneNode(true));
        update();
        list.lastElementChild.querySelector('input').focus();
    });
    list.addEventListener('click', event => {
        const remove = event.target.closest('[data-remove-post]');
        if (!remove || list.children.length < 2) return;
        remove.closest('.publication-line').remove();
        update();
    });
    form.addEventListener('submit', event => {
        if (!warning.hidden && !window.confirm(warning.textContent.trim())) event.preventDefault();
    });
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
