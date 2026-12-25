"""Fit rule weights and score calibration on the labelled texts.

Needs numpy, scipy and scikit-learn. Run from the project root:

    php tools/accuracy/score.php tests/corpus/texts.jsonl tests/corpus/scores.jsonl
    python tools/accuracy/fit.py tests/corpus/scores.jsonl --apply
    (repeat both until the weights stop changing, then)
    python tools/accuracy/fit.py tests/corpus/scores.jsonl --anchors
    php tests/accuracy.php --update

Half of the texts, chosen by id, are used for fitting. The other half is only
used to report accuracy, here and in tests/accuracy.php.
"""
import hashlib, json, os, re, sys
import numpy as np
from scipy.optimize import minimize
from sklearn.metrics import roc_auc_score

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "..")
RULES = os.path.join(ROOT, "inc", "rules")
CALIBRATION = os.path.join(ROOT, "inc", "data", "calibration.php")
PRIOR = json.load(open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "prior-weights.json")))
DENSITY = ["participle_tail", "uniform_sentences", "few_specifics"]
PARTS = ["first_person", "everyday_words", "qualifiers", "plain_verbs", "varied_rhythm", "concrete"]
# Too rare in the texts to fit, so these keep a chosen weight.
FIXED = {"slop_social": 4}
SCORES = (15, 35, 55, 75, 97)
HUMAN_SHARE = (50, 20, 5, 1, 0.1)
GROUPS = {"cs_abstract": "abstracts_cs", "raid_abstract": "abstracts_other", "college_essay": "college_essays",
          "webqa": "web_answers", "toefl": "toefl", "school_essay": "school_essays", "readme": "formatted",
          "deepseek_fmt": "formatted", "deepseek_plain": "deepseek_plain", "mixed": "mixed", "length": "length"}

rows = [json.loads(line) for line in open(sys.argv[1], encoding="utf8")]
words = np.array([r["words"] for r in rows], float)
human = np.array([r["source"] == "human" for r in rows])
train = np.array([int(hashlib.md5(("s" + str(r["id"])).encode()).hexdigest(), 16) % 2 == 0 for r in rows])
group = np.array([GROUPS[re.sub(r"_(human|ai)$", "", r["set"])] for r in rows])
length = np.array([r.get("L", 0) for r in rows])
clip = lambda a: np.clip(a, 0, 1)


def quantile(evidence, q):
    """Human quantile with every type of writing counted about equally."""
    share = np.zeros(len(rows))
    usable = train & human & (words >= 150)
    for name in ("mixed", "abstracts_cs", "abstracts_other", "college_essays", "school_essays", "web_answers", "formatted"):
        i = usable & (group == name)
        share[i] = (2 if name == "mixed" else 1) / max(1, i.sum())
    for n in (200, 400, 1000, 2000):
        i = usable & (group == "length") & (length == n)
        share[i] = 0.75 / max(1, i.sum())
    i = train & (group == "toefl")
    share[i] = 1 / max(1, i.sum())
    order = np.argsort(evidence)
    total = np.cumsum(share[order]) / share.sum()
    return float(evidence[order][np.searchsorted(total, q)])


def anchors_for(evidence):
    points = [quantile(evidence, q) for q in (0.5, 0.8, 0.95, 0.99)]
    top = float(np.quantile(evidence[train & ~human & (length == 500)], 0.95))
    return [round(p, 1) for p in points + [max(top, points[-1] + 10)]]


def report(evidence, limit, name):
    test = ~train
    auc = lambda m: roc_auc_score(~human[m], evidence[m])
    over = lambda m: 100 * np.mean(evidence[m] > limit)
    print(f"{name}: separation 500 words {auc(test & (length == 500)):.3f}, all {auc(test):.3f}")
    print("  human flagged %", {str(n): round(float(over(test & human & (length == n))), 1) for n in (100, 200, 400, 500, 1000, 2000)},
          {str(k): round(float(over(test & human & (group == k))), 1) for k in sorted(set(group[human])) if k not in ("mixed", "length")})
    print("  AI caught %", {str(n): round(float(over(test & ~human & (length == n))), 1) for n in (100, 200, 400, 500, 2000)},
          {str(k): round(float(over(test & ~human & (group == k))), 1) for k in sorted(set(group[~human])) if k not in ("mixed", "length")})


def edit(path, change):
    with open(path, "rb") as f:
        old = f.read().decode("utf8")
    new = change(old)
    if new != old:
        with open(path, "wb") as f:
            f.write(new.encode("utf8"))


def write_anchors(values, key="anchors"):
    body = "".join(f"        [{a}, {s}, {h}],\n" for a, s, h in zip(values, SCORES, HUMAN_SHARE))
    edit(CALIBRATION, lambda s: re.sub(r"('%s' => \[\r?\n).*?(    \],)" % key, lambda m: m[1] + body + m[2], s, flags=re.S))


