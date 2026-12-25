<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/detector.php';
require __DIR__ . '/inc/render.php';

$book = rulebook();
$autoCount = count(array_filter($book['rules'], static fn (array $r): bool => empty($r['manual'])));

render_head('About', 'about');
?>
<section class="hero compact">
    <p class="kicker">About this tool</p>
    <h1>A second pair of eyes, not a judge</h1>
    <p class="lede">
        AI Writing Detector turns Wikipedia’s <em>Signs of AI writing</em>
        field guide, a 100-phrase frequency study, a 15-word frequency list, a
        32-phrase filler/transition/buzzword list, a curated AI lexicon and the
        120-pattern <em>AI Slop</em> list into a checklist you can run on a piece
        of text. It is a reading aid: a way to notice patterns you might skip,
        not a lie detector.
    </p>
</section>

<div class="about-grid">
    <section class="card">
        <h2>What it does</h2>
        <p>
            You paste text or upload a <code>.txt</code>/<code>.md</code> file,
            or install the app and share selected text straight from your phone.
            The PHP server examines it for up to <?= $autoCount ?>
            patterns: the guide’s vocabulary lists, puffery, vague attribution,
            negative parallelisms, Markdown leakage, placeholders, citation
            errors, the 100-phrase frequency study, the 15-word frequency list,
            the 32-phrase filler and buzzword list, the curated AI lexicon,
            the 120-pattern AI Slop list and more. It highlights each match,
            groups the results by category and gives a weighted score.
        </p>
        <p>
            It also flags hidden provenance signals in pasted text — zero-width
            steganography, Unicode Tag characters, VSRMark, and C2PA text/HTML
            wrappers — and can strip the invisible characters with
            <strong>Remove hidden marks</strong>.
        </p>
        <p>
            It also looks for signs of <em>human</em> writing — figures and
            other concrete details, varied sentence lengths, plain verbs — and lets those pull the score
            down. And it lists the signs that need a human: dead links,
            unverifiable book pages, a sudden change in an editor’s style.
        </p>
        <p>
            Highlights are editable: hover for the rule and advice, click to
            replace that phrase, or ask DeepSeek to rewrite just that fragment.
            An admin area can tune sensitivity, weights and custom rules, and
            AI can review a rule’s patterns and propose improvements.
        </p>
        <p>
            There are three rewrite controls: <strong>simplify</strong>,
            <strong>humanise</strong> and <strong>reader level</strong>. They ask
            DeepSeek to remove decorative language, reduce AI-style patterns, or
            match a target reading level, while preserving facts and citations.
            Each successful rewrite is added to a scored version history.
        </p>
    </section>

    <section class="card">
        <h2>What it cannot do</h2>
        <p>
            It cannot tell you who wrote something. It cannot prove AI use. It
            cannot check whether a URL resolves, whether a DOI points at the
            right paper, or whether a cited page says what the sentence claims.
        </p>
        <p>
            It also cannot see context: when the text was written, what the
            author’s other writing looks like, or whether a human simply likes
            em dashes. Those are exactly the things the guide says matter most.
        </p>
    </section>

    <section class="card">
        <h2>How the score works</h2>
        <p>
            Each rule has a weight from 0 to 10, set by how well it separated AI
            from human writing in testing. Repeated matches add less each time,
            and points are scaled for length. Every text also gets starting
            points, which human-writing signals take away.
        </p>
        <p>
            For articles of 50 words or more, a second check compares the word
            choice with about 83,000 human and AI texts. It runs on this server.
            The two are blended into one score, and both are shown. In testing,
            the blend caught more AI text and flagged fewer people than the rules
            alone.
        </p>
        <p>
            The score is set against human writing. At sensitivity 50, about 1 in 18 human texts
            scores 35 or more, 1 in 35 scores 55 or more, and 1 in 150 scores 75
            or more. College essays and research abstracts are flagged more often
            than that. Under 100 words there is rarely enough to judge.
        </p>
        <p>
            Three signs are treated as nearly conclusive and set a minimum score
            of 88: a knowledge-cutoff disclaimer, a chatbot refusal and an exposed
            citation token. A link with <code>utm_source=chatgpt.com</code> sets
            40, because it shows a chatbot supplied the link, not that it wrote
            the text. Stacked canned-compliance formulas set 65.
        </p>
        <p>
            The score is <strong>not a probability</strong>. “80” does not mean
            “80% likely AI”. It means “this text carries a lot of the guide’s
            signs”. A careful human can score high; a cleaned-up AI text can
            score zero.
        </p>
    </section>

    <section class="card">
        <h2>Privacy</h2>
        <p>
            There is no database. Checks run in memory on this server. The text
            you paste is not logged or stored. Uploaded files are read once from
            PHP’s temporary upload and are not written to disk by this app.
        </p>
        <p>
            If you use a <strong>simplify</strong>, <strong>humanise</strong>,
            <strong>reader-level</strong> or <strong>AI fix</strong> button, that
            text is sent to DeepSeek for that action. Humanise makes several
            calls. The text is not stored here. The word-pattern check stays on
            this server.
            No account, no analytics, and no tracking on the public checker. One
            signed functional cookie counts daily use; it holds no article text
            or personal details.
        </p>
        <p>
            The <strong>Send this text to another AI</strong> buttons copy the
            prompt and current text, then open the chosen service in a new tab.
            The <strong>Share</strong> button opens your device’s share sheet
            where supported, or copies the prompt and text as a fallback.
            Short prompts may be prefilled in that service’s URL; long texts are
            copied for you to paste. Nothing is sent automatically by this page.
            Those services have their own privacy terms.
        </p>
        <p>
            The admin area is different: it uses a session cookie for login and
            stores rule overrides and custom rules in <code>data/settings.json</code>.
            It never stores submitted text.
        </p>
    </section>

    <section class="card">
        <h2>Rewrite and humanise</h2>
        <p>
            The rewrite tools are DeepSeek calls made by this server, using the
            key in <code>DEEPSEEK_API_KEY</code> or
            <code>inc/config.local.php</code>. The key is never sent to the
            browser.
        </p>
        <p>
            <strong>Simplify</strong> removes decorative adjectives and adverbs
            and replaces inflated verbs with plain ones. <strong>Humanise</strong>
            has three levels. Light edits only the flagged sentences, medium
            changes as few sentences as it can, and full changes as many as it
            can. It locks quotations, links and citations, writes several
            versions of each sentence, and rejects any that lose a name or
            number. This server then picks the mix that reads least like AI, and
            a separate call compares each changed sentence with yours. A
            sentence that fails is swapped or put back. Light strength and short
            texts use a simpler edit. A lower score here does not mean another
            detector will agree.
            <strong>Reader level</strong> adds an age/level slider (5, 10, 15,
            20, Pro, Uni) and rewrites for that reader. The prompts preserve
            names, numbers, quotations, citations and markup, and none is
            allowed to invent facts.
        </p>
        <p>
            A model can still change meaning. Read the result against the original
            before using it. Every result’s score panel includes a version history
            with each version’s score; you can restore an earlier one from that list.
        </p>
        <p>
            Under the text field, share buttons copy the anti-AI rewrite prompt
            and current text and open ChatGPT, Claude, Grok, Perplexity, Gemini,
            Google AI Mode, Meta AI, Copilot, Mistral, Qwen, DeepSeek, Kimi,
            GLM, Liquid AI, LongCat or Arcee. Prompts that fit within an
            8,000-character encoded URL can be prefilled for ChatGPT, Claude,
            Grok, Perplexity, Google AI Mode, Meta AI, Mistral, DeepSeek, Kimi or
            GLM. Gemini, Copilot, Qwen, Liquid AI, LongCat and Arcee open with the
            prompt copied to paste; Qwen is the international
            <code>chat.qwen.ai</code>. The <strong>Share</strong> button opens your
            device’s share sheet where supported, or copies the prompt as a fallback.
        </p>
    </section>

    <section class="card">
        <h2>How to use it responsibly</h2>
        <ul class="tight-list">
            <li>Use it to start a conversation, not to win one.</li>
            <li>Read the highlighted passages in context before drawing a conclusion.</li>
            <li>Check sources. A fabricated citation is stronger evidence than any style marker.</li>
            <li>Do not name or punish someone on the strength of a score.</li>
            <li>Remember that non-native speakers and formal writers trip these checks regularly.</li>
            <li>If you use the humaniser, disclose AI assistance where it is required.</li>
        </ul>
    </section>

    <section class="card">
        <h2>Credits</h2>
        <p>
            The rulebook is based on
            <a href="<?= e((string) cfg('guide_url')) ?>" rel="noopener"><?= e((string) cfg('guide_title')) ?></a>
            by Wikipedia contributors, licensed
            <a href="https://creativecommons.org/licenses/by-sa/4.0/" rel="noopener">CC BY-SA 4.0</a>,
            the 100-phrase frequency list supplied for this project, the
            15-word frequency list supplied for this project, the 32-phrase
            filler/transition/buzzword list supplied for this project, the large
            supplied lexicon, and
            Simon Hoiberg’s
            <a href="https://github.com/FeedHive/ai-slop-detector" rel="noopener">AI Slop Detector</a>
            (MIT), as reproduced in
            <a href="https://en.wikipedia.org/wiki/User:Guy_Macon/AI_Slop_Detection" rel="noopener">User:Guy Macon’s essay</a>.
            The text-provenance signals (zero-width steganography, Unicode Tags,
            VSRMark, and C2PA text/HTML wrappers) follow the documented behaviour of
            <a href="https://github.com/wiltodelta/remove-ai-watermarks" rel="noopener">remove-ai-watermarks</a>
            (Apache 2.0).
            The Layer A Unicode catalogue follows
            <a href="https://github.com/guillaumemeyer/watermarks-remover" rel="noopener">watermarks-remover</a>.
            Summaries and examples are paraphrased. This tool is not affiliated
            with Wikipedia or the Wikimedia Foundation.
        </p>
        <p class="small muted">
            Built as a plain PHP app: one form, one analyser, no build step.
            Chart.js is vendored locally rather than loaded from a CDN.
        </p>
    </section>
</div>
<?php render_foot(); ?>
