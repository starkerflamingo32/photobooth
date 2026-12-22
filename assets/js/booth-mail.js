/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoBooth photoboothTools csrf virtualKeyboard boothPrint */
/* exported boothMail */

// Guest photo mail dialog (FSD §8e). Replaces upstream's photoBooth.showMailForm (core.js; opened
// from the photo view's mail button and from the gallery) with the same form, plus: a layer with
// the loading circle while the mail is on its way (FR-8e.1), one send at a time with everything
// locked (FR-8e.2), the check mark and a closing dialog after a sent mail (FR-8e.3), German
// answers (FR-8e.4, Appendix B), a limit on the wait (FR-8e.5), and the view after the mail
// (FR-8e.7, FR-8e.8). The mail itself is still sent by upstream's api/sendPic.php.
const boothMail = (function () {
    const MAIL_DONE_MS = 2000; // T_mail_done (Appendix A)
    const MAIL_WAIT_MS = 30000; // T_mail_wait (Appendix A)

    // Appendix B, photo mail dialog (FR-8e.9).
    const TEXT = {
        sending: 'E-Mail wird gesendet …',
        sent: 'E-Mail gesendet',
        saved: 'E-Mail-Adresse gespeichert',
        empty: 'Bitte E-Mail-Adresse eingeben',
        invalid: 'Ungültige E-Mail-Adresse – bitte prüfen',
        off: 'E-Mail ist gerade nicht möglich',
        rate: 'Zu viele E-Mails – bitte in einer Minute noch einmal versuchen',
        failed: 'E-Mail konnte nicht gesendet werden – bitte später noch einmal versuchen'
    };

    // FR-8e.2: while the layer is shown no input reaches the page (as the print screen, FR-7.14).
    const BLOCKED = [
        'keydown',
        'keyup',
        'keypress',
        'click',
        'dblclick',
        'mousedown',
        'mouseup',
        'pointerdown',
        'pointerup',
        'touchstart',
        'touchend',
        'contextmenu',
        'wheel',
        'submit'
    ];

    const api = {
        // The layer is shown: a send is on its way, or its check mark is.
        busy: false,
        // An upstream page reload came while the layer was shown (FR-8e.2).
        reloadHeld: false,
        // FR-8e.8: the photo view's mail button is hidden after a sent mail.
        resultMailHidden: false
    };

    // The print screen's look (FR-7.25 background, FR-7.28 circle, FR-7.29 check mark),
    // over the whole mail dialog.
    const style = `
.modal > #booth-mail-layer { position: absolute; inset: 0; z-index: 2; display: flex; flex-direction: column;
  align-items: center; justify-content: center; gap: 3vh; padding: 6vh 6vw; text-align: center;
  background: rgba(0, 0, 0, 0.8); color: #fff; font-family: inherit; cursor: default; user-select: none; }
#booth-mail-layer .bm-text { font-size: 5vh; font-weight: 700; line-height: 1.2; }
#booth-mail-layer .bm-indicator { width: 9vh; height: 9vh; color: currentColor; }
#booth-mail-layer .bm-indicator svg { width: 100%; height: 100%; display: block; }
#booth-mail-layer .bp-spinner { animation: bm-turn 1s linear infinite; }
#booth-mail-layer .bp-check path { stroke-dasharray: 1; stroke-dashoffset: 1; }
#booth-mail-layer .bp-check.bp-go path { animation: bm-draw .6s ease-out forwards; }
@keyframes bm-turn { to { transform: rotate(360deg); } }
@keyframes bm-draw { to { stroke-dashoffset: 0; } }
@media (prefers-reduced-motion: reduce) { #booth-mail-layer .bp-spinner { animation-duration: 3s; } }
.booth-mail-hidden { display: none !important; }
`;

    function indicator(kind) {
        const set = typeof boothPrint !== 'undefined' && boothPrint.indicators ? boothPrint.indicators : {};
        return set[kind] || '';
    }

    // FR-8e.8: no mail button on the photo view after a sent mail until that view closes;
    // core.js renders the next photo through renderPic, which shows it again (wrapped in api.start).
    function setResultMailHidden(hidden) {
        api.resultMailHidden = hidden;
        document
            .querySelectorAll('.stage[data-stage="result"] [data-command="mailbtn"]')
            .forEach((b) => b.classList.toggle('booth-mail-hidden', hidden));
    }

    function photoViewShown() {
        if (typeof boothPrint !== 'undefined' && typeof boothPrint.photoViewShown === 'function') {
            return boothPrint.photoViewShown();
        }
        return false;
    }

    function showLayer(modal, kind, text) {
        if (!document.getElementById('booth-mail-style')) {
            const css = document.createElement('style');
            css.id = 'booth-mail-style';
            css.textContent = style;
            document.head.appendChild(css);
        }
        let layer = modal.querySelector('#booth-mail-layer');
        if (!layer) {
            layer = document.createElement('div');
            layer.id = 'booth-mail-layer';
            layer.setAttribute('role', 'status');
            layer.setAttribute('aria-live', 'assertive');
            layer.innerHTML =
                '<div class="bm-indicator" data-bm="indicator"></div><div class="bm-text" data-bm="text"></div>';
            modal.appendChild(layer);
        }
        const node = layer.querySelector('[data-bm="indicator"]');
        if (node.dataset.kind !== kind) {
            node.dataset.kind = kind;
            node.innerHTML = indicator(kind);
            // FR-7.29: start the draw only after the hidden check has been painted (two frames).
            const check = node.querySelector('.bp-check');
            if (check) {
                requestAnimationFrame(() => requestAnimationFrame(() => check.classList.add('bp-go')));
            }
        }
        layer.dataset.state = kind === 'check' ? 'done' : 'sending';
        layer.querySelector('[data-bm="text"]').textContent = text;
    }

    function hideLayer(modal) {
        const layer = modal ? modal.querySelector('#booth-mail-layer') : null;
        if (layer) {
            layer.remove();
        }
    }

    // After the layer: upstream's automatic return to the start screen starts again from now
    // on the photo view (FR-8e.2, FR-8e.7); a reload held back meanwhile is dropped.
    function releaseLock() {
        api.busy = false;
        api.reloadHeld = false;
        if (photoViewShown() && typeof photoBooth.resetTimeOut === 'function') {
            photoBooth.resetTimeOut();
        }
    }

    function goToStart() {
        // replace(): the photo view is not in the history (FR-8e.7, as FR-7.22).
        const url = new URL(window.location.href);
        url.searchParams.set('refresh', '1');
        window.location.replace(url.toString());
    }

    function showMessage(form, input, text) {
        let message = form.querySelector('#send-mail-message');
        if (!message) {
            message = document.createElement('div');
            message.id = 'send-mail-message';
            message.classList.add('form-message');
        }
        message.classList.remove('text-success');
        message.classList.add('text-danger');
        message.textContent = text;
        // FR-8e.4: under the field (before the on-screen keyboard, which upstream adds to the form).
        input.insertAdjacentElement('afterend', message);
    }

    function clearMessage(form) {
        const message = form.querySelector('#send-mail-message');
        if (message) {
            message.remove();
        }
    }

    function send(modal, form, input, submitButton, fromPhotoView) {
        clearMessage(form);
        const fd = new FormData(form);
        if (typeof csrf !== 'undefined') {
            fd.append(csrf.key, csrf.token);
        }
        // FR-8e.1, FR-8e.2: the layer and the lock before the request leaves the page.
        api.busy = true;
        input.readOnly = true;
        submitButton.disabled = true;
        showLayer(modal, 'spinner', TEXT.sending);

        const failed = (text) => {
            hideLayer(modal);
            input.readOnly = false;
            submitButton.disabled = false;
            showMessage(form, input, text);
            releaseLock();
        };

        const succeeded = (saved) => {
            input.value = '';
            showLayer(modal, 'check', saved ? TEXT.saved : TEXT.sent);
            setTimeout(() => {
                photoboothTools.modal.close();
                api.busy = false;
                api.reloadHeld = false;
                // FR-8e.7: opened from the gallery, the gallery stays.
                if (!fromPhotoView || !photoViewShown()) {
                    return;
                }
                if (!config.mail.back_to_photo) {
                    goToStart();
                    return;
                }
                if (config.mail.hide_mail_button) {
                    setResultMailHidden(true);
                }
                releaseLock();
            }, MAIL_DONE_MS);
        };

        // FR-8e.5: no answer within T_mail_wait counts as not sent.
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), MAIL_WAIT_MS);
        fetch(environment.publicFolders.api + '/sendPic.php', { method: 'post', body: fd, signal: controller.signal })
            .then((response) => response.json())
            .then((data) => {
                clearTimeout(timer);
                if (data && data.success) {
                    succeeded(Boolean(data.saved));
                    return;
                }
                const code = data ? data.code : null;
                photoboothTools.console.log('photo mail refused: ' + (data ? data.error : 'no answer'));
                failed(['empty', 'invalid', 'rate', 'off'].includes(code) ? TEXT[code] : TEXT.failed);
            })
            .catch((e) => {
                clearTimeout(timer);
                photoboothTools.console.log('photo mail failed: ' + e);
                failed(TEXT.failed);
            });
    }

    // FSD §8d, FR-8d.7: the photo's mail copies are made in the background from the
    // dialog's opening, so the send finds them ready. The answer is not waited for.
    function prepareCopies(image) {
        if (config.mail.send_all_later) {
            return;
        }
        const fd = new FormData();
        fd.append('image', image);
        if (typeof csrf !== 'undefined') {
            fd.append(csrf.key, csrf.token);
        }
        fetch(environment.publicFolders.api + '/booth/mail-copy.php', { method: 'post', body: fd }).catch((e) => {
            photoboothTools.console.log('mail copy not started: ' + e);
        });
    }

    // Upstream's dialog (core.js showMailForm), built the same way, with the booth's send.
    api.show = function (image) {
        // FR-8e.7: where the dialog was opened decides the view after the mail.
        const fromPhotoView = photoViewShown();
        if (fromPhotoView && api.resultMailHidden) {
            return;
        }
        photoboothTools.modal.open('mail');
        prepareCopies(image);
        const modal = photoboothTools.modal.element;
        const body = modal.querySelector('.modal-body');
        const buttonbar = modal.querySelector('.modal-buttonbar');

        const text = document.createElement('p');
        text.textContent = config.mail.send_all_later
            ? photoboothTools.getTranslation('insertMailToDB')
            : photoboothTools.getTranslation('insertMail');
        body.appendChild(text);

        const form = document.createElement('form');
        form.id = 'send-mail-form';
        form.classList.add('form');
        body.appendChild(form);

        const imageInput = document.createElement('input');
        imageInput.type = 'hidden';
        imageInput.name = 'image';
        imageInput.value = image;
        form.appendChild(imageInput);

        const recipientInput = document.createElement('input');
        recipientInput.classList.add('form-input');
        recipientInput.id = 'send-mail-recipient';
        recipientInput.type = 'text';
        recipientInput.name = 'recipient';
        recipientInput.addEventListener('focusin', (event) => {
            // workaround for photoswipe blocking input
            event.stopImmediatePropagation();
        });
        form.appendChild(recipientInput);

        if (config.mail.virtualKeyboard) {
            virtualKeyboard.initialize(config.mail.keyboardLayout, '#send-mail-recipient', '#send-mail-form');
        }

        const submitLabel = config.mail.send_all_later
            ? photoboothTools.getTranslation('add')
            : photoboothTools.getTranslation('send');
        const submitButton = photoboothTools.button.create(submitLabel, 'fa fa-check', 'primary', 'modal-');
        submitButton.id = 'send-mail-submit';
        buttonbar.insertBefore(submitButton, buttonbar.firstChild);

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            if (api.busy) {
                return;
            }
            send(modal, form, recipientInput, submitButton, fromPhotoView);
        });
        submitButton.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            if (api.busy) {
                return;
            }
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.dispatchEvent(new Event('submit', { cancelable: true }));
            }
        });
    };

    function block(ev) {
        if (api.busy) {
            ev.preventDefault();
            ev.stopImmediatePropagation();
        }
    }

    api.start = function () {
        if (typeof photoBooth === 'undefined') {
            return;
        }
        photoBooth.showMailForm = api.show;
        // FR-8e.8: a new photo has its mail button again.
        if (typeof photoBooth.renderPic === 'function') {
            const renderPic = photoBooth.renderPic;
            photoBooth.renderPic = (...args) => {
                setResultMailHidden(false);
                return renderPic(...args);
            };
        }
        BLOCKED.forEach((type) => window.addEventListener(type, block, { capture: true, passive: false }));
        // FR-8e.2: no photo while the layer is shown (buzzer and keys call thrill).
        if (typeof photoBooth.thrill === 'function') {
            const thrill = photoBooth.thrill;
            photoBooth.thrill = (...args) => (api.busy ? undefined : thrill(...args));
        }
        // FR-8e.2: upstream's automatic return to the start screen waits for the layer.
        const reloadPage = photoboothTools.reloadPage;
        photoboothTools.reloadPage = (...args) => {
            if (api.busy) {
                api.reloadHeld = true;
                photoboothTools.console.log('booth mail: page reload held while the mail is sent');
                return undefined;
            }
            return reloadPage.apply(photoboothTools, args);
        };
    };

    return api;
})();

$(function () {
    boothMail.start();
});