def write_weights(weights, baseline, parts):
    def rules(source):
        for rule, value in weights.items():
            source = re.sub(r"('id' => '%s',.*?'weight' => )-?\d+" % re.escape(rule), lambda m: m[1] + str(value), source, count=1, flags=re.S)
        return source
    for name in os.listdir(RULES):
        edit(os.path.join(RULES, name), rules)
    grouped = {"phrases.php": [("phrase_tier_%s" % t, "    %s => " % t) for t in "123"],
               "fillers.php": [("filler_" + t, "    '%s' => " % t) for t in ("filler", "transition", "buzzword")]}
    for name, entries in grouped.items():
        def change(source):
            for rule, start in entries:
                source = re.sub(re.escape(start) + r"\[.*?'weight' => \d+", lambda m: re.sub(r"\d+$", str(weights[rule]), m[0]), source, count=1, flags=re.S)
            return source
        edit(os.path.join(RULES, name), change)
    def calibration(source):
        source = re.sub(r"('baseline' => )[\d.]+", lambda m: m[1] + str(baseline), source)
        for part, value in zip(PARTS, parts):
            source = re.sub(r"('%s' => )[\d.]+" % part, lambda m: m[1] + str(value), source)
        return source
    edit(CALIBRATION, calibration)


if "--anchors" in sys.argv:
    evidence = np.array([r["rule_evidence"] for r in rows], float)
    values = anchors_for(evidence)
    write_anchors(values)
    print("anchors", values)
    report(evidence, values[2], "engine")
    points = np.array([r["points"] for r in rows], float)
    values = anchors_for(points)
    write_anchors(values, "anchors_rules_only")
    print("anchors without human signals", values)
    report(points, values[2], "engine without human signals")
    sys.exit()

names = [r for r in sorted(PRIOR)]
index = {r: i for i, r in enumerate(names)}
X = np.zeros((len(rows), len(names)))
D = np.zeros((len(rows), len(DENSITY)))
for n, row in enumerate(rows):
    factor = (450 / max(150, row["words"])) ** 0.75
    for rule, (strength, count, share, density) in row["rules"].items():
        if rule in DENSITY:
            D[n, DENSITY.index(rule)] = strength
        elif rule in index:
            X[n, index[rule]] = np.sqrt(min(12, max(1, count))) / 2 * np.sqrt(share) * factor
levels = np.array([r["human"] for r in rows], float)
ramp = clip((words - 60) / 140)

# Each type of writing gets a fixed share of the total, however many texts it has.
sample = np.zeros(len(rows))
shares = {"mixed": 3, "length": 3, "abstracts_cs": 1, "college_essays": 1, "web_answers": 1.5, "abstracts_other": 0.6,
          "toefl": 0.6, "school_essays": 0.6, "formatted": 0.6, "deepseek_plain": 0.8}
for name, share in shares.items():
    for side in (True, False):
        i = train & (group == name) & (human == side)
        if i.any():
            sample[i] = share * (1.5 if side and name not in ("mixed", "length") else 1) / i.sum()
for side in (human, ~human):
    sample[side] /= sample[side].sum()

A = np.hstack([X, D, -levels * ramp[:, None]])
start = np.append([PRIOR[r] * 0.2 for r in names], np.zeros(len(DENSITY) + len(PARTS)))
pull = np.append(np.full(len(names), 1e-3), np.full(len(DENSITY) + len(PARTS), 1e-4))
At, y, sw = A[train], (~human[train]).astype(float), sample[train]


def loss(p):
    c, b = p[:-1], p[-1]
    z = At @ c + b
    q = 1 / (1 + np.exp(-z))
    d = c - start
    return (sw * (np.logaddexp(0, z) - y * z)).sum() + (pull * d * d).sum(), np.append(At.T @ (sw * (q - y)) + 2 * pull * d, (sw * (q - y)).sum())


bounds = [(0, 2.0)] * len(names) + [(0, None)] * (len(DENSITY) + len(PARTS)) + [(None, None)]
fit = minimize(loss, np.append(start, -1), jac=True, bounds=bounds, method="L-BFGS-B", options=dict(maxiter=4000)).x[:-1]
fit *= 10 / fit[len(names)]  # the "-ing" rule sets the scale: weight 10
weights = {r: min(10, int(round(v))) for r, v in zip(names, fit)}
weights.update(FIXED)
weights.update({r: int(round(v)) for r, v in zip(DENSITY, fit[len(names):])})
parts = fit[len(names) + len(DENSITY):]
baseline = round(float(parts.sum()), 1)
parts = [round(float(v / parts.sum()), 3) for v in parts]

evidence = X @ np.array([weights[r] for r in names], float) + D @ np.array([weights[r] for r in DENSITY], float)
evidence = np.maximum(0, evidence + baseline * clip((words - 30) / 70) - baseline * ramp * (levels @ np.array(parts)))
values = anchors_for(evidence)
report(evidence, values[2], "fitted")
print("baseline", baseline, "parts", dict(zip(PARTS, parts)))
print("anchors", values)
print("weights", weights)
if "--apply" in sys.argv:
    write_weights(weights, baseline, parts)
    write_anchors(values)
    print("Applied.")
