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

    // Editable highlights: hover for details, click to replace a phrase.
    (function () {
        var popover = document.getElementById('segment-popover');
        var dialog = document.getElementById('segment-dialog');
        var marks = document.querySelectorAll('mark.editable-hit[data-start]');
        if (!popover || !dialog || marks.length === 0) { return; }

        var titleEl = popover.querySelector('[data-segment-title]');
        var adviceEl = popover.querySelector('[data-segment-advice]');
        var quickEl = popover.querySelector('[data-segment-quick]');
        var beforeEl = dialog.querySelector('[data-segment-before]');
        var afterEl = dialog.querySelector('[data-segment-after]');
        var input = document.getElementById('segment-input');
        var statusEl = dialog.querySelector('[data-segment-status]');
        var mainText = document.getElementById('text');
        var form = document.getElementById('check-form');
        var selectionButton = document.getElementById('selection-ai');
        var selectionHeader = document.getElementById('selection-ai-header');
        var active = null;
        var hideTimer = null;
        var stale = false;
        var segmentContext = null;
        var aiAlternatives = [];
        var aiIndex = 0;
        var altButton = dialog.querySelector('[data-segment-alt]');
        var pendingSelection = null;
        var markOpenTimer = null;

        if (mainText) {
            mainText.addEventListener('input', function () {
                stale = true;
                popover.hidden = true;
            });
        }

        function place(mark) {
            var r = mark.getBoundingClientRect();
            popover.style.visibility = 'hidden';
            popover.hidden = false;
            var size = popover.getBoundingClientRect();
            var left = Math.min(Math.max(8, r.left), window.innerWidth - size.width - 8);
            var top = r.bottom + 8;
            if (top + size.height > window.innerHeight - 8) {
                top = Math.max(8, r.top - size.height - 8);
            }
            popover.style.left = left + 'px';
            popover.style.top = top + 'px';
            popover.style.visibility = 'visible';
        }

        function show(mark) {
            window.clearTimeout(hideTimer);
            active = mark;
            if (titleEl) { titleEl.textContent = mark.getAttribute('data-title') || 'Matched phrase'; }
            if (adviceEl) { adviceEl.textContent = mark.getAttribute('data-advice') || ''; }
            if (quickEl) {
                quickEl.innerHTML = '';
                var replacement = (mark.getAttribute('data-replacement') || '').trim();
                if (replacement !== '') {
                    replacement.split(/\s*,\s*/).forEach(function (word) {
                        if (!word) { return; }
                        var b = document.createElement('button');
                        b.type = 'button';
                        b.textContent = word;
                        b.addEventListener('click', function (event) {
                            event.stopPropagation();
                            openDialog(mark, word);
                        });
                        quickEl.appendChild(b);
                    });
                    quickEl.hidden = false;
                } else {
                    quickEl.hidden = true;
                }
            }
            place(mark);
        }

        function hideSoon() {
            hideTimer = window.setTimeout(function () {
                if (!popover.matches(':hover')) { popover.hidden = true; }
            }, 180);
        }

        function sentenceContext(start, end) {
            var chars = Array.from(mainText.value);
            start = Math.max(0, Math.min(start, chars.length));
            end = Math.max(start, Math.min(end, chars.length));

            var sentenceStart = start;
            while (sentenceStart > 0 && !/[.!?。！？]/.test(chars[sentenceStart - 1])) { sentenceStart--; }
            while (sentenceStart < start && /\s/.test(chars[sentenceStart])) { sentenceStart++; }

            var sentenceEnd = end;
            while (sentenceEnd < chars.length && !/[.!?。！？]/.test(chars[sentenceEnd])) { sentenceEnd++; }
            if (sentenceEnd < chars.length && /[.!?。！？]/.test(chars[sentenceEnd])) { sentenceEnd++; }
            while (sentenceEnd > end && /\s/.test(chars[sentenceEnd - 1])) { sentenceEnd--; }

            return {
                before: chars.slice(sentenceStart, start).join(''),
                fragment: chars.slice(start, end).join(''),
                after: chars.slice(end, sentenceEnd).join(''),
            };
        }

        function renderPreview() {
            if (!segmentContext || !beforeEl || !afterEl) { return; }
            beforeEl.textContent = '';
            beforeEl.appendChild(document.createTextNode(segmentContext.before));
            var beforeMark = document.createElement('mark');
            beforeMark.textContent = segmentContext.fragment;
            beforeEl.appendChild(beforeMark);
            beforeEl.appendChild(document.createTextNode(segmentContext.after));

            afterEl.textContent = '';
            afterEl.appendChild(document.createTextNode(segmentContext.before));
            var afterMark = document.createElement('ins');
            afterMark.textContent = input.value;
            afterEl.appendChild(afterMark);
            afterEl.appendChild(document.createTextNode(segmentContext.after));
        }

        if (input) {
            input.addEventListener('input', renderPreview);
        }

        function openDialog(mark, suggestion) {
            if (!mainText || !input || !beforeEl || !afterEl) { return; }
            if (stale) {
                window.alert('The text has changed since this analysis. Re-check the text before editing a highlight.');
                return;
            }
            active = mark;
            var start = Number(mark.getAttribute('data-start'));
            var end = Number(mark.getAttribute('data-end'));
            segmentContext = sentenceContext(start, end);
            aiAlternatives = [];
            aiIndex = 0;
            if (altButton) { altButton.hidden = true; }
            input.value = suggestion || mark.textContent || '';
            renderPreview();
            if (statusEl) { statusEl.textContent = ''; }
            popover.hidden = true;
            if (!dialog.open) {
                if (typeof dialog.showModal === 'function') { dialog.showModal(); } else { dialog.setAttribute('open', 'open'); }
            }
            input.focus();
            input.select();
        }

        function closeDialog() {
            if (typeof dialog.close === 'function') { dialog.close(); } else { dialog.removeAttribute('open'); }
        }

        function hideSelectionButton() {
            pendingSelection = null;
            if (selectionButton) { selectionButton.hidden = true; }
        }

        function captureSelection() {
            if (!selectionButton) { return; }
            var selection = window.getSelection();
            if (!selection || selection.isCollapsed || selection.rangeCount === 0) {
                hideSelectionButton();
                return;
            }
            var root = document.querySelector('.marked-text');
            if (!root) {
                hideSelectionButton();
                return;
            }
            var range = selection.getRangeAt(0);
            if (!root.contains(range.commonAncestorContainer)) {
                hideSelectionButton();
                return;
            }

            var raw = selection.toString();
            var selected = raw.trim();
            if (Array.from(selected).length < 2 || Array.from(selected).length > 500) {
                hideSelectionButton();
                return;
            }

            var prefixRange = document.createRange();
            prefixRange.selectNodeContents(root);
            prefixRange.setEnd(range.startContainer, range.startOffset);
            var prefix = prefixRange.toString();
            var lead = raw.length - raw.trimStart().length;
            var rootTextString = root.textContent || '';
            var start = Array.from(rootTextString.slice(0, prefix.length + lead)).length;
            var end = start + Array.from(selected).length;
            var rootText = Array.from(rootTextString);
            if (rootText.slice(start, end).join('') !== selected) {
                hideSelectionButton();
                return;
            }

            var rect = range.getBoundingClientRect();
            if ((rect.width === 0 && rect.height === 0) && range.getClientRects().length) {
                rect = range.getClientRects()[0];
            }
            pendingSelection = { start: start, end: end, text: selected };
            selectionButton.style.left = Math.min(Math.max(8, rect.left), window.innerWidth - 230) + 'px';
            var top = rect.bottom + 8;
            if (top > window.innerHeight - 48) { top = Math.max(8, rect.top - 42); }
            selectionButton.style.top = top + 'px';
            selectionButton.hidden = false;
        }

        if (selectionButton) {
            document.addEventListener('mouseup', function (event) {
                if (event.target === selectionButton) { return; }
                window.setTimeout(captureSelection, 0);
            });
            document.addEventListener('keyup', function (event) {
                if (event.shiftKey || event.key === 'Shift') { window.setTimeout(captureSelection, 0); }
            });
            document.addEventListener('touchend', function () {
                window.setTimeout(captureSelection, 120);
            });
            selectionButton.addEventListener('mousedown', function (event) { event.preventDefault(); });
            selectionButton.addEventListener('click', function () {
                if (!pendingSelection) { return; }
                var selected = pendingSelection;
                hideSelectionButton();
                var fakeMark = document.createElement('mark');
                fakeMark.textContent = selected.text;
                fakeMark.setAttribute('data-start', String(selected.start));
                fakeMark.setAttribute('data-end', String(selected.end));
                fakeMark.setAttribute('data-title', 'Selected phrase');
                fakeMark.setAttribute('data-advice', 'Rewrite this selected phrase plainly. Keep the meaning and make the surrounding sentence sound natural.');
                fakeMark.setAttribute('data-replacement', '');
                fakeMark.setAttribute('data-selection-mode', '1');
                openDialog(fakeMark, selected.text);
            });
        }

        if (selectionHeader && selectionButton) {
            selectionHeader.addEventListener('mousedown', function (event) { event.preventDefault(); });
            selectionHeader.addEventListener('click', function () {
                captureSelection();
                if (!pendingSelection) {
                    window.alert('Select some words in the highlighted text first.');
                    return;
                }
                selectionButton.click();
            });
        }

        marks.forEach(function (mark) {
            mark.addEventListener('mouseenter', function () { show(mark); });
            mark.addEventListener('focus', function () { show(mark); });
            mark.addEventListener('click', function () {
                if (window.getSelection().toString().trim() !== '') { return; }
                // Give a double-click a chance to select a word inside the mark
                // instead of the first click immediately opening the editor.
                window.clearTimeout(markOpenTimer);
                markOpenTimer = window.setTimeout(function () {
                    if (window.getSelection().toString().trim() !== '') { return; }
                    openDialog(mark, mark.textContent);
                }, 260);
            });
            mark.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    openDialog(mark, mark.textContent);
                }
            });
        });

        popover.addEventListener('mouseenter', function () { window.clearTimeout(hideTimer); });
        popover.addEventListener('mouseleave', hideSoon);
        document.addEventListener('scroll', function () {
            if (active && !popover.hidden) { place(active); }
        }, true);

        var editButton = popover.querySelector('[data-segment-edit]');
        if (editButton) {
            editButton.addEventListener('click', function () {
                if (active) { openDialog(active, active.textContent); }
            });
        }

        var aiButton = popover.querySelector('[data-segment-ai]');
        if (aiButton) {
            aiButton.addEventListener('click', function () {
                if (!active || !mainText) { return; }
                var original = active.textContent || '';
                openDialog(active, original);
                if (statusEl) { statusEl.textContent = 'Asking DeepSeek for a plain rewrite…'; }
                dialog.setAttribute('aria-busy', 'true');
                aiButton.disabled = true;
                var applyButton = dialog.querySelector('[data-segment-apply]');
                if (applyButton) { applyButton.disabled = true; }
                var body = new URLSearchParams({
                    text: mainText.value,
                    start: active.getAttribute('data-start') || '0',
                    end: active.getAttribute('data-end') || '0',
                    rule: active.getAttribute('data-title') || '',
                    advice: active.getAttribute('data-advice') || '',
                    replacement: active.getAttribute('data-replacement') || '',
                    selection: active.getAttribute('data-selection-mode') || '0',
                    mode: popover.getAttribute('data-mode') || 'article'
                });
                fetch('fix.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body.toString()
                }).then(function (res) {
                    return res.text().then(function (text) {
                        try { return JSON.parse(text); }
                        catch (e) { throw new Error('The AI fix service returned an invalid response.'); }
                    });
                }).then(function (data) {
                    if (data && data.ok && typeof data.suggestion === 'string') {
                        var suggestion = data.suggestion.trim();
                        if (suggestion === '') {
                            if (statusEl) { statusEl.textContent = 'DeepSeek returned an empty suggestion. Try again or edit manually.'; }
                        } else {
                            var options = [suggestion];
                            if (Array.isArray(data.alternatives)) {
                                options = options.concat(data.alternatives);
                            }
                            var seen = {};
                            aiAlternatives = options.filter(function (option) {
                                if (typeof option !== 'string') { return false; }
                                option = option.trim();
                                if (option === '' || option === original.trim() || seen[option]) { return false; }
                                seen[option] = true;
                                return true;
                            });
                            if (aiAlternatives.length === 0) {
                                aiAlternatives = [suggestion];
                            }
                            aiIndex = 0;
                            input.value = aiAlternatives[0];
                            renderPreview();
                            if (altButton) { altButton.hidden = aiAlternatives.length < 2; }
                            if (statusEl) {
                                var scoreNote = (typeof data.score_before === 'number' && typeof data.score_after === 'number')
                                    ? ' · detector ' + data.score_before + '→' + data.score_after
                                    : '';
                                statusEl.textContent = suggestion === original.trim()
                                    ? 'No change suggested — this phrase may already be plain. Edit it manually if you want.'
                                    : (aiAlternatives.length > 1
                                        ? 'AI suggestion 1 of ' + aiAlternatives.length + scoreNote + ' — edit it before applying.'
                                        : 'AI suggestion' + scoreNote + ' — edit it before applying.');
                            }
                        }
                    } else if (statusEl) {
                        statusEl.textContent = (data && data.error) ? data.error : 'No suggestion returned.';
                    }
                }).catch(function (error) {
                    if (statusEl) { statusEl.textContent = error && error.message ? error.message : 'Could not reach the AI fix service.'; }
                }).finally(function () {
                    aiButton.disabled = false;
                    dialog.removeAttribute('aria-busy');
                    if (applyButton) { applyButton.disabled = false; }
                });
            });
        }

        var dialogAi = dialog.querySelector('[data-dialog-ai]');
        if (dialogAi && aiButton) {
            dialogAi.addEventListener('click', function () {
                if (!active) { return; }
                aiButton.click();
            });
        }

        var cancelButton = dialog.querySelector('[data-segment-cancel]');
        if (cancelButton) { cancelButton.addEventListener('click', closeDialog); }

        if (altButton) {
            altButton.addEventListener('click', function () {
                if (aiAlternatives.length < 2) { return; }
                aiIndex = (aiIndex + 1) % aiAlternatives.length;
                input.value = aiAlternatives[aiIndex];
                renderPreview();
                if (statusEl) {
                    statusEl.textContent = 'AI suggestion ' + (aiIndex + 1) + ' of ' + aiAlternatives.length + ' — edit it before applying.';
                }
            });
        }

        var applyButton = dialog.querySelector('[data-segment-apply]');
        if (applyButton) {
            applyButton.addEventListener('click', function () {
                if (!active || !mainText) { return; }
                var start = Number(active.getAttribute('data-start'));
                var end = Number(active.getAttribute('data-end'));
                var chars = Array.from(mainText.value);
                if (!Number.isFinite(start) || !Number.isFinite(end) || start < 0 || end < start || end > chars.length) {
                    if (statusEl) { statusEl.textContent = 'The text changed; re-check the page before editing.'; }
                    return;
                }
                mainText.value = chars.slice(0, start).join('') + input.value + chars.slice(end).join('');
                closeDialog();
                if (form && typeof form.requestSubmit === 'function') { form.requestSubmit(); }
            });
        }
    })();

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
            if (!button || button.disabled || form.getAttribute('data-busy') === '1') {
                return;
            }
            // Do not set button.disabled here: a disabled submit button is
            // omitted from the form data, taking its name/value/formaction
            // with it. The top simplify button relies on that value.
            form.setAttribute('data-busy', '1');
            button.setAttribute('aria-disabled', 'true');
            button.classList.add('is-busy');
            button.textContent = action === 'humanise' ? 'Humanising…' : 'Simplifying…';
        });
    });

    // Live "X from Y" counts in the admin rule groups.
    (function () {
        document.querySelectorAll('.admin-rule-group').forEach(function (group) {
            var boxes = group.querySelectorAll('input[type="checkbox"][name^="enabled["]');
            var output = group.querySelector('[data-rule-count]');
            if (!output || boxes.length === 0) { return; }
            function update() {
                var checked = 0;
                boxes.forEach(function (box) { if (box.checked) { checked++; } });
                output.textContent = checked + ' from ' + boxes.length;
            }
            boxes.forEach(function (box) { box.addEventListener('change', update); });
            update();
        });
    })();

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

    // Sentence rhythm bubble chart, only on result pages.
    (function () {
        var canvas = document.getElementById('sentence-chart');
        var source = document.getElementById('sentence-series-data');
        if (!canvas || !source || typeof window.Chart === 'undefined') { return; }

        var series;
        try { series = JSON.parse(source.textContent || '[]'); } catch (e) { return; }
        if (!Array.isArray(series) || series.length < 2) { return; }

        var root = getComputedStyle(document.documentElement);
        function cssVar(name, fallback) {
            return (root.getPropertyValue(name) || fallback).trim() || fallback;
        }
        function rgba(colour, alpha) {
            var hex = colour.replace('#', '');
            if (hex.length === 3) {
                hex = hex[0] + hex[0] + hex[1] + hex[1] + hex[2] + hex[2];
            }
            if (hex.length !== 6) { return colour; }
            var r = parseInt(hex.slice(0, 2), 16);
            var g = parseInt(hex.slice(2, 4), 16);
            var b = parseInt(hex.slice(4, 6), 16);
            return 'rgba(' + r + ',' + g + ',' + b + ',' + alpha + ')';
        }

        var palette = {
            content: cssVar('--cat-ochre', '#b07a3a'),
            language: cssVar('--cat-blue', '#3f6f9e'),
            phrases: cssVar('--cat-rose', '#a55765'),
            words: cssVar('--cat-amber', '#b0802f'),
            fillers: cssVar('--cat-ochre', '#b07a3a'),
            lexicon: cssVar('--cat-slate', '#64748b'),
            slop: cssVar('--cat-slop', '#7c6853'),
            style: cssVar('--cat-violet', '#7a5b9e'),
            communication: cssVar('--cat-green', '#557a5b'),
            markup: cssVar('--cat-red', '#a44a43'),
            summary: cssVar('--cat-amber', '#b0802f'),
            historical: cssVar('--cat-slate', '#64748b'),
            human: cssVar('--cat-teal', '#477d77'),
            none: cssVar('--faint', '#8b8175')
        };
        var points = series.map(function (sentence) {
            var colour = palette[sentence.category] || palette.none;
            return {
                x: sentence.index,
                y: sentence.length,
                r: 3 + Math.min(11, Math.sqrt(Math.max(0, sentence.points)) * 2.4),
                sentence: sentence.sentence,
                hits: sentence.hits,
                points: sentence.points,
                category: sentence.category_label,
                rules: sentence.rules,
                fill: rgba(colour, 0.6),
                stroke: colour
            };
        });
        var mean = series.reduce(function (sum, sentence) { return sum + sentence.length; }, 0) / series.length;

        var bandPlugin = {
            id: 'wordBand',
            beforeDatasetsDraw: function (chart) {
                var y = chart.scales.y;
                var area = chart.chartArea;
                if (!y || !area) { return; }
                var top = y.getPixelForValue(20);
                var bottom = y.getPixelForValue(8);
                var ctx = chart.ctx;
                ctx.save();
                ctx.fillStyle = rgba(cssVar('--accent', '#b05d2b'), 0.08);
                ctx.fillRect(area.left, Math.min(top, bottom), area.right - area.left, Math.abs(bottom - top));
                ctx.restore();
            }
        };
        var meanPlugin = {
            id: 'meanLine',
            afterDatasetsDraw: function (chart) {
                var y = chart.scales.y;
                var area = chart.chartArea;
                if (!y || !area) { return; }
                var py = y.getPixelForValue(mean);
                var ctx = chart.ctx;
                ctx.save();
                ctx.strokeStyle = rgba(cssVar('--muted', '#786d60'), 0.65);
                ctx.setLineDash([4, 4]);
                ctx.lineWidth = 1;
                ctx.beginPath();
                ctx.moveTo(area.left, py);
                ctx.lineTo(area.right, py);
                ctx.stroke();
                ctx.restore();
            }
        };

        Chart.defaults.font.family = cssVar('--sans', 'system-ui, sans-serif');
        Chart.defaults.color = cssVar('--muted', '#786d60');

        new Chart(canvas.getContext('2d'), {
            type: 'bubble',
            data: {
                datasets: [{
                    label: 'Sentences',
                    data: points,
                    backgroundColor: points.map(function (p) { return p.fill; }),
                    borderColor: points.map(function (p) { return p.stroke; }),
                    borderWidth: 1.4,
                    hoverBorderWidth: 2,
                    hoverBackgroundColor: points.map(function (p) { return rgba(p.stroke, 0.85); })
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 350 },
                layout: { padding: { top: 6, right: 12, bottom: 2, left: 2 } },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        displayColors: false,
                        callbacks: {
                            title: function (items) {
                                return 'Sentence ' + items[0].raw.x;
                            },
                            label: function (item) {
                                var raw = item.raw;
                                var out = [raw.y + ' words · ' + raw.hits + ' hit' + (raw.hits === 1 ? '' : 's') + ' · ' + raw.points + ' weighted'];
                                out.push(raw.category);
                                out.push('“' + raw.sentence + '”');
                                if (raw.rules && raw.rules.length) { out.push(raw.rules.join(' · ')); }
                                return out;
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        title: { display: true, text: 'Sentence position' },
                        ticks: { precision: 0, maxRotation: 0 },
                        grid: { color: rgba(cssVar('--line', '#ddd5c8'), 0.7) }
                    },
                    y: {
                        beginAtZero: true,
                        title: { display: true, text: 'Words per sentence' },
                        suggestedMax: Math.max(24, Math.ceil(Math.max.apply(null, series.map(function (s) { return s.length; })) / 5) * 5 + 2),
                        grid: { color: rgba(cssVar('--line', '#ddd5c8'), 0.7) }
                    }
                }
            },
            plugins: [bandPlugin, meanPlugin]
        });
    })();

})();
