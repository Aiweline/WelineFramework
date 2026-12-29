(function () {
    'use strict';

    function boot() {
    var root = document.querySelector('[data-testid="inquiry-submissions"]');
    if (!root || root.getAttribute('data-inquiry-bound') === '1') {
        return;
    }
    root.setAttribute('data-inquiry-bound', '1');

    var replyUrl = root.getAttribute('data-send-url') || root.getAttribute('data-reply-url') || '';
    var threadUrl = root.getAttribute('data-thread-url') || '';
    var markUrl = root.getAttribute('data-mark-url') || '';
    var copiedLabel = root.getAttribute('data-label-copied') || '';
    var contactedLabel = root.getAttribute('data-label-contacted') || '';
    var newLabel = root.getAttribute('data-label-new') || '';
    var markOnLabel = root.getAttribute('data-label-mark-on') || '';
    var markOffLabel = root.getAttribute('data-label-mark-off') || '';

    var composerRoot = document.querySelector('[data-w-component="mail-composer"]');
    if (composerRoot) {
        if (replyUrl) {
            composerRoot.setAttribute('data-send-url', replyUrl);
        }
        if (threadUrl) {
            composerRoot.setAttribute('data-thread-url', threadUrl);
        }
    }

    function toggleDetail(row) {
        var sid = row.getAttribute('data-submission-id') || '';
        var target = document.getElementById('inquiry-detail-' + sid);
        var button = row.querySelector('[data-inquiry-detail-toggle]');
        if (!target) {
            return;
        }
        var willOpen = target.hasAttribute('hidden');
        if (willOpen) {
            target.removeAttribute('hidden');
        } else {
            target.setAttribute('hidden', '');
        }
        row.classList.toggle('is-expanded', willOpen);
        row.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
        if (button) {
            button.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            var label = button.querySelector('[data-iq-toggle-label]');
            if (label) {
                label.textContent = willOpen
                    ? (button.getAttribute('data-label-close') || label.textContent)
                    : (button.getAttribute('data-label-open') || label.textContent);
            }
        }
    }

    function openComposer(button, readOnly) {
        var payload = {};
        try {
            payload = JSON.parse(button.getAttribute('data-composer') || '{}');
        } catch (e) {
            return;
        }
        if (readOnly) {
            payload.read_only = true;
        }
        if (window.WelineMailComposer) {
            window.WelineMailComposer.open(payload);
        }
    }

    function copyEmail(button) {
        var email = button.getAttribute('data-copy-email') || '';
        if (!email) {
            return;
        }
        var done = function () {
            button.setAttribute('data-copied', '1');
            if (copiedLabel) {
                button.setAttribute('title', copiedLabel);
            }
            window.setTimeout(function () {
                button.removeAttribute('data-copied');
            }, 1600);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(email).then(done).catch(function () {});
            return;
        }
        var area = document.createElement('textarea');
        area.value = email;
        document.body.appendChild(area);
        area.select();
        try {
            document.execCommand('copy');
            done();
        } catch (e) {}
        document.body.removeChild(area);
    }

    function markContacted(button) {
        var id = button.getAttribute('data-submission-id') || '';
        var next = button.getAttribute('data-status') === 'contacted' ? 'new' : 'contacted';
        if (!id || !markUrl) {
            return;
        }
        button.disabled = true;
        fetch(markUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: 'submission_id=' + encodeURIComponent(id) + '&status=' + encodeURIComponent(next)
        }).then(function (response) {
            return response.json();
        }).then(function (result) {
            if (!result || !result.success) {
                return;
            }
            var status = result.status === 'contacted' ? 'contacted' : 'new';
            button.setAttribute('data-status', status);
            button.classList.toggle('is-contacted', status === 'contacted');
            button.textContent = status === 'contacted' ? markOffLabel : markOnLabel;
            var chip = document.querySelector('[data-status-chip-for="' + id + '"]');
            if (chip) {
                chip.textContent = status === 'contacted' ? contactedLabel : newLabel;
                chip.classList.toggle('is-contacted', status === 'contacted');
            }
        }).catch(function () {}).then(function () {
            button.disabled = false;
        });
    }

    root.addEventListener('click', function (event) {
        var target = event.target;
        if (!(target instanceof Element)) {
            return;
        }
        var copyBtn = target.closest('[data-copy-email]');
        if (copyBtn && root.contains(copyBtn)) {
            event.preventDefault();
            copyEmail(copyBtn);
            return;
        }
        var mailOpen = target.closest('[data-inquiry-mail-open]');
        if (mailOpen && root.contains(mailOpen)) {
            event.preventDefault();
            openComposer(mailOpen, false);
            return;
        }
        var mailRead = target.closest('[data-inquiry-mail-read]');
        if (mailRead && root.contains(mailRead)) {
            event.preventDefault();
            openComposer(mailRead, true);
            return;
        }
        var markBtn = target.closest('[data-inquiry-mark-contacted]');
        if (markBtn && root.contains(markBtn)) {
            event.preventDefault();
            markContacted(markBtn);
            return;
        }
        if (target.closest('a,button,input,select,textarea,label')) {
            var toggleBtn = target.closest('[data-inquiry-detail-toggle]');
            if (!toggleBtn) {
                return;
            }
        }
        var row = target.closest('tr.inquiry-submission-row');
        if (row && root.contains(row)) {
            toggleDetail(row);
        }
    });

    root.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' && event.key !== ' ') {
            return;
        }
        var row = event.target.closest('tr.inquiry-submission-row');
        if (!row || !root.contains(row)) {
            return;
        }
        if (event.target.closest('a,button,input,select,textarea')) {
            return;
        }
        event.preventDefault();
        toggleDetail(row);
    });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
}());
