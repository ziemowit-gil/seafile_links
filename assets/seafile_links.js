/**
 * seafile_links: "From cloud" dialog for the Roundcube compose screen.
 * Plain ES2017+, no dependencies. All user/server strings go through
 * textContent or escapeHtml(), never raw innerHTML.
 *
 * @license GPL-3.0-or-later
 */
(() => {
    'use strict';

    const STORE_KEY = 'seafile_links.mode';
    const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

    const t = (key, vars) => {
        let s = rcmail.gettext(key, 'seafile_links');
        if (vars) {
            Object.keys(vars).forEach((k) => { s = s.split('$' + k).join(String(vars[k])); });
        }
        return s;
    };

    const escapeHtml = (s) => String(s).replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    })[c]);

    const el = (tag, attrs = {}, ...children) => {
        const node = document.createElement(tag);
        Object.entries(attrs).forEach(([k, v]) => {
            if (v === null || v === undefined || v === false) return;
            if (k === 'class') node.className = v;
            else if (k === 'text') node.textContent = v;
            else if (k.startsWith('on') && typeof v === 'function') node.addEventListener(k.slice(2), v);
            else node.setAttribute(k, v === true ? '' : v);
        });
        children.flat().forEach((c) => {
            if (c !== null && c !== undefined && c !== false) node.append(c instanceof Node ? c : document.createTextNode(String(c)));
        });
        return node;
    };

    const store = {
        get(key) { try { return window.localStorage.getItem(key); } catch (e) { return null; } },
        set(key, val) { try { window.localStorage.setItem(key, val); } catch (e) { /* storage unavailable */ } },
    };

    const formatSize = (bytes) => {
        if (!bytes) return '';
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        let i = 0;
        let n = bytes;
        while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
        return (i ? n.toFixed(1).replace('.', ',') : n) + ' ' + units[i];
    };

    const formatDate = (ts) => (ts ? new Date(ts * 1000).toLocaleDateString(document.documentElement.lang || undefined) : '');

    const joinPath = (dir, name) => (dir === '/' ? '' : dir) + '/' + name;

    class SeafileDialog {
        constructor() {
            this.env = rcmail.env.seafile_links || {};
            this.opener = null;
            this.state = { repo: null, path: '/', items: [], view: 'repos' };
            this.mode = ['link', 'attachment'].includes(store.get(STORE_KEY)) ? store.get(STORE_KEY) : (this.env.default_mode || 'link');
            this.busy = false;
            this.build();
        }

        // ---------------- DOM ----------------

        build() {
            const titleId = 'seafile-dialog-title';
            this.status = el('div', { class: 'seafile-status', role: 'status', 'aria-live': 'polite', 'aria-atomic': 'true' });
            this.body = el('div', { class: 'seafile-body' });

            this.dialog = el('dialog', {
                class: 'seafile-dialog',
                role: 'dialog',
                'aria-modal': 'true',
                'aria-labelledby': titleId,
            },
            el('div', { class: 'seafile-header' },
                el('h2', { id: titleId, text: t('dialog_title') }),
                el('button', {
                    type: 'button', class: 'seafile-close', 'aria-label': t('close'), title: t('close'),
                    onclick: () => this.close(),
                }, el('span', { 'aria-hidden': 'true', text: '×' }))),
            this.status,
            this.body);

            this.dialog.addEventListener('cancel', (e) => { e.preventDefault(); this.close(); });
            this.dialog.addEventListener('keydown', (e) => this.trapFocus(e));
            this.dialog.addEventListener('click', (e) => { if (e.target === this.dialog) this.close(); });
            document.body.append(this.dialog);
        }

        trapFocus(e) {
            if (e.key === 'Escape') {
                e.preventDefault();
                this.close();
                return;
            }
            if (e.key !== 'Tab') return;
            const nodes = [...this.dialog.querySelectorAll(FOCUSABLE)].filter((n) => n.offsetParent !== null || n === document.activeElement);
            if (!nodes.length) return;
            const first = nodes[0];
            const last = nodes[nodes.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        }

        open(opener) {
            this.opener = opener || document.activeElement;
            if (typeof this.dialog.showModal === 'function') this.dialog.showModal();
            else this.dialog.setAttribute('open', '');
            document.body.classList.add('seafile-dialog-open');

            if (this.env.configured) this.load(this.state.repo, this.state.path);
            else this.renderLogin();
        }

        close() {
            if (typeof this.dialog.close === 'function' && this.dialog.open) this.dialog.close();
            else this.dialog.removeAttribute('open');
            document.body.classList.remove('seafile-dialog-open');
            const target = this.opener && document.contains(this.opener) ? this.opener : document.querySelector('a.seafile-links');
            if (target) target.focus();
        }

        say(message, type = 'info') {
            this.status.className = 'seafile-status ' + (type === 'error' ? 'is-error' : type === 'ok' ? 'is-ok' : '');
            this.status.textContent = '';
            // re-set on next frame so screen readers announce repeated messages
            window.requestAnimationFrame(() => { this.status.textContent = message || ''; });
        }

        setBusy(on, message) {
            this.busy = on;
            this.dialog.setAttribute('aria-busy', on ? 'true' : 'false');
            this.body.querySelectorAll('button, input').forEach((n) => {
                if (on) { n.dataset.wasDisabled = n.disabled ? '1' : ''; n.disabled = true; }
                else if (n.dataset.wasDisabled !== undefined) { n.disabled = n.dataset.wasDisabled === '1'; delete n.dataset.wasDisabled; }
            });
            if (message) this.say(message);
        }

        // ---------------- HTTP ----------------

        async call(action, { method = 'GET', params = {}, body = null } = {}) {
            const query = method === 'GET' ? { ...params, _remote: 1 } : { _remote: 1 };
            const init = {
                method,
                credentials: 'same-origin',
                headers: { 'X-Roundcube-Request': rcmail.env.request_token, Accept: 'application/json' },
            };
            if (method !== 'GET') {
                const fd = body instanceof FormData ? body : new FormData();
                if (!(body instanceof FormData)) Object.entries(params).forEach(([k, v]) => fd.append(k, v));
                fd.append('_token', rcmail.env.request_token);
                init.body = fd;
            }

            let res;
            let data = null;
            try {
                res = await fetch(rcmail.url('plugin.' + action, query), init);
                data = await res.json();
            } catch (e) {
                throw Object.assign(new Error(t('error_connect')), { data: null });
            }

            if (!data || !data.ok) {
                if (data && data.auth_required) {
                    this.env.configured = false;
                    if (data.need_url === false || data.need_url === true) this.env.has_url = !data.need_url;
                }
                throw Object.assign(new Error((data && data.error) || t('error_api')), { data });
            }
            return data;
        }

        handleError(err) {
            this.setBusy(false);
            if (err.data && err.data.auth_required) {
                this.renderLogin(err.message);
                return;
            }
            this.say(err.message, 'error');
        }

        // ---------------- Login ----------------

        renderLogin(message) {
            this.body.textContent = '';
            const fields = [];

            const field = (id, label, attrs) => el('div', { class: 'seafile-field' },
                el('label', { for: id, text: label }),
                el('input', { id, class: 'form-control', ...attrs }));

            if (!this.env.global_url) {
                fields.push(field('seafile-login-url', t('server_url'), {
                    type: 'url', name: 'url', required: !this.env.has_url, placeholder: 'https://cloud.example.org', autocomplete: 'url',
                }));
            }
            fields.push(field('seafile-login-user', t('username'), { type: 'text', name: 'username', required: true, autocomplete: 'username' }));
            fields.push(field('seafile-login-pass', t('password'), { type: 'password', name: 'password', required: true, autocomplete: 'current-password' }));

            const otp = field('seafile-login-otp', t('otp'), { type: 'text', name: 'otp', inputmode: 'numeric', autocomplete: 'one-time-code' });
            otp.hidden = true;
            fields.push(otp);

            const form = el('form', { class: 'seafile-login', novalidate: true },
                el('p', { class: 'seafile-intro', text: t('login_intro') }),
                ...fields,
                el('p', { class: 'seafile-hint', id: 'seafile-login-hint', text: t('login_hint') }),
                el('div', { class: 'seafile-actions' },
                    el('button', { type: 'submit', class: 'btn btn-primary', text: t('login') }),
                    el('button', { type: 'button', class: 'btn btn-secondary', text: t('cancel'), onclick: () => this.close() })));

            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                const invalid = [...form.querySelectorAll('input')].find((i) => !i.closest('[hidden]') && !i.checkValidity());
                if (invalid) {
                    invalid.setAttribute('aria-invalid', 'true');
                    invalid.focus();
                    this.say(t('error_credentials_missing'), 'error');
                    return;
                }
                const params = {};
                form.querySelectorAll('input').forEach((i) => { if (i.value) params[i.name] = i.value; });
                this.setBusy(true, t('logging_in'));
                try {
                    await this.call('seafile_auth', { method: 'POST', params });
                    form.querySelector('input[name="password"]').value = '';
                    this.env.configured = true;
                    this.env.has_url = true;
                    this.setBusy(false);
                    this.say(t('login_ok'), 'ok');
                    this.load(null, '/');
                } catch (err) {
                    this.setBusy(false);
                    if (err.data && err.data.otp_required) {
                        otp.hidden = false;
                        otp.querySelector('input').focus();
                    } else {
                        form.querySelector('input[name="password"]').focus();
                    }
                    this.say(err.message, 'error');
                }
            });

            this.body.append(form);
            if (message) this.say(message, 'error');
            (form.querySelector('input:not([value])') || form.querySelector('input')).focus();
        }

        // ---------------- Browser ----------------

        async load(repo, path) {
            this.setBusy(true, t('loading'));
            try {
                const data = repo
                    ? await this.call('seafile_browse', { params: { repo_id: repo.id, path } })
                    : await this.call('seafile_browse');
                this.state = repo
                    ? { view: 'dir', repo, path: data.path, items: data.items }
                    : { view: 'repos', repo: null, path: '/', items: data.items };
                this.setBusy(false);
                this.renderBrowser();
                const count = data.items.length;
                this.say(count ? t('loaded', { n: count }) : t('empty'));
            } catch (err) {
                this.handleError(err);
            }
        }

        renderBrowser() {
            const focusList = this.body.contains(document.activeElement) || !this.body.firstChild;
            this.body.textContent = '';
            this.body.append(this.renderModes(), this.renderNav(), this.renderList(), this.renderFooter());
            this.syncMode();
            if (focusList) {
                const first = this.body.querySelector('.seafile-list button') || this.body.querySelector('.seafile-back');
                if (first) first.focus();
            }
        }

        renderModes() {
            const radio = (value, label) => {
                const id = 'seafile-mode-' + value;
                return el('div', { class: 'seafile-mode-option' },
                    el('input', {
                        type: 'radio', name: 'seafile-mode', id, value, checked: this.mode === value,
                        onchange: () => { this.mode = value; store.set(STORE_KEY, value); this.syncMode(); },
                    }),
                    el('label', { for: id, text: label }));
            };

            this.linkOptions = el('div', { class: 'seafile-link-options' },
                el('div', { class: 'seafile-field' },
                    el('label', { for: 'seafile-expire', text: t('expire_days') }),
                    el('input', {
                        id: 'seafile-expire', class: 'form-control', type: 'number', min: '0', max: '3650', step: '1',
                        value: String(this.lastExpire ?? this.env.default_expire ?? 14), 'aria-describedby': 'seafile-expire-hint',
                        oninput: (e) => { this.lastExpire = e.target.value; },
                    }),
                    el('span', { id: 'seafile-expire-hint', class: 'seafile-hint', text: t('expire_hint') })),
                el('div', { class: 'seafile-field' },
                    el('label', { for: 'seafile-password', text: t('link_password') }),
                    el('input', {
                        id: 'seafile-password', class: 'form-control', type: 'password', autocomplete: 'new-password',
                        'aria-describedby': 'seafile-password-hint',
                    }),
                    el('span', { id: 'seafile-password-hint', class: 'seafile-hint', text: t('link_password_hint') })),
                el('div', { class: 'seafile-check' },
                    el('input', { id: 'seafile-password-inline', type: 'checkbox' }),
                    el('label', { for: 'seafile-password-inline', text: t('password_in_message') })));

            this.attachOptions = el('p', { class: 'seafile-hint seafile-attach-options', text: t('attach_hint', { size: this.env.max_attachment_label || '' }) });

            return el('fieldset', { class: 'seafile-modes' },
                el('legend', { text: t('mode') }),
                el('div', { class: 'seafile-mode-switch' }, radio('link', t('mode_link')), radio('attachment', t('mode_attachment'))),
                this.linkOptions,
                this.attachOptions);
        }

        syncMode() {
            if (this.linkOptions) this.linkOptions.hidden = this.mode !== 'link';
            if (this.attachOptions) this.attachOptions.hidden = this.mode !== 'attachment';
            this.body.querySelectorAll('.seafile-list .seafile-action').forEach((n) => {
                n.textContent = this.mode === 'link' ? t('action_link') : t('action_attach');
            });
            if (this.folderLink) this.folderLink.hidden = this.mode !== 'link' || this.state.view !== 'dir';
        }

        renderNav() {
            const { repo, path, view } = this.state;
            const crumbs = el('ol', { class: 'seafile-crumbs' });
            const crumb = (label, onClick, current) => el('li', {},
                current
                    ? el('span', { 'aria-current': 'location', text: label })
                    : el('button', { type: 'button', class: 'seafile-crumb', onclick: onClick, text: label }));

            crumbs.append(crumb(t('libraries'), () => this.load(null, '/'), view === 'repos'));
            if (repo) {
                const parts = path.split('/').filter(Boolean);
                crumbs.append(crumb(repo.name, () => this.load(repo, '/'), !parts.length));
                parts.forEach((part, i) => {
                    const target = '/' + parts.slice(0, i + 1).join('/');
                    crumbs.append(crumb(part, () => this.load(repo, target), i === parts.length - 1));
                });
            }

            const back = el('button', {
                type: 'button', class: 'btn btn-secondary seafile-back', disabled: view === 'repos',
                onclick: () => this.goUp(),
            }, el('span', { 'aria-hidden': 'true', text: '← ' }), t('back'));

            const tools = el('div', { class: 'seafile-tools' }, back);

            if (view === 'dir' && repo && repo.writable !== false) {
                const input = el('input', { type: 'file', class: 'seafile-file-input', tabindex: '-1', 'aria-hidden': 'true' });
                input.addEventListener('change', () => { if (input.files.length) this.upload(input.files[0]); });
                tools.append(input, el('button', {
                    type: 'button', class: 'btn btn-secondary seafile-upload', onclick: () => input.click(),
                }, el('span', { 'aria-hidden': 'true', text: '↑ ' }), t('upload_here')));
            }

            return el('div', { class: 'seafile-nav' },
                tools,
                el('nav', { 'aria-label': t('breadcrumbs') }, crumbs));
        }

        goUp() {
            const { repo, path } = this.state;
            if (!repo) return;
            if (path === '/') { this.load(null, '/'); return; }
            this.load(repo, path.replace(/\/[^/]+$/, '') || '/');
        }

        renderList() {
            const { items, view } = this.state;
            const list = el('ul', { class: 'seafile-list', 'aria-label': view === 'repos' ? t('libraries') : t('folder_content') });

            if (!items.length) {
                list.append(el('li', { class: 'seafile-empty', text: t('empty') }));
                return list;
            }

            items.forEach((item) => {
                const isRepo = view === 'repos';
                const isDir = isRepo || item.type === 'dir';
                const meta = [];
                if (isRepo && item.encrypted) meta.push(t('encrypted'));
                if (!isDir && item.size) meta.push(formatSize(item.size));
                if (item.mtime) meta.push(formatDate(item.mtime));

                const button = el('button', {
                    type: 'button',
                    class: 'seafile-item ' + (isDir ? 'is-dir' : 'is-file'),
                    disabled: isRepo && item.encrypted,
                    onclick: () => this.activate(item),
                },
                el('span', { class: 'seafile-icon', 'aria-hidden': 'true' }),
                el('span', { class: 'seafile-name', text: item.name }),
                el('span', { class: 'seafile-meta', text: meta.join(' · ') }),
                isDir
                    ? el('span', { class: 'voice', text: ' ' + t(isRepo ? 'open_library' : 'open_folder') })
                    : el('span', { class: 'seafile-action', text: this.mode === 'link' ? t('action_link') : t('action_attach') }));

                list.append(el('li', {}, button));
            });

            return list;
        }

        renderFooter() {
            this.folderLink = el('button', {
                type: 'button', class: 'btn btn-secondary', text: t('link_folder'),
                onclick: () => this.insertLink(this.state.path, this.state.path === '/' ? this.state.repo.name : this.state.path.split('/').pop()),
            });
            return el('div', { class: 'seafile-actions' },
                this.folderLink,
                el('button', { type: 'button', class: 'btn btn-secondary', text: t('close'), onclick: () => this.close() }));
        }

        activate(item) {
            if (this.busy) return;
            if (this.state.view === 'repos') { this.load(item, '/'); return; }
            const path = joinPath(this.state.path, item.name);
            if (item.type === 'dir') { this.load(this.state.repo, path); return; }
            if (this.mode === 'attachment') this.attach(path, item);
            else this.insertLink(path, item.name);
        }

        // ---------------- Actions ----------------

        async insertLink(path, name) {
            const expireInput = this.body.querySelector('#seafile-expire');
            const passInput = this.body.querySelector('#seafile-password');
            const inline = this.body.querySelector('#seafile-password-inline');
            const expire = parseInt(expireInput.value || '0', 10);

            if (Number.isNaN(expire) || expire < 0 || expire > 3650) {
                expireInput.setAttribute('aria-invalid', 'true');
                expireInput.focus();
                this.say(t('error_expire'), 'error');
                return;
            }
            expireInput.removeAttribute('aria-invalid');

            const password = passInput.value;
            this.setBusy(true, t('creating_link', { name }));
            try {
                const data = await this.call('seafile_share', {
                    method: 'POST',
                    params: { repo_id: this.state.repo.id, path, expire_days: String(expire), password },
                });
                if (!/^https?:\/\//i.test(data.url)) throw new Error(t('error_share'));

                this.insertIntoEditor(data.url, name, data.password ? (inline.checked && !data.existing ? password : true) : false);
                passInput.value = '';
                this.setBusy(false);
                this.close();
                rcmail.display_message(data.existing ? t('link_existing', { name }) : t('link_inserted', { name }), data.existing ? 'notice' : 'confirmation');
            } catch (err) {
                this.handleError(err);
            }
        }

        insertIntoEditor(url, name, password) {
            const editor = rcmail.editor;
            const isHtml = editor && typeof editor.is_html === 'function' && editor.is_html();
            let passwordNote = '';
            if (password === true) passwordNote = t('password_note_separate');
            else if (password) passwordNote = t('password_note', { password });

            if (isHtml) {
                let html = '<a href="' + escapeHtml(url) + '">' + escapeHtml(name) + '</a>';
                if (passwordNote) html += '<br><small>' + escapeHtml(passwordNote) + '</small>';
                editor.replace({ html: html + '&nbsp;' });
            } else {
                let text = name + ': ' + url;
                if (passwordNote) text += '\n' + passwordNote;
                if (editor && typeof editor.replace === 'function') editor.replace(text + '\n');
                else {
                    const area = document.getElementById('composebody');
                    if (area) {
                        const start = area.selectionStart ?? area.value.length;
                        const end = area.selectionEnd ?? start;
                        area.value = area.value.slice(0, start) + text + '\n' + area.value.slice(end);
                        area.selectionStart = area.selectionEnd = start + text.length + 1;
                    }
                }
            }
        }

        async attach(path, item) {
            const max = this.env.max_attachment || 0;
            if (max && item.size > max) {
                this.say(t('error_size', { size: this.env.max_attachment_label }), 'error');
                return;
            }

            const uploadId = 'seafile' + Date.now();
            this.setBusy(true, t('attaching', { name: item.name }));
            if (typeof rcmail.add2attachment_list === 'function') {
                rcmail.add2attachment_list(uploadId, {
                    name: '',
                    html: '<span class="uploading">' + escapeHtml(t('attaching', { name: item.name })) + '</span>',
                    classname: 'uploading',
                    complete: false,
                });
            }

            try {
                const data = await this.call('seafile_attach', {
                    method: 'POST',
                    params: { _id: rcmail.env.compose_id, repo_id: this.state.repo.id, path },
                });
                if (rcmail.env.attachments && rcmail.env.attachments[uploadId]) {
                    rcmail.add2attachment_list(data.id, data.attachment, uploadId);
                } else {
                    rcmail.remove_from_attachment_list(uploadId);
                    rcmail.add2attachment_list(data.id, data.attachment);
                }
                if (typeof rcmail.auto_save_start === 'function') rcmail.auto_save_start(false);
                this.setBusy(false);
                this.close();
                rcmail.display_message(t('attached', { name: item.name }), 'confirmation');
            } catch (err) {
                if (typeof rcmail.remove_from_attachment_list === 'function') rcmail.remove_from_attachment_list(uploadId);
                this.handleError(err);
            }
        }

        async upload(file) {
            const fd = new FormData();
            fd.append('repo_id', this.state.repo.id);
            fd.append('path', this.state.path);
            fd.append('file', file, file.name);

            this.setBusy(true, t('uploading', { name: file.name }));
            try {
                const data = await this.call('seafile_upload', { method: 'POST', body: fd });
                this.setBusy(false);
                await this.load(this.state.repo, this.state.path);
                this.say(t('uploaded', { name: data.name }), 'ok');
                const match = [...this.body.querySelectorAll('.seafile-item .seafile-name')].find((n) => n.textContent === data.name);
                if (match) match.closest('button').focus();
            } catch (err) {
                this.handleError(err);
            }
        }
    }

    let dialog = null;
    const openDialog = (opener) => {
        if (!dialog) dialog = new SeafileDialog();
        dialog.open(opener instanceof Element ? opener : document.activeElement);
    };

    rcmail.addEventListener('init', () => {
        if (rcmail.env.action !== 'compose') return;

        rcmail.register_command('plugin.seafile_links', (props, obj) => openDialog(obj), true);

        const native = document.querySelector('#compose-attachments .upload-form button.attach, #compose-attachments button.attach');
        if (native && !document.querySelector('.seafile-attach-button')) {
            const btn = el('button', {
                type: 'button', class: 'btn btn-secondary seafile-attach-button', 'aria-haspopup': 'dialog',
                onclick: (e) => openDialog(e.currentTarget),
            }, t('fromcloud'));
            native.after(btn);
        }
    });
})();
