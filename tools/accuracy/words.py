"""Train the word-pattern check and set how it blends with the rules.

Needs numpy, scipy and scikit-learn. Run from the project root:

    php tools/accuracy/score.php tests/corpus/texts.jsonl tests/corpus/scores.jsonl
    python tools/accuracy/words.py
    php tests/accuracy.php --update

Training texts are in tests/corpus/word-train.jsonl, one {"text", "ai", "group"}
per line. They are not in the repository. They came from HAPE (MIT), HC3
(CC BY-SA), MAGE (Apache-2.0), RAID (MIT), DAIGT (Apache-2.0), IELTS Writing
Task 2 essays (CC BY) and about 480 DeepSeek texts written for this. None of
them is in tests/corpus/texts.jsonl.

Only word weights are written out, never text. The blend and the score anchors
use the same half of the labelled texts as fit.py; the other half is reported.
"""
import collections, hashlib, json, os, re
import numpy as np
import scipy.sparse as sparse
from sklearn.feature_extraction.text import CountVectorizer
from sklearn.linear_model import LogisticRegression

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "..")
CORPUS = os.path.join(ROOT, "tests", "corpus")
MODEL = os.path.join(ROOT, "inc", "data", "word_patterns.json")
TERMS = 20000
# Human formal and learner writing counts extra, to protect those writers.
# DeepSeek counts extra because there are few of its texts.
HUMAN_BOOST = {"raid_abstracts": 5, "mage_sci": 5, "ielts": 4, "daigt": 4}
AI_BOOST = {"ds_general": 20, "ds_essay": 20}
SCORES = (15, 35, 55, 75)
HUMAN_SHARE = (0.5, 0.05, 0.0125, 0.004)


def norm(text):
    """Must match word_pattern_terms() in inc/word_patterns.php."""
    for old, new in (("\u2019", "'"), ("\u2018", "'"), ("\u201c", '"'), ("\u201d", '"'), ("\u2014", "-"), ("\u2013", "-")):
        text = text.replace(old, new)
    text = re.sub(r"\s+(n't|'s|'re|'ve|'ll|'d|'m)\b", r"\1", text)
    text = re.sub(r"\s+([,.;:!?)])", r"\1", text)
    text = re.sub(r"@+|[*#`_]", " ", text)
    return re.sub(r"\d+", "0", re.sub(r"\s+", " ", text).lower())


def lines(name):
    with open(os.path.join(CORPUS, name), encoding="utf8") as f:
        return [json.loads(line) for line in f]


def weigh(counts, idf):
    m = counts.copy()
    m.data = 1 + np.log(m.data)
    m = m.multiply(idf).tocsr()
    size = np.sqrt(np.asarray(m.multiply(m).sum(1)).ravel())
    return sparse.diags(1 / np.maximum(size, 1e-9)) @ m


train = lines("word-train.jsonl")
label = np.array([r["ai"] for r in train])
kinds = [(r["group"], r["ai"]) for r in train]
size = collections.Counter(kinds)
weight = np.array([max(150, size[k]) ** -0.5 * ((AI_BOOST if k[1] else HUMAN_BOOST).get(k[0], 1)) for k in kinds])
weight /= weight.mean()
vectoriser = CountVectorizer(preprocessor=norm, token_pattern=r"[a-z]+(?:'[a-z]+)?|\d+|[,.;:!?()\"-]", ngram_range=(1, 2), min_df=12, max_features=300000)
counts = vectoriser.fit_transform([r["text"] for r in train]).astype(np.float64)
idf = np.log((1 + counts.shape[0]) / (1 + np.asarray((counts > 0).sum(0)).ravel())) + 1
print(counts.shape[0], "training texts,", counts.shape[1], "terms")

# Keep the terms that move the score most, then train again on those alone.
full = weigh(counts, idf)
first = LogisticRegression(C=3, max_iter=300).fit(full, label, sample_weight=weight)
power = np.abs(first.coef_[0]) * np.sqrt(np.asarray(full.multiply(full).mean(0)).ravel())
keep = np.sort(np.argsort(-power)[:TERMS])
model = LogisticRegression(C=1, max_iter=300).fit(weigh(counts[:, keep], idf[keep]), label, sample_weight=weight)

