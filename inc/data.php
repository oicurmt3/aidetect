<?php
declare(strict_types=1);

/**
 * The 100-phrase research list, loaded once per request.
 * Data lives in inc/data/ai_phrases.json so it is easy to update.
 */
function ai_phrases(): array
{
    static $phrases = null;
    if ($phrases !== null) {
        return $phrases;
    }

    $file = __DIR__ . '/data/ai_phrases.json';
    $raw = is_file($file) ? file_get_contents($file) : false;
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    $phrases = is_array($decoded) ? $decoded : [];
    return $phrases;
}

/** The 120-pattern AI Slop Detection list. */
function ai_slop(): array
{
    static $items = null;
    if ($items !== null) {
        return $items;
    }

    $file = __DIR__ . '/data/ai_slop.json';
    $raw = is_file($file) ? file_get_contents($file) : false;
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    $items = is_array($decoded) ? $decoded : [];
    return $items;
}

/** Group labels for the 120-pattern list. */
function slop_groups(): array
{
    return [
        'vocabulary' => ['label' => 'Vocabulary', 'prefix' => 'V', 'blurb' => 'Words that show up far more often in AI output.'],
        'stock-phrases' => ['label' => 'Stock phrases', 'prefix' => 'P', 'blurb' => 'Ready-made phrases that fill space without adding meaning.'],
        'sentence-patterns' => ['label' => 'Sentence patterns', 'prefix' => 'S', 'blurb' => 'Constructions AI reaches for again and again.'],
        'structure' => ['label' => 'Structure & rhythm', 'prefix' => 'R', 'blurb' => 'Slop is often in the shape of the text, not the words.'],
        'imagery' => ['label' => 'Imagery & metaphor', 'prefix' => 'M', 'blurb' => 'Vividness where clarity would do.'],
        'substance' => ['label' => 'Substance', 'prefix' => 'C', 'blurb' => 'Text that sounds informative and says nothing.'],
        'formatting' => ['label' => 'Formatting & punctuation', 'prefix' => 'F', 'blurb' => 'Dashes, bold, emoji, headings and punctuation habits.'],
        'chatbot-residue' => ['label' => 'Chatbot residue', 'prefix' => 'B', 'blurb' => 'Text copied straight out of a chat window.'],
        'social-media' => ['label' => 'Social media & LinkedIn', 'prefix' => 'L', 'blurb' => 'The patterns that turn a post into “LinkedIn slop”.'],
    ];
}

/** The 15 individual high-frequency AI words and their replacements. */
function ai_words(): array
{
    static $words = null;
    if ($words === null) {
        $words = require __DIR__ . '/data/ai_words.php';
        if (!is_array($words)) {
            $words = [];
        }
    }
    return $words;
}

/** The 32 filler, transition and buzzword phrases. */
function ai_fillers(): array
{
    static $fillers = null;
    if ($fillers === null) {
        $fillers = require __DIR__ . '/data/ai_fillers.php';
        if (!is_array($fillers)) {
            $fillers = [];
        }
    }
    return $fillers;
}

/** Labels for the three filler-phrase groups. */
function filler_groups(): array
{
    return [
        'filler' => ['label' => 'Filler & hedging', 'blurb' => 'Throat-clearing that sounds balanced or careful.'],
        'transition' => ['label' => 'Formal transitions', 'blurb' => 'Academic connectives most people never write.'],
        'buzzword' => ['label' => 'Academic & business buzzwords', 'blurb' => 'Phrases that promise activity without saying what happened.'],
    ];
}

/** Curated lexicon, specificity checks and style notes. */
function ai_lexicon(): array
{
    static $data = null;
    if ($data === null) {
        $data = require __DIR__ . '/data/ai_lexicon.php';
        if (!is_array($data)) {
            $data = ['words' => [], 'phrases' => [], 'specificity' => [], 'style_notes' => []];
        }
    }
    return $data;
}

/** Make a phrase into a tolerant, case-insensitive PCRE pattern. */
function phrase_pattern(string $phrase): string
{
    $phrase = str_replace(['’', '‘'], "'", trim($phrase));
    $words = preg_split('~\s+~u', $phrase, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $parts = [];
    foreach ($words as $word) {
        $quoted = preg_quote($word, '~');
        $quoted = str_replace("'", "['’]", $quoted);
        $quoted = str_replace('\-', '[- ]?', $quoted);
        $parts[] = $quoted;
    }
    if ($parts === []) {
        return '~(?!)~u';
    }
    return '~\b' . implode('\s+', $parts) . '\b~iu';
}

/**
 * Pattern for a research-list phrase, allowing normal word endings.
 *
 * The list stores dictionary forms ("play a pivotal role"), so an exact match
 * would miss "plays a pivotal role" and "provided valuable insights". Every
 * content word accepts common endings, and articles are optional.
 */
function phrase_pattern_flexible(string $phrase): string
{
    static $cache = [];
    if (isset($cache[$phrase])) {
        return $cache[$phrase];
    }
    $irregular = [
        'left' => '(?:leaves?|leaving|left)', 'leave' => '(?:leaves?|leaving|left)',
        'hold' => '(?:holds?|holding|held)', 'understand' => '(?:understands?|understanding|understood)',
        'stand' => '(?:stands?|standing|stood)', 'laid' => '(?:lays?|laying|laid)',
        'shed' => '(?:sheds?|shedding)', 'make' => '(?:makes?|making|made)',
        'undergone' => '(?:undergo|undergoes|undergoing|underwent|undergone)',
        'complex' => 'complex(?:ity|ities)?',
        'begins' => '(?:begins?|beginning|began)',
    ];
    $fixed = array_fill_keys(['and', 'at', 'but', 'for', 'from', 'in', 'into', 'of', 'on', 'to', 'with', 'today', 'will', 'wonder', 'help'], true);
    $articles = array_fill_keys(['a', 'an', 'the'], true);
    $article = '(?:(?:an?|the|this|that|its|their|his|her|our|my|your)\s+)?';

    $words = preg_split('~\s+~u', str_replace(['’', '‘'], "'", trim($phrase)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $pattern = '';
    $last = count($words) - 1;
    foreach ($words as $index => $word) {
        $lower = mb_strtolower($word, 'UTF-8');
        if (isset($articles[$lower]) && $index !== $last) {
            $pattern .= $article;
            continue;
        }
        if (isset($irregular[$lower])) {
            $part = $irregular[$lower];
        } elseif (isset($fixed[$lower]) || strlen($lower) < 4 || preg_match('~[^a-z]~', $lower) === 1) {
            $part = str_replace(["'", '\-'], ["['’]", '[- ]?'], preg_quote($lower, '~'));
        } elseif (preg_match('~[^aeiou]y$~', $lower) === 1) {
            $part = substr($lower, 0, -1) . '(?:y|ies|ied|ying)';
        } elseif (str_ends_with($lower, 'e')) {
            $part = substr($lower, 0, -1) . '(?:e|es|ed|ing)';
        } else {
            $part = $lower . '(?:s|es|ed|ing)?';
        }
        $pattern .= $part . ($index === $last ? '' : '\s+');
    }

    return $cache[$phrase] = $pattern === '' ? '~(?!)~u' : '~\b' . $pattern . '\b~iu';
}
