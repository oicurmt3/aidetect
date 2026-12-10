/* Small progressive enhancements. The page works without this file. */
(function () {
    'use strict';

    var textarea = document.getElementById('text');
    var counter = document.querySelector('[data-counter]');
    var hint = document.querySelector('[data-mode-hint]');
    var maxChars = textarea ? Number(textarea.getAttribute('maxlength')) || 60000 : 60000;

    var hints = {
        article: 'Prose, a draft, a user page — the full rulebook.',
        comment: 'Adds customer-service tone and comment conventions.',
        summary: 'Adds the canned formulas AI uses to describe edits.'
    };

    function countWords(value) {
        var trimmed = value.trim();
        if (trimmed === '') { return 0; }
        return trimmed.split(/\s+/).length;
    }

    function updateCounter() {
        if (!textarea || !counter) { return; }
        var value = textarea.value;
        var words = countWords(value);
        var chars = Array.from(value).length;
        counter.textContent = words.toLocaleString() + ' words · ' + chars.toLocaleString() + ' characters';
    }

    if (textarea) {
        textarea.addEventListener('input', updateCounter);
        updateCounter();

        // Grow a little with the content, up to about 60vh.
        textarea.addEventListener('input', function () {
            textarea.style.height = 'auto';
            var cap = Math.round(window.innerHeight * 0.6);
            textarea.style.height = Math.min(textarea.scrollHeight, cap) + 'px';
        });
    }

    document.querySelectorAll('input[name="mode"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            if (hint && hints[radio.value]) {
                hint.textContent = hints[radio.value];
            }
        });
    });

    var copyButton = document.querySelector('[data-copy-summary]');
    if (copyButton) {
        copyButton.addEventListener('click', function () {
            var source = document.getElementById('summary-for-copy');
            if (!source) { return; }
            var text = source.textContent || '';
            var done = function () {
                var old = copyButton.textContent;
                copyButton.textContent = 'Copied';
                setTimeout(function () { copyButton.textContent = old; }, 1600);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done).catch(fallback);
            } else {
                fallback();
            }

            function fallback() {
                var box = document.createElement('textarea');
                box.value = text;
                box.setAttribute('readonly', '');
                box.style.position = 'fixed';
                box.style.opacity = '0';
                document.body.appendChild(box);
                box.select();
                try { document.execCommand('copy'); done(); } catch (e) { /* ignore */ }
                document.body.removeChild(box);
            }
        });
    }

    document.querySelectorAll('[data-copy-target]').forEach(function (button) {
        button.addEventListener('click', function () {
            var target = document.getElementById(button.getAttribute('data-copy-target'));
            if (!target) { return; }
            var text = target.textContent || '';
            var old = button.textContent;
            var done = function () {
                button.textContent = 'Copied';
                setTimeout(function () { button.textContent = old; }, 1600);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done).catch(function () {});
            }
        });
    });

    document.querySelectorAll('[data-strength]').forEach(function (range) {
        var output = range.parentElement.querySelector('[data-strength-out]')
            || document.getElementById(range.id + '-out');
        if (!output) { return; }
        var update = function () {
            var value = Number(range.value) || 0;
            var label = value <= 20 ? 'minimal'
                : value <= 40 ? 'light'
                : value <= 60 ? 'balanced'
                : value <= 80 ? 'strong' : 'maximum';
            output.textContent = value + '/100 · ' + label;
        };
        range.addEventListener('input', update);
        update();
    });

    // Show a busy state on the rewrite submit buttons while DeepSeek works.
    document.querySelectorAll('form').forEach(function (form) {
        var hidden = form.querySelector('input[name="action"][value="simplify"], input[name="action"][value="humanise"]');
        form.addEventListener('submit', function (event) {
            var button = event.submitter || form.querySelector('button[type="submit"]');
            var action = (button && button.value) || (hidden && hidden.value) || '';
            if (action !== 'simplify' && action !== 'humanise') {
                return;
            }
            if (!button || button.disabled) {
                return;
            }
            button.disabled = true;
            button.textContent = action === 'humanise' ? 'Humanising…' : 'Simplifying…';
        });
    });

    // After a POST the page lands on #results; move keyboard focus there too.
    var resultsTitle = document.getElementById('results-title');
    if (resultsTitle) {
        window.requestAnimationFrame(function () {
            resultsTitle.focus({ preventScroll: true });
        });
    }

    // Keep the character limit honest if a paste slips past maxlength.
    if (textarea) {
        textarea.addEventListener('paste', function () {
            window.setTimeout(function () {
                if (Array.from(textarea.value).length > maxChars) {
                    textarea.value = Array.from(textarea.value).slice(0, maxChars).join('');
                    updateCounter();
                }
            }, 0);
        });
    }
})();