texts, scores = lines("texts.jsonl"), lines("scores.jsonl")
assert [t["id"] for t in texts] == [s["id"] for s in scores], "Run score.php again: scores.jsonl does not match texts.jsonl."
words = model.decision_function(weigh(vectoriser.transform([t["text"] for t in texts]).astype(np.float64)[:, keep], idf[keep]))
human = np.array([t["source"] == "human" for t in texts])
length = np.array([len(t["text"].split()) for t in texts])
group = np.array(["%s words" % t["L"] if t.get("L") else re.sub("_(human|ai)$", "", t["set"]) for t in texts])
fitting = np.array([int(hashlib.md5(("s" + str(t["id"])).encode()).hexdigest(), 16) % 2 == 0 for t in texts])


def shares(mask):
    """Every type of human writing counts about equally."""
    w = np.zeros(len(texts))
    for name in set(group[mask & human]):
        i = mask & human & (group == name)
        w[i] = (0.75 if name.endswith("words") else 1) / i.sum()
    return w / w.sum()


def blend(rules):
    """Weights for rules and words, on a scale where 55 sits near the rules' own 34.6."""
    use = fitting & (length >= 95)
    x = np.c_[rules, words]
    middle, spread = x[use].mean(0), x[use].std(0)
    balance = np.zeros(len(texts))
    for side in (True, False):
        names = sorted(set(group[use & (human == side)]))
        for name in names:
            i = use & (human == side) & (group == name)
            balance[i] = 1000 / len(names) / i.sum()
    fit = LogisticRegression(C=100).fit(((x - middle) / spread)[use], ~human[use], sample_weight=balance[use])
    slope = 2 * fit.coef_[0] / spread
    value = x @ slope
    w = shares(fitting)
    order = np.argsort(value)
    at = lambda share: float(value[order][min(len(order) - 1, np.searchsorted(np.cumsum(w[order]), 1 - share))])
    offset = 34.6 - at(HUMAN_SHARE[2])
    value += offset
    top = float(np.quantile(value[fitting & ~human & (group == "500 words")], 0.95))
    held = shares(~fitting)
    seen = lambda limit: round(100 * float((held * (value >= limit)).sum()), 1)
    points = [at(s) for s in HUMAN_SHARE]  # value already includes the offset
    anchors = [[round(p, 2), s, seen(p)] for p, s in zip(points, SCORES)]
    anchors.append([round(max(top, points[-1] + 2), 2), 97, 0.1])
    print("anchors [value, score, % of held-out human texts]", anchors)
    caught = {k: round(100 * float(np.mean(value[~fitting & ~human & (group == k)] >= 34.6))) for k in sorted(set(group[~human]))}
    wrong = {k: round(100 * float(np.mean(value[~fitting & human & (group == k)] >= 34.6)), 1) for k in sorted(set(group[human]))}
    print("  AI caught %", caught, "\n  human flagged %", wrong)
    return {"rules": round(float(slope[0]), 5), "words": round(float(slope[1]), 5), "offset": round(offset, 4), "anchors": anchors}


def alone():
    """Anchors for the word patterns on their own, shown beside the total."""
    w = shares(fitting)
    order = np.argsort(words)
    at = lambda share: float(words[order][min(len(order) - 1, np.searchsorted(np.cumsum(w[order]), 1 - share))])
    top = float(np.quantile(words[fitting & ~human & (group == "500 words")], 0.95))
    points = [at(s) for s in HUMAN_SHARE]
    return [[round(p + 20, 2), s] for p, s in zip(points + [max(top, points[-1] + 1)], SCORES + (97,))]


names = vectoriser.get_feature_names_out()[keep]
result = {
    "min_words": 50,
    "intercept": round(float(model.intercept_[0]), 5),
    "with_human_signals": blend(np.array([s["rule_evidence"] for s in scores], float)),
    "rules_only": blend(np.array([s["points"] for s in scores], float)),
    "alone": alone(),
    "terms": {t: [round(float(i), 3), round(float(c), 3)] for t, i, c in zip(names, idf[keep], model.coef_[0])},
}
with open(MODEL, "w", encoding="ascii", newline="\n") as f:
    f.write(json.dumps(result, separators=(",", ":")) + "\n")
print("Saved", len(names), "terms,", round(os.path.getsize(MODEL) / 1024), "KB")
